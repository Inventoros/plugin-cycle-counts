<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Services;

use App\Models\User;
use App\Services\WarehouseAccessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Inventoros\Plugins\CycleCounts\Models\CountLine;
use Inventoros\Plugins\CycleCounts\Models\CycleCount;

/**
 * Count history per SKU and per location: every approved line, newest first,
 * with simple variance figures (how often the count matched the records,
 * the net and absolute differences). Trend analysis and accuracy analytics
 * belong to Advanced Cycle Counts.
 */
final class HistoryService
{
    public function __construct(private readonly WarehouseAccessService $warehouses) {}

    /**
     * @return array{lines: array<int, array<string, mixed>>, stats: array<string, int|float|null>, by_product: array<int, array<string, mixed>>}
     */
    public function for(User $viewer, ?int $productId, ?int $locationId, int $limit = 200): array
    {
        $query = $this->base($viewer)
            ->when($productId !== null, fn (Builder $q) => $q->where('plg_cycle_counts_lines.product_id', $productId))
            ->when($locationId !== null, fn (Builder $q) => $q->where('plg_cycle_counts_lines.location_id', $locationId));

        $lines = (clone $query)
            ->with(['product' => fn ($q) => $q->withoutGlobalScopes()->withTrashed(), 'location', 'reason', 'cycleCount.audit'])
            ->orderByDesc('plg_cycle_counts_lines.posted_at')
            ->orderByDesc('plg_cycle_counts_lines.id')
            ->limit($limit)
            ->get();

        return [
            'lines' => $lines->map(fn (CountLine $line) => [
                'id' => $line->id,
                'count_id' => $line->count_id,
                'number' => $line->cycleCount?->audit?->audit_number,
                'posted_at' => $line->posted_at?->toIso8601String(),
                'product' => ['id' => $line->product_id, 'sku' => $line->product?->sku, 'name' => $line->product?->name],
                'location' => $line->location ? ['id' => $line->location->id, 'code' => $line->location->code] : null,
                'expected' => $line->expected_quantity,
                'counted' => $line->counted_quantity,
                'variance' => $line->variance(),
                'variance_percent' => VarianceMath::percent($line->expected_quantity, (int) $line->counted_quantity),
                'reason' => $line->reason?->label,
            ])->all(),
            'stats' => $this->stats((clone $query)->get(['plg_cycle_counts_lines.expected_quantity', 'plg_cycle_counts_lines.counted_quantity', 'plg_cycle_counts_lines.count_id'])),
            'by_product' => $productId === null ? $this->byProduct(clone $query) : [],
        ];
    }

    /**
     * @param  Collection<int, CountLine>  $lines
     * @return array<string, int|float|null>
     */
    public function stats(Collection $lines): array
    {
        $total = $lines->count();
        $exact = $lines->filter(fn (CountLine $l) => (int) $l->counted_quantity === (int) $l->expected_quantity)->count();
        $variances = $lines->map(fn (CountLine $l) => (int) $l->counted_quantity - (int) $l->expected_quantity);
        $absolute = $variances->sum(fn (int $v) => abs($v));

        return [
            'counts' => $lines->pluck('count_id')->unique()->count(),
            'lines' => $total,
            'exact' => $exact,
            'accuracy_percent' => $total === 0 ? null : round($exact / $total * 100, 1),
            'net_variance' => (int) $variances->sum(),
            'absolute_variance' => (int) $absolute,
            'mean_absolute_variance' => $total === 0 ? null : round($absolute / $total, 2),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function byProduct(Builder $query): array
    {
        return $query
            ->with(['product' => fn ($q) => $q->withoutGlobalScopes()->withTrashed()])
            ->get()
            ->groupBy('product_id')
            ->map(function (Collection $lines) {
                $first = $lines->first();
                $stats = $this->stats($lines);

                return [
                    'product' => ['id' => $first->product_id, 'sku' => $first->product?->sku, 'name' => $first->product?->name],
                    'last_counted' => $lines->max('posted_at')?->toIso8601String(),
                ] + $stats;
            })
            ->sortByDesc('absolute_variance')
            ->take(50)
            ->values()
            ->all();
    }

    /**
     * Approved lines of the viewer's organization, in warehouses they may
     * access (lines with no location only for unrestricted users).
     *
     * @return Builder<CountLine>
     */
    private function base(User $viewer): Builder
    {
        $query = CountLine::query()
            ->select('plg_cycle_counts_lines.*')
            ->join('plg_cycle_counts_counts', 'plg_cycle_counts_counts.id', '=', 'plg_cycle_counts_lines.count_id')
            ->where('plg_cycle_counts_lines.organization_id', $viewer->organization_id)
            ->where('plg_cycle_counts_counts.status', CycleCount::COMPLETED)
            ->where('plg_cycle_counts_lines.status', CountLine::POSTED);

        $warehouseIds = $this->warehouses->accessibleWarehouseIds($viewer);

        if ($warehouseIds !== null) {
            $query->whereIn('plg_cycle_counts_lines.location_id', function ($q) use ($warehouseIds, $viewer) {
                $q->select('id')->from('product_locations')
                    ->where('organization_id', $viewer->organization_id)
                    ->whereIn('warehouse_id', $warehouseIds === [] ? [0] : $warehouseIds);
            });
        }

        return $query;
    }
}
