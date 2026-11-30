<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductLocation;
use App\Models\Inventory\ProductLocationStock;
use App\Models\Inventory\StockAudit;
use App\Models\User;
use App\Services\StockAuditService;
use App\Services\StockAuditSnapshot;
use App\Services\WarehouseAccessService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inventoros\Plugins\CycleCounts\Models\CountLine;
use Inventoros\Plugins\CycleCounts\Models\CycleCount;
use Inventoros\Plugins\CycleCounts\Models\Team;
use Inventoros\Plugins\CycleCounts\Support\AuditLines;
use Inventoros\Plugins\CycleCounts\Support\Members;
use Inventoros\Plugins\CycleCounts\Support\Permissions;
use Inventoros\Plugins\CycleCounts\Support\Settings;

/**
 * Creates counts. Every count is a core stock audit, created and started
 * through core's StockAuditService (which checks warehouse access and
 * snapshots the system quantities); the plugin then breaks each audit item
 * into one line per bin, with the bin's quantity as the expected quantity.
 *
 * Three kinds:
 *  - location: everything in one bin (its bin rows, plus unbinned products
 *    whose home location it is);
 *  - sku: chosen products, in every bin that holds them;
 *  - audit: an existing draft core audit (for example one a core cycle
 *    count schedule generated, or one Advanced Cycle Counts made), counted
 *    bin by bin.
 *
 * `location_ids` (sku and audit kinds) keeps only the lines of those bins;
 * 0 stands for stock that is not in any location. Products left with no
 * line stay uncounted on the core audit, which core leaves unchanged.
 */
final class CountPlanner
{
    /**
     * SKUs create() left out because they have variants.
     *
     * @var array<int, string>
     */
    public private(set) array $skippedVariants = [];

    public function __construct(
        private readonly StockAuditService $audits,
        private readonly WarehouseAccessService $warehouses,
    ) {}

    /**
     * @param  array{kind: string, name?: string|null, location_id?: int|null, product_ids?: array<int, int>|null, stock_audit_id?: int|null, location_ids?: array<int, int>|null, blind?: bool|null, assignee_user_id?: int|null, assignee_team_id?: int|null, due_on?: string|null, tolerance_percent?: float|int|string|null, tolerance_value?: float|int|string|null, require_second_counter?: bool|null, max_recounts?: int|null}  $data
     *
     * @throws CountRefusal
     */
    public function create(User $actor, array $data): CycleCount
    {
        if (! Permissions::allows($actor, Permissions::MANAGE)) {
            throw CountRefusal::forbidden('You may not create cycle counts.');
        }

        $organizationId = (int) $actor->organization_id;
        $kind = (string) ($data['kind'] ?? '');

        if (! in_array($kind, CycleCount::KINDS, true)) {
            throw CountRefusal::invalid('Choose what to count: a location, a list of SKUs or an existing draft audit.', 'kind');
        }

        $this->assertAssignee($organizationId, $data['assignee_user_id'] ?? null, $data['assignee_team_id'] ?? null);

        $onlyLocations = null;
        if (isset($data['location_ids'])) {
            if (! is_array($data['location_ids']) || $data['location_ids'] === []) {
                throw CountRefusal::invalid('Choose at least one location to count.', 'location_ids');
            }
            $onlyLocations = array_values(array_unique(array_map('intval', $data['location_ids'])));
        }

        $defaults = Settings::for($organizationId)->all();
        $this->skippedVariants = [];

        try {
            return DB::transaction(function () use ($actor, $organizationId, $kind, $data, $defaults, $onlyLocations) {
                [$audit, $locationId] = match ($kind) {
                    CycleCount::KIND_LOCATION => $this->auditForLocation($actor, $organizationId, $data),
                    CycleCount::KIND_SKU => $this->auditForProducts($actor, $organizationId, $data),
                    CycleCount::KIND_AUDIT => $this->adoptAudit($actor, $organizationId, $data),
                };

                $audit = $this->audits->start($audit, $actor);

                $count = CycleCount::create([
                    'organization_id' => $organizationId,
                    'stock_audit_id' => $audit->id,
                    'kind' => $kind,
                    'location_id' => $locationId,
                    'blind' => (bool) ($data['blind'] ?? $defaults['blind_by_default']),
                    'status' => CycleCount::COUNTING,
                    'assignee_user_id' => $data['assignee_user_id'] ?? null,
                    'assignee_team_id' => $data['assignee_team_id'] ?? null,
                    'due_on' => $data['due_on'] ?? null,
                    'tolerance_percent' => $data['tolerance_percent'] ?? $defaults['tolerance_percent'],
                    'tolerance_value' => array_key_exists('tolerance_value', $data) ? $data['tolerance_value'] : $defaults['tolerance_value'],
                    'require_second_counter' => (bool) ($data['require_second_counter'] ?? $defaults['require_second_counter']),
                    'max_recounts' => (int) ($data['max_recounts'] ?? $defaults['max_recounts']),
                    'created_by' => $actor->id,
                ]);

                $this->createLines($count, $audit, $onlyLocations);

                if ($count->lines()->count() === 0) {
                    throw CountRefusal::invalid('There is nothing to count there.', 'empty');
                }

                return $count->fresh();
            });
        } catch (AuthorizationException $e) {
            throw CountRefusal::forbidden($e->getMessage());
        } catch (BusinessRuleException $e) {
            throw CountRefusal::invalid($e->getMessage(), 'core_rule');
        }
    }

