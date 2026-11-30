<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Services;

use App\Models\Inventory\Product;
use App\Models\Inventory\ProductLocationStock;
use App\Models\Inventory\StockAudit;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\ProductLocationStockService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Inventoros\Plugins\CycleCounts\Models\CountEntry;
use Inventoros\Plugins\CycleCounts\Models\CountLine;
use Inventoros\Plugins\CycleCounts\Models\CycleCount;
use Inventoros\Plugins\CycleCounts\Models\Recount;
use Inventoros\Plugins\CycleCounts\Support\AuditLines;

/**
 * Records counted quantities. Counting never touches stock or the core
 * audit: counts stay in the plugin until the count is approved, so nothing
 * can be booked before the review and approval steps.
 *
 * Safe against double submission: the same client_id is a replay (no
 * change); a second person submitting the same round of the same line loses
 * on the count and line row locks (and, failing that, on the unique
 * (line, round) index) and is told the line is already counted.
 */
final class CountingService
{
    public function __construct(
        private readonly CountAccess $access,
        private readonly ApprovalService $approvals,
        private readonly ProductLocationStockService $bins,
    ) {}

    /**
     * @return array{line: CountLine, replayed: bool, recount_requested: bool}
     *
     * @throws CountRefusal
     */
    public function submit(User $user, CycleCount $count, int $lineId, int $quantity, string $clientId): array
    {
        if ($quantity < 0 || $quantity > 10_000_000) {
            throw CountRefusal::invalid('Enter a quantity of zero or more.', 'quantity');
        }

        $clientId = trim($clientId);
        if ($clientId === '' || strlen($clientId) > 64) {
            throw CountRefusal::invalid('Missing request id.', 'client_id');
        }

        $replay = CountEntry::query()
            ->where('organization_id', $count->organization_id)
            ->where('line_id', $lineId)
            ->where('client_id', $clientId)
            ->first();

        if ($replay !== null) {
            return ['line' => CountLine::query()->findOrFail($lineId), 'replayed' => true, 'recount_requested' => false];
        }

        $recountRequested = false;

        try {
            $line = DB::transaction(function () use ($user, $count, $lineId, $quantity, $clientId, &$recountRequested) {
                $locked = CycleCount::query()->whereKey($count->id)->lockForUpdate()->firstOrFail();

                if ($locked->status !== CycleCount::COUNTING) {
                    throw CountRefusal::conflict('This count is not open for counting.', 'not_counting');
                }

                $line = CountLine::query()
                    ->where('count_id', $locked->id)
                    ->whereKey($lineId)
                    ->lockForUpdate()
                    ->first();

                if ($line === null) {
                    throw CountRefusal::notFound('That line is not on this count.');
                }

                if (! $line->needsCount()) {
                    throw CountRefusal::conflict('This line has already been counted.', 'already_counted');
                }

                // Before anything is read without a lock: on MySQL the first
                // plain read fixes what the later ones see, and a movement
                // that commits while we wait for this lock would be missed.
                $product = Product::withoutGlobalScopes()->withTrashed()->whereKey($line->product_id)->lockForUpdate()->first();

                if (! $this->access->canCountLine($user, $locked, $line)) {
                    throw CountRefusal::forbidden($this->whyNot($user, $locked, $line));
                }

                CountEntry::create([
                    'organization_id' => $locked->organization_id,
                    'line_id' => $line->id,
                    'user_id' => $user->id,
                    'round' => $line->round,
                    'quantity' => $quantity,
                    'client_id' => $clientId,
                ]);

                $previous = $line->counted_quantity;
                $isRecount = $line->status === CountLine::RECOUNT;

                if ($isRecount) {
                    Recount::query()
                        ->where('line_id', $line->id)
                        ->where('round', $line->round)
                        ->update(['status' => Recount::DONE, 'completed_at' => now()]);
                }

                $line->fill([
                    'expected_quantity' => $this->expectedNow($locked, $line, $product),
                    'counted_quantity' => $quantity,
                    'first_counter_id' => $line->first_counter_id ?? $user->id,
                    'last_counter_id' => $user->id,
                    'counted_at' => now(),
                ]);

                // A recount that repeats the previous count confirms it.
                $confirmed = $isRecount && $previous === $quantity;

                if (! $confirmed && $this->outsideTolerance($locked, $line, $quantity) && $line->round - 1 < $locked->max_recounts) {
                    $this->requestRecount($locked, $line, $quantity, Recount::TRIGGER_TOLERANCE, null);
                    $recountRequested = true;
                } else {
                    $line->status = CountLine::COUNTED;
                    $line->save();
                }

                if (! CountLine::query()->where('count_id', $locked->id)->whereIn('status', [CountLine::PENDING, CountLine::RECOUNT])->exists()) {
                    $locked->forceFill(['status' => CycleCount::REVIEW])->save();
                }

                return $line;
            });
        } catch (QueryException $e) {
            if (! in_array((string) $e->getCode(), ['23000', '23505'], true)) {
                throw $e;
            }

            // The unique (line, client) or (line, round) index caught a race
            // the row locks could not (e.g. SQLite has no row locks).
            $again = CountEntry::query()->where('line_id', $lineId)->where('client_id', $clientId)->exists();
            if ($again) {
                return ['line' => CountLine::query()->findOrFail($lineId), 'replayed' => true, 'recount_requested' => false];
            }

            throw CountRefusal::conflict('This line has already been counted.', 'already_counted');
        }

        if ($recountRequested) {
            DB::afterCommit(fn () => do_action('cycle_counts_recount_requested', $line, $count));
        }

        return ['line' => $line, 'replayed' => false, 'recount_requested' => $recountRequested];
    }

