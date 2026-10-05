<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Tests\Concerns;

use App\Models\Auth\Organization;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductLocation;
use App\Models\Inventory\ProductLocationStock;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\WarehouseAccessService;
use App\Support\ApprovalSettings;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inventoros\Plugins\CycleCounts\Models\CountLine;
use Inventoros\Plugins\CycleCounts\Models\CycleCount;
use Inventoros\Plugins\CycleCounts\Models\Reason;
use Inventoros\Plugins\CycleCounts\Services\CountPlanner;
use Inventoros\Plugins\CycleCounts\Support\Permissions;

/**
 * A small warehouse for the tests: two warehouses, three bins, a bolt split
 * over two bins and a nut in one, and people for every step.
 *
 * Quantities are deliberately unusual numbers (bolt 73918 = 51137 + 22781) so
 * a blind-count test can search a whole response for them.
 */
trait CountWorld
{
    protected Warehouse $main;

    protected Warehouse $annex;

    protected ProductLocation $binA;

    protected ProductLocation $binB;

    protected ProductLocation $annexBin;

    protected Product $bolt;

    protected Product $nut;

    protected User $manager;

    protected User $counter;

    protected User $counter2;

    protected User $reviewer;

    protected User $approver;

    protected int $clientSeq = 0;

    protected function setUpWorld(): void
    {
        Mail::fake();
        Notification::fake();

        $this->main = Warehouse::create(['organization_id' => $this->organization->id, 'name' => 'Main', 'code' => 'MAIN-'.bin2hex(random_bytes(2)), 'is_active' => true]);
        $this->annex = Warehouse::create(['organization_id' => $this->organization->id, 'name' => 'Annex', 'code' => 'ANX-'.bin2hex(random_bytes(2)), 'is_active' => true]);

        $this->binA = $this->location('A-01', $this->main);
        $this->binB = $this->location('A-02', $this->main);
        $this->annexBin = $this->location('X-01', $this->annex);

        $this->bolt = $this->product('BOLT-1', 'Hex bolt', [[$this->binA, 51137], [$this->binB, 22781]], '0123456789012');
        $this->nut = $this->product('NUT-1', 'Hex nut', [[$this->binA, 64093]]);

        $this->manager = $this->worker([Permissions::MANAGE, 'create_stock_audits']);
        $this->counter = $this->worker([Permissions::COUNT]);
        $this->counter2 = $this->worker([Permissions::COUNT]);
        $this->reviewer = $this->worker([Permissions::REVIEW]);
        $this->approver = $this->worker([Permissions::APPROVE, 'manage_stock_audits']);
    }

