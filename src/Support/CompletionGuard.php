<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Support;

use Illuminate\Support\Facades\Schema;
use Inventoros\Plugins\CycleCounts\Models\CycleCount;

/**
 * Keeps an open cycle count's stock audit from being completed anywhere but
 * here.
 *
 * Core (since Inventoros#254) asks the `stock_audit_completing` filter before
 * it completes an audit. While a count is open its counted quantities are
 * still in the plugin, so completing the audit from the stock audit page
 * would close it without the review and approval steps: the filter refuses,
 * with a reason the page shows. The plugin's own approval and cancel paths
 * complete the audit inside allow().
 *
 * On cores without the filter, an audit completed elsewhere books nothing
 * (no counts were written to it) and the plugin marks its count as closed
 * (CountAccess::syncWithCore()).
 */
final class CompletionGuard
{
    /** @var array<int, true> audit ids the plugin is completing right now */
    private static array $allowed = [];

    /**
     * @template T
     *
     * @param  callable(): T  $complete
     * @return T
     */
    public static function allow(int $auditId, callable $complete): mixed
    {
        self::$allowed[$auditId] = true;

        try {
            return $complete();
        } finally {
            unset(self::$allowed[$auditId]);
        }
    }

    /**
     * The `stock_audit_completing` filter: true lets completion go ahead, a
     * string refuses it with that reason.
     */
    public static function filter(mixed $verdict, mixed $audit = null): mixed
    {
        if ($verdict !== true || ! is_object($audit) || ! isset($audit->id)) {
            return $verdict;
        }

        if (isset(self::$allowed[(int) $audit->id]) || ! Schema::hasTable('plg_cycle_counts_counts')) {
            return $verdict;
        }

        $open = CycleCount::query()
            ->where('stock_audit_id', (int) $audit->id)
            ->whereIn('status', CycleCount::OPEN_STATUSES)
            ->exists();

        return $open
            ? __('cycle-counts::messages.audit_locked')
            : $verdict;
    }
}