    /**
     * @return array{0: StockAudit, 1: int}
     */
    private function auditForLocation(User $actor, int $organizationId, array $data): array
    {
        $location = ProductLocation::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereKey((int) ($data['location_id'] ?? 0))
            ->first();

        if ($location === null) {
            throw CountRefusal::invalid('Choose a location to count.', 'location');
        }

        $this->warehouses->authorizeLocation($actor, $location);

        $binned = ProductLocationStock::query()
            ->where('organization_id', $organizationId)
            ->where('location_id', $location->id)
            ->pluck('product_id');

        // Products at home here that have never been binned anywhere count
        // here as a whole.
        $unbinned = Product::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('location_id', $location->id)
            ->whereNull('deleted_at')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('product_location_stocks')
                ->whereColumn('product_location_stocks.product_id', 'products.id'))
            ->pluck('id');

        $productIds = $this->withoutVariants($this->activeProductIds($organizationId, $binned->merge($unbinned)));

        if ($productIds === []) {
            throw CountRefusal::invalid('There is no stock recorded at that location to count.', 'empty');
        }

        $audit = $this->audits->create($organizationId, $actor, [
            'name' => $this->name($data, 'Cycle count: '.($location->code ?: $location->name)),
            'description' => 'Counted with Basic Cycle Counts.',
            'audit_type' => 'cycle',
            'warehouse_location_id' => $location->id,
            'product_ids' => $productIds,
        ]);

