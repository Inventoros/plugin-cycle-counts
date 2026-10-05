<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Support;

use App\Models\User;
use Illuminate\Support\Facades\Route;
use Inventoros\Plugins\CycleCounts\Models\CountLine;
use Inventoros\Plugins\CycleCounts\Models\CycleCount;
use Inventoros\Plugins\CycleCounts\Services\CountPlanner;
use Inventoros\Plugins\CycleCounts\Services\CountRefusal;

/**
 * What Basic Cycle Counts offers other plugins (contract version 1), as two
 * filters. A plugin that plans counts (Advanced Cycle Counts) hands them to
 * Basic so they run through its assignment, blind counting, recounts,
 * review and approval, and reads the per-bin results back. Nothing here
 * depends on any other plugin.
 *
 *   apply_filters('cycle_counts_create_count', null, array $request): ?array
 *
 *   $request: organization_id, actor_id (a user of that organization who may
 *   manage cycle counts: the count is created as them), stock_audit_id (a
 *   draft core audit of that organization, not yet a count), and optional
 *   location_ids (only these bins; 0 = no location), name, blind,
 *   tolerance_percent, tolerance_value, require_second_counter,
 *   max_recounts, assignee_user_id, due_on (Y-m-d), reference.
 *   Answer: ['contract' => 1, 'count_id', 'stock_audit_id', 'lines', 'url'],
 *   or ['contract' => 1, 'error' => code, 'message' => text] when refused
 *   (forbidden, invalid, empty, already_linked, ...). A value another
 *   callback already returned is passed through.
 *
 *   apply_filters('cycle_counts_count_results', null, int $organizationId, int $stockAuditId): ?array
 *
 *   The counted lines of the count behind that audit, once it is completed:
 *   ['contract' => 1, 'count_id', 'status', 'lines' => [[product_id,
 *   location_id, binned, expected, counted, counter_user_id, counted_at,
 *   round, reason_id], ...]]. null when the audit is not a count of this
 *   organization, or the count is not completed.
 */
final class PluginContract
{
    public const VERSION = 1;

    /**
     * @param  array<string, mixed>|mixed  $request
     */
    public static function createCount(mixed $value, mixed $request = null): mixed
    {
        if ($value !== null || ! is_array($request)) {
            return $value;
        }

        $organizationId = (int) ($request['organization_id'] ?? 0);
        $actor = User::query()->where('organization_id', $organizationId)->whereKey((int) ($request['actor_id'] ?? 0))->first();

        if ($organizationId <= 0 || $actor === null) {
            return self::refused('invalid', 'The acting user is not in that organization.');
        }

        $data = ['kind' => CycleCount::KIND_AUDIT, 'stock_audit_id' => (int) ($request['stock_audit_id'] ?? 0)];

        foreach (['name', 'due_on'] as $key) {
            if (isset($request[$key]) && is_string($request[$key])) {
                $data[$key] = $request[$key];
            }
        }
        foreach (['blind', 'require_second_counter'] as $key) {
            if (isset($request[$key])) {
                $data[$key] = (bool) $request[$key];
            }
        }
        foreach (['tolerance_percent', 'tolerance_value'] as $key) {
            if (array_key_exists($key, $request) && ($request[$key] === null || is_numeric($request[$key]))) {
                $data[$key] = $request[$key] === null ? null : max(0, (float) $request[$key]);
            }
        }
        if (isset($request['max_recounts']) && is_numeric($request['max_recounts'])) {
            $data['max_recounts'] = max(0, min(10, (int) $request['max_recounts']));
        }
        if (isset($request['assignee_user_id']) && is_numeric($request['assignee_user_id'])) {
            $data['assignee_user_id'] = (int) $request['assignee_user_id'];
        }
        if (isset($request['location_ids'])) {
            $data['location_ids'] = is_array($request['location_ids']) ? array_values(array_filter($request['location_ids'], 'is_numeric')) : [];
        }
        try {
            $count = app(CountPlanner::class)->create($actor, $data);
        } catch (CountRefusal $refusal) {
            return self::refused($refusal->errorCode, $refusal->getMessage());
        }

        return [
            'contract' => self::VERSION,
            'count_id' => (int) $count->id,
            'stock_audit_id' => (int) $count->stock_audit_id,
            'lines' => CountLine::query()->where('count_id', $count->id)->count(),
            'url' => Route::has('plg.cycle-counts.show') ? route('plg.cycle-counts.show', ['count' => $count->id]) : null,
        ];
    }

    public static function results(mixed $value, mixed $organizationId = null, mixed $stockAuditId = null): mixed
    {
        if ($value !== null || ! is_numeric($organizationId) || ! is_numeric($stockAuditId)) {
            return $value;
        }

        $count = CycleCount::query()
            ->where('organization_id', (int) $organizationId)
            ->where('stock_audit_id', (int) $stockAuditId)
            ->first();

        if ($count === null || $count->status !== CycleCount::COMPLETED) {
            return null;
        }

        $lines = CountLine::query()
            ->where('count_id', $count->id)
            ->whereNotNull('counted_quantity')
            ->orderBy('position')
            ->get()
            ->map(fn (CountLine $line) => [
                'product_id' => (int) $line->product_id,
                'location_id' => $line->location_id === null ? null : (int) $line->location_id,
                'binned' => (bool) $line->binned,
                'expected' => (int) $line->expected_quantity,
                'counted' => (int) $line->counted_quantity,
                'counter_user_id' => $line->last_counter_id === null ? null : (int) $line->last_counter_id,
                'counted_at' => $line->counted_at?->toIso8601String(),
                'round' => (int) $line->round,
                'reason_id' => $line->reason_id === null ? null : (int) $line->reason_id,
            ])
            ->all();

        return ['contract' => self::VERSION, 'count_id' => (int) $count->id, 'status' => $count->status, 'lines' => $lines];
    }

    /**
     * @return array{contract: int, error: string, message: string}
     */
    private static function refused(string $code, string $message): array
    {
        return ['contract' => self::VERSION, 'error' => $code, 'message' => $message];
    }
}