    /**
     * What the records say is there at the moment it is counted. Stock that
     * moved since the count was created (or since the previous round) is
     * already gone from, or added to, the shelf: measured against an older
     * quantity it would be booked a second time.
     *
     * @param  Product|null  $product  locked by the caller
     */
    private function expectedNow(CycleCount $count, CountLine $line, ?Product $product): int
    {
        if ($product === null || ($line->binned && $line->location_id === null)) {
            return $line->expected_quantity;
        }

        // A product counted as a whole may have been put into bins since.
        $inBin = $line->binned || ($this->countsOneBin($count, $line) && ProductLocationStock::query()->where('product_id', $product->id)->exists());

        return $inBin ? $this->bins->quantityAt($product, (int) $line->location_id) : (int) $product->stock;
    }

    /**
     * Whether core measures this line at its location, not over the whole
     * organization.
     */
    private function countsOneBin(CycleCount $count, CountLine $line): bool
    {
        if ($count->location_id !== null) {
            return true;
        }

        $audit = $line->location_id === null ? null : StockAudit::query()->whereKey($count->stock_audit_id)->first();

        return $audit !== null && AuditLines::areBinsOfAWarehouse($audit);
    }

    /**
     * Open the next round of a line. Must run inside a transaction holding
     * the count and line locks.
     */
    public function requestRecount(CycleCount $count, CountLine $line, int $counted, string $trigger, ?User $requestedBy, ?int $assignTo = null): Recount
    {
        $line->status = CountLine::RECOUNT;
        $line->round = $line->round + 1;
        $line->save();

        $variance = VarianceMath::variance($line->expected_quantity, $counted);

        return Recount::create([
            'organization_id' => $count->organization_id,
            'line_id' => $line->id,
            'round' => $line->round,
            'trigger' => $trigger,
            'variance' => $variance,
            'variance_percent' => VarianceMath::percent($line->expected_quantity, $counted),
            'variance_value' => $this->value($line, $variance),
            'requested_by' => $requestedBy?->id,
            'assigned_to' => $assignTo,
            'status' => Recount::OPEN,
        ]);
    }

    public function outsideTolerance(CycleCount $count, CountLine $line, int $counted): bool
    {
        $variance = VarianceMath::variance($line->expected_quantity, $counted);

        return VarianceMath::exceeds(
            $line->expected_quantity,
            $counted,
            (float) $count->tolerance_percent,
            $this->value($line, $variance),
            $count->tolerance_value === null ? null : (float) $count->tolerance_value,
        );
    }

    /**
     * |variance| x unit cost, the way core values a stock adjustment.
     */
    public function value(CountLine $line, int $variance): ?float
    {
        if ($variance === 0) {
            return 0.0;
        }

        $product = $line->relationLoaded('product') && $line->product !== null
            ? $line->product
            : Product::withoutGlobalScopes()->withTrashed()->find($line->product_id);

        return $product === null ? null : $this->approvals->adjustmentValue($product, null, $variance);
    }

    private function whyNot(User $user, CycleCount $count, CountLine $line): string
    {
        if ($line->status === CountLine::RECOUNT && $count->require_second_counter
            && in_array($user->id, $this->access->countersOf($line), true)) {
            return 'This recount needs a second counter: someone who has not counted this line yet.';
        }

        return 'This count is assigned to someone else.';
    }
}
