<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Services;

use App\Models\Inventory\StockAudit;
use App\Models\User;
use Inventoros\Plugins\CycleCounts\Models\CountEntry;
use Inventoros\Plugins\CycleCounts\Models\CountLine;
use Inventoros\Plugins\CycleCounts\Models\CycleCount;
use Inventoros\Plugins\CycleCounts\Models\Recount;

/**
 * Everything the plugin sends to a browser or API client about a count.
 *
 * Two views of a line:
 *  - counterLine(): for the person counting. On a blind count it carries no
 *    expected quantity, no other person's count, no difference and no stock
 *    figure of any kind; only what to count (product, bin) and the viewer's
 *    own entries.
 *  - reviewLine(): for reviewers and approvers: expected, counted, the
 *    difference, its percentage and value, every round and the reason.
 *
 * Keeping both in one class keeps the blind rule in one place, and the tests
 * search every counter response for the expected quantities.
 */
final class CountView
{
    public function __construct(
        private readonly CountAccess $access,
        private readonly CountingService $counting,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function summary(CycleCount $count): array
    {
        $count->loadMissing(['location', 'assignee:id,name', 'team:id,name']);
        $lines = $count->relationLoaded('lines') ? $count->lines : $count->lines()->get();
        $audit = StockAudit::withTrashed()->find($count->stock_audit_id);

        return [
            'id' => $count->id,
            'number' => $audit?->audit_number,
            'name' => $audit?->name,
            'kind' => $count->kind,
            'status' => $count->status,
            'blind' => $count->blind,
            'location' => $count->location ? ['id' => $count->location->id, 'code' => $count->location->code, 'name' => $count->location->name] : null,
            'assignee' => $count->assignee ? ['id' => $count->assignee->id, 'name' => $count->assignee->name] : null,
            'team' => $count->team ? ['id' => $count->team->id, 'name' => $count->team->name] : null,
            'due_on' => $count->due_on?->toDateString(),
            'overdue' => $count->isOverdue(),
            'progress' => [
                'total' => $lines->count(),
                'counted' => $lines->whereIn('status', [CountLine::COUNTED, CountLine::POSTED])->count(),
                'recount' => $lines->where('status', CountLine::RECOUNT)->count(),
            ],
            'created_at' => $count->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function counterLine(User $viewer, CycleCount $count, CountLine $line): array
    {
        $line->loadMissing(['product' => fn ($q) => $q->withTrashed(), 'location', 'entries']);

        $mine = $line->entries->where('user_id', $viewer->id)->sortBy('round')->last();
        $canCount = $this->access->canCountLine($viewer, $count, $line);

        // A line the viewer already counted reads "done" for them, even when
        // it went on to a recount by someone else: on a blind count, telling
        // the first counter a recount was needed would hint at the expected
        // quantity.
        $state = match (true) {
            $canCount && $line->status === CountLine::RECOUNT => 'recount',
            $canCount => 'to_count',
            $mine !== null => 'done',
            $line->needsCount() => 'waiting',
            default => 'done',
        };

        $view = [
            'id' => $line->id,
            'product' => [
                'id' => $line->product_id,
                'sku' => $line->product?->sku,
                'name' => $line->product?->name,
                'barcode' => $line->product?->barcode,
            ],
            'location' => $line->location ? ['id' => $line->location->id, 'code' => $line->location->code, 'name' => $line->location->name] : null,
            'state' => $state,
            'can_count' => $canCount,
            'my_count' => $mine?->quantity,
        ];

        if (! $count->blind) {
            $view['expected'] = $line->expected_quantity;
        }

        return $view;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function counterLines(User $viewer, CycleCount $count): array
    {
        return $count->lines()
            ->with(['product' => fn ($q) => $q->withoutGlobalScopes()->withTrashed(), 'location', 'entries', 'recounts'])
            ->get()
            ->map(fn (CountLine $line) => $this->counterLine($viewer, $count, $line))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function reviewLine(CountLine $line): array
    {
        $line->loadMissing(['product' => fn ($q) => $q->withoutGlobalScopes()->withTrashed(), 'location', 'entries.user:id,name', 'recounts', 'reason']);

        $variance = $line->variance();

        return [
            'id' => $line->id,
            'product' => [
                'id' => $line->product_id,
                'sku' => $line->product?->sku,
                'name' => $line->product?->name,
            ],
            'location' => $line->location ? ['id' => $line->location->id, 'code' => $line->location->code, 'name' => $line->location->name] : null,
            'binned' => $line->binned,
            'status' => $line->status,
            'round' => $line->round,
            'expected' => $line->expected_quantity,
            'counted' => $line->counted_quantity,
            'variance' => $variance,
            'variance_percent' => $variance === null ? null : VarianceMath::percent($line->expected_quantity, (int) $line->counted_quantity),
            'variance_value' => $variance === null ? null : $this->counting->value($line, $variance),
            'entries' => $line->entries->map(fn (CountEntry $entry) => [
                'round' => $entry->round,
                'quantity' => $entry->quantity,
                'user' => $entry->user?->name,
                'at' => $entry->created_at?->toIso8601String(),
            ])->values()->all(),
            'recounts' => $line->recounts->map(fn (Recount $recount) => [
                'round' => $recount->round,
                'trigger' => $recount->trigger,
                'status' => $recount->status,
                'assigned_to' => $recount->assigned_to,
            ])->values()->all(),
            'reason_id' => $line->reason_id,
            'reason' => $line->reason?->label,
            'review_note' => $line->review_note,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function reviewLines(CycleCount $count): array
    {
        return $count->lines()
            ->get()
            ->map(fn (CountLine $line) => $this->reviewLine($line))
            ->all();
    }
}