    protected function location(string $code, ?Warehouse $warehouse = null, ?Organization $organization = null): ProductLocation
    {
        return ProductLocation::create([
            'organization_id' => ($organization ?? $this->organization)->id,
            'name' => 'Bin '.$code,
            'code' => $code.'-'.bin2hex(random_bytes(2)),
            'warehouse_id' => $warehouse?->id,
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<int, array{0: ProductLocation, 1: int}>  $bins
     */
    protected function product(string $sku, string $name, array $bins, ?string $barcode = null, ?Organization $organization = null, int $unbinnedStock = 0, ?ProductLocation $home = null): Product
    {
        $total = array_sum(array_map(fn (array $bin) => $bin[1], $bins)) + $unbinnedStock;

        $product = Product::create([
            'organization_id' => ($organization ?? $this->organization)->id,
            'sku' => $sku.'-'.bin2hex(random_bytes(2)),
            'barcode' => $barcode,
            'name' => $name,
            'price' => 9,
            'purchase_price' => 2.5,
            'currency' => 'USD',
            'stock' => $total,
            'min_stock' => 0,
            'is_active' => true,
            'location_id' => $home?->id ?? ($bins[0][0] ?? null)?->id,
        ]);

        foreach ($bins as [$location, $quantity]) {
            ProductLocationStock::create([
                'organization_id' => $product->organization_id,
                'product_id' => $product->id,
                'location_id' => $location->id,
                'quantity' => $quantity,
            ]);
        }

        return $product;
    }

    /**
     * A member holding exactly these permissions (through a custom role).
     *
     * @param  array<int, string>  $permissions
     */
    protected function worker(array $permissions, ?Organization $organization = null): User
    {
        $organization ??= $this->organization;
        $user = $this->makeUser($organization, 'member');
        $role = Role::create([
            'slug' => 'worker-'.bin2hex(random_bytes(3)),
            'name' => 'Worker',
            'is_system' => false,
            'organization_id' => $organization->id,
            'permissions' => array_values(array_unique([...$permissions, 'view_products'])),
        ]);
        $user->roles()->syncWithoutDetaching([$role->id]);

        return $user->fresh();
    }

    protected function restrictTo(User $user, Warehouse $warehouse): User
    {
        $user->warehouses()->syncWithoutDetaching([$warehouse->id]);
        app(WarehouseAccessService::class)->setOrganizationRestrictsToAssigned((int) $user->organization_id, true);

        return $user->fresh();
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    protected function approvals(array $settings): void
    {
        $organization = $this->organization->fresh();
        $organization->settings = array_merge((array) ($organization->settings ?? []), [ApprovalSettings::KEY => $settings]);
        $organization->save();
        $this->organization = $organization;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function createCount(array $data, ?User $by = null): CycleCount
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($by ?? $this->manager);
        $count = app(CountPlanner::class)->create($by ?? $this->manager, $data + ['tolerance_percent' => 5, 'tolerance_value' => null]);
        $this->app['auth']->forgetGuards();

        return $count;
    }

    protected function locationCount(?ProductLocation $location = null, array $extra = []): CycleCount
    {
        return $this->createCount(['kind' => 'location', 'location_id' => ($location ?? $this->binA)->id] + $extra);
    }

    protected function skuCount(array $products, array $extra = []): CycleCount
    {
        return $this->createCount(['kind' => 'sku', 'product_ids' => array_map(fn (Product $p) => $p->id, $products)] + $extra);
    }

    protected function line(CycleCount $count, Product $product, ?ProductLocation $location = null): CountLine
    {
        return CountLine::query()
            ->where('count_id', $count->id)
            ->where('product_id', $product->id)
            ->when($location !== null, fn ($q) => $q->where('location_id', $location->id))
            ->firstOrFail();
    }

    // ---------- driving the endpoints ----------

    protected function enter(User $user, CycleCount $count, CountLine $line, int $quantity, ?string $clientId = null): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user)->postJson("/p/cycle-counts/actions/counts/{$count->id}/lines/{$line->id}/entries", [
            'quantity' => $quantity,
            'client_id' => $clientId ?? 'c'.(++$this->clientSeq).bin2hex(random_bytes(4)),
        ]);
    }

    protected function act(User $user, string $uri, array $data = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user)->postJson($uri, $data);
    }

    /**
     * Count every line of the count at the given quantities (by line id),
     * defaulting to the expected quantity.
     *
     * @param  array<int, int>  $quantities
     */
    protected function countAll(CycleCount $count, array $quantities = [], ?User $user = null): void
    {
        foreach (CountLine::query()->where('count_id', $count->id)->orderBy('id')->get() as $line) {
            $this->enter($user ?? $this->counter, $count, $line, $quantities[$line->id] ?? $line->expected_quantity)->assertOk();
        }
    }

    protected function giveReasons(CycleCount $count): void
    {
        $reason = Reason::forOrganization($count->organization_id)->first();

        foreach (CountLine::query()->where('count_id', $count->id)->get() as $line) {
            if ($line->variance() !== 0 && $line->status === CountLine::COUNTED) {
                $this->act($this->reviewer, "/p/cycle-counts/actions/counts/{$count->id}/lines/{$line->id}/reason", ['reason_id' => $reason->id])->assertOk();
            }
        }
    }

    protected function submit(CycleCount $count, ?User $by = null): TestResponse
    {
        return $this->act($by ?? $this->reviewer, "/p/cycle-counts/actions/counts/{$count->id}/submit");
    }

    protected function approve(CycleCount $count, ?User $by = null): TestResponse
    {
        return $this->act($by ?? $this->approver, "/p/cycle-counts/actions/counts/{$count->id}/approve");
    }

    protected function binQuantity(Product $product, ProductLocation $location): int
    {
        return (int) (ProductLocationStock::query()
            ->where('product_id', $product->id)
            ->where('location_id', $location->id)
            ->value('quantity') ?? 0);
    }
}