        return [$audit, $location->id];
    }

    /**
     * @return array{0: StockAudit, 1: null}
     */
    private function auditForProducts(User $actor, int $organizationId, array $data): array
    {
        $productIds = $this->withoutVariants($this->activeProductIds($organizationId, collect($data['product_ids'] ?? [])));

        if ($productIds === []) {
            throw CountRefusal::invalid('Choose at least one active product to count.', 'products');
        }

        $audit = $this->audits->create($organizationId, $actor, [
            'name' => $this->name($data, 'Cycle count: '.count($productIds).' SKU(s)'),
            'description' => 'Counted with Basic Cycle Counts.',
            'audit_type' => 'cycle',
            'warehouse_location_id' => null,
            'product_ids' => $productIds,
        ]);

        return [$audit, null];
    }

    /**
     * @return array{0: StockAudit, 1: int|null}
     */
    private function adoptAudit(User $actor, int $organizationId, array $data): array
    {
        $audit = StockAudit::query()
            ->where('organization_id', $organizationId)
            ->whereKey((int) ($data['stock_audit_id'] ?? 0))
            ->lockForUpdate()
            ->first();

        if ($audit === null) {
            throw CountRefusal::invalid('Choose a draft stock audit.', 'stock_audit_id');
        }

        if ($audit->status !== 'draft') {
            throw CountRefusal::invalid('Only a draft stock audit can be counted here.', 'stock_audit_id');
        }

        if (CycleCount::query()->where('stock_audit_id', $audit->id)->exists()) {
            throw CountRefusal::conflict('That stock audit is already a cycle count.', 'already_linked');
        }

        $this->warehouses->authorizeLocation($actor, $audit->warehouse_location_id);

        return [$audit, $audit->warehouse_location_id];
    }

    /**
     * One line per product and bin, from the started audit's items, with
     * the bin quantities read in the same transaction as core's snapshot.
     * With $onlyLocations, only lines of those bins (0: no location).
     *
     * @param  array<int, int>|null  $onlyLocations
     */
    private function createLines(CycleCount $count, StockAudit $audit, ?array $onlyLocations = null): void
    {
        $problem = AuditLines::problem($audit);
        if ($problem !== null) {
            throw CountRefusal::invalid($problem[0], $problem[1]);
        }

        $items = $audit->items()->with(['product' => fn ($q) => $q->withoutGlobalScopes()])->get();
        $productIds = $items->pluck('product_id')->all();

        $bins = ProductLocationStock::query()
            ->whereIn('product_id', $productIds)
            ->get()
            ->groupBy('product_id');

        $locationCodes = ProductLocation::withoutGlobalScopes()
            ->whereIn('id', $bins->flatten()->pluck('location_id')->push($count->location_id)->filter()->unique()->all())
            ->pluck('code', 'id');

        $rows = [];

        foreach ($items as $item) {
            $product = $item->product;
            if ($product === null) {
                continue;
            }

            /** @var Collection<int, ProductLocationStock> $productBins */
            $productBins = $bins->get($product->id, collect());

            if ($count->location_id !== null) {
                $bin = $productBins->firstWhere('location_id', $count->location_id);
                $rows[] = $productBins->isEmpty()
                    ? [$product, $count->location_id, false, (int) $product->stock]
                    : [$product, $count->location_id, true, (int) ($bin?->quantity ?? 0)];

                continue;
            }

            // Bins in other warehouses are not on the audit.
            if ($item->location_id !== null && AuditLines::areBinsOfAWarehouse($audit)) {
                $bin = $productBins->firstWhere('location_id', $item->location_id);
                $rows[] = [$product, (int) $item->location_id, $productBins->isNotEmpty(), (int) ($productBins->isEmpty() ? $product->stock : $bin?->quantity)];

                continue;
            }

            if ($productBins->isEmpty()) {
                $rows[] = [$product, $product->location_id, false, (int) $product->stock];

                continue;
            }

            foreach ($productBins as $bin) {
                $rows[] = [$product, (int) $bin->location_id, true, (int) $bin->quantity];
            }
        }

        if ($onlyLocations !== null) {
            $rows = array_values(array_filter($rows, fn (array $row) => in_array((int) ($row[1] ?? 0), $onlyLocations, true)));
        }

        usort($rows, fn (array $a, array $b) => [(string) ($locationCodes[$a[1]] ?? ''), $a[0]->sku] <=> [(string) ($locationCodes[$b[1]] ?? ''), $b[0]->sku]);

        foreach ($rows as $position => [$product, $locationId, $binned, $expected]) {
            CountLine::create([
                'organization_id' => $count->organization_id,
                'count_id' => $count->id,
                'product_id' => $product->id,
                'location_id' => $locationId,
                'binned' => $binned,
                'expected_quantity' => $expected,
                'status' => CountLine::PENDING,
                'round' => 1,
                'position' => $position + 1,
            ]);
        }
    }

    /**
     * @param  Collection<int, mixed>  $ids
     * @return array<int, int>
     */
    private function activeProductIds(int $organizationId, Collection $ids): array
    {
        $ids = $ids->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();

        if ($ids === []) {
            return [];
        }

        return Product::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereIn('id', $ids)
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Leave out the products a core audit has a line per variant for (since
     * Inventoros 2.1), which cannot be counted here. When nothing else is
     * left they stay, and the count is refused.
     *
     * @param  array<int, int>  $productIds
     * @return array<int, int>
     */
    private function withoutVariants(array $productIds): array
    {
        if (! class_exists(StockAuditSnapshot::class)) {
            return $productIds;
        }

        $variants = Product::withoutGlobalScopes()
            ->whereIn('id', $productIds)
            ->where('has_variants', true)
            ->whereExists(fn ($q) => $q->selectRaw('1')
                ->from('product_variants')
                ->whereColumn('product_variants.product_id', 'products.id')
                ->whereNull('product_variants.deleted_at'))
            ->orderBy('sku')
            ->pluck('sku', 'id');
        $rest = array_values(array_diff($productIds, $variants->keys()->all()));

        if ($rest === []) {
            return $productIds;
        }

        $this->skippedVariants = $variants->values()->all();

        return $rest;
    }

    private function name(array $data, string $fallback): string
    {
        $name = trim((string) ($data['name'] ?? ''));

        return mb_substr($name !== '' ? $name : $fallback, 0, 255);
    }

    /**
     * @throws CountRefusal
     */
    public function assertAssignee(int $organizationId, mixed $userId, mixed $teamId): void
    {
        if ($userId !== null && $teamId !== null) {
            throw CountRefusal::invalid('Assign the count to a person or to a team, not both.', 'assignee');
        }

        if ($userId !== null && ! Members::isMember((int) $userId, $organizationId)) {
            throw CountRefusal::invalid('That person is not in your organization.', 'assignee_user_id');
        }

        if ($teamId !== null && ! Team::query()->where('organization_id', $organizationId)->whereKey((int) $teamId)->exists()) {
            throw CountRefusal::invalid('That team does not exist.', 'assignee_team_id');
        }
    }
}
