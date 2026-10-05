<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Services;

use App\Models\Inventory\StockAudit;
use App\Models\User;
use App\Services\WarehouseAccessService;
use Illuminate\Support\Collection;
use Inventoros\Plugins\CycleCounts\Models\CountEntry;
use Inventoros\Plugins\CycleCounts\Models\CountLine;
use Inventoros\Plugins\CycleCounts\Models\CycleCount;
use Inventoros\Plugins\CycleCounts\Models\Recount;
use Inventoros\Plugins\CycleCounts\Models\Team;
use Inventoros\Plugins\CycleCounts\Support\Permissions;

/**
 * Who may see and count what.
 *
 *  - Every count belongs to one organization; another organization's count
 *    is "not found", never "forbidden".
 *  - Warehouse access is core's: a count at a location is reachable only by
 *    users who may access that location's warehouse; a count with no
 *    location (a SKU count across bins) only by unrestricted users, exactly
 *    as for the core stock audit behind it.
 *  - A counter counts what is assigned to them, to a team they are in, or to
 *    nobody. Managers may count anything.
 *  - A recount assigned to someone is theirs alone. When a count requires a
 *    second counter, nobody who already counted a line may recount it.
 */
final class CountAccess
{
    public function __construct(private readonly WarehouseAccessService $warehouses) {}

    /**
     * The count, within the user's organization and warehouses, with its
     * status brought in line with the core audit behind it.
     *
     * @throws CountRefusal
     */
    public function find(User $user, int|string $id): CycleCount
    {
        $count = CycleCount::query()
            ->forOrganization((int) $user->organization_id)
            ->whereKey((int) $id)
            ->first();

        if ($count === null) {
            throw CountRefusal::notFound();
        }

        if (! $this->canSeeLocation($user, $count)) {
            throw CountRefusal::forbidden('You do not have access to the warehouse this count is in.');
        }

        return $this->syncWithCore($count);
    }

    public function canSeeLocation(User $user, CycleCount $count): bool
    {
        return $this->warehouses->canAccessLocation($user, $count->location_id);
    }

    /**
     * When someone completes (or deletes) the core audit outside the plugin,
     * the count can no longer post anything: mark it so.
     */
    public function syncWithCore(CycleCount $count): CycleCount
    {
        if (! $count->isOpen()) {
            return $count;
        }

        $audit = StockAudit::withTrashed()->find($count->stock_audit_id);

        if ($audit === null || $audit->trashed() || $audit->status !== 'in_progress') {
            $count->forceFill(['status' => CycleCount::CLOSED_IN_CORE])->save();
        }

        return $count;
    }

    public function isAssigned(User $user, CycleCount $count): bool
    {
        if ($count->isUnassigned() || $count->assignee_user_id === $user->id) {
            return true;
        }

        return $count->assignee_team_id !== null && in_array($count->assignee_team_id, Team::idsFor($user), true);
    }

    /**
     * Whether the user may count on this count at all (first counts).
     */
    public function mayCount(User $user, CycleCount $count): bool
    {
        if (! $this->canSeeLocation($user, $count)) {
            return false;
        }

        if (Permissions::allows($user, Permissions::MANAGE)) {
            return true;
        }

        return Permissions::allows($user, Permissions::COUNT) && $this->isAssigned($user, $count);
    }

    /**
     * Users who already counted the line (any round).
     *
     * @return array<int, int>
     */
    public function countersOf(CountLine $line): array
    {
        if ($line->relationLoaded('entries')) {
            return $line->entries->pluck('user_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        }

        return CountEntry::query()
            ->where('line_id', $line->id)
            ->whereNotNull('user_id')
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    public function openRecount(CountLine $line): ?Recount
    {
        if ($line->relationLoaded('recounts')) {
            return $line->recounts->first(fn (Recount $r) => $r->round === $line->round && $r->status === Recount::OPEN);
        }

        return Recount::query()
            ->where('line_id', $line->id)
            ->where('round', $line->round)
            ->where('status', Recount::OPEN)
            ->first();
    }

    /**
     * Whether the user may enter the next count for this line now.
     */
    public function canCountLine(User $user, CycleCount $count, CountLine $line): bool
    {
        if ($count->status !== CycleCount::COUNTING || $line->count_id !== $count->id || ! $line->needsCount()) {
            return false;
        }

        if ($line->status === CountLine::PENDING) {
            return $this->mayCount($user, $count);
        }

        if ($count->require_second_counter && in_array($user->id, $this->countersOf($line), true)) {
            return false;
        }

        $recount = $this->openRecount($line);

        if ($recount?->assigned_to !== null) {
            return $recount->assigned_to === $user->id
                && $this->canSeeLocation($user, $count)
                && (Permissions::allows($user, Permissions::COUNT) || Permissions::allows($user, Permissions::MANAGE));
        }

        return $this->mayCount($user, $count);
    }

    /**
     * Open counts with at least one line the user may count now, soonest due
     * first, with the number of such lines.
     *
     * @return Collection<int, array{count: CycleCount, to_count: int, recounts: int}>
     */
    public function queueFor(User $user): Collection
    {
        if (! Permissions::allows($user, Permissions::COUNT) && ! Permissions::allows($user, Permissions::MANAGE)) {
            return collect();
        }

        $counts = CycleCount::query()
            ->forOrganization((int) $user->organization_id)
            ->where('status', CycleCount::COUNTING)
            ->with(['lines.entries', 'lines.recounts', 'location', 'assignee:id,name', 'team:id,name'])
            ->orderByRaw('due_on is null')
            ->orderBy('due_on')
            ->orderBy('id')
            ->limit(200)
            ->get();

        return $counts
            ->map(function (CycleCount $count) use ($user) {
                $this->syncWithCore($count);
                if ($count->status !== CycleCount::COUNTING) {
                    return null;
                }

                $mine = $count->lines->filter(fn (CountLine $line) => $this->canCountLine($user, $count, $line));

                return $mine->isEmpty() ? null : [
                    'count' => $count,
                    'to_count' => $mine->count(),
                    'recounts' => $mine->where('status', CountLine::RECOUNT)->count(),
                ];
            })
            ->filter()
            ->values();
    }
}
