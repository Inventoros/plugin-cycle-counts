<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Http\Controllers;

use App\Models\Inventory\ProductLocation;
use App\Models\Inventory\StockAudit;
use App\Models\User;
use App\Services\WarehouseAccessService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inventoros\Plugins\CycleCounts\Models\CycleCount;
use Inventoros\Plugins\CycleCounts\Models\Reason;
use Inventoros\Plugins\CycleCounts\Models\Team;
use Inventoros\Plugins\CycleCounts\Services\CountAccess;
use Inventoros\Plugins\CycleCounts\Services\CountRefusal;
use Inventoros\Plugins\CycleCounts\Services\CountView;
use Inventoros\Plugins\CycleCounts\Services\HistoryService;
use Inventoros\Plugins\CycleCounts\Services\ReviewService;
use Inventoros\Plugins\CycleCounts\Support\Members;
use Inventoros\Plugins\CycleCounts\Support\Permissions;
use Inventoros\Plugins\CycleCounts\Support\Settings;

/**
 * Props of the plugin's pages. register_page() calls these per request, only
 * for users who passed the page's permission check; each one checks the
 * finer rules (organization, warehouse, assignment) itself.
 */
final class PagesController
{
    /**
     * @return array<string, mixed>
     */
    public static function queue(User $user): array
    {
        $access = app(CountAccess::class);
        $view = app(CountView::class);

        $mine = $access->queueFor($user)->map(fn (array $row) => $view->summary($row['count']) + [
            'to_count' => $row['to_count'],
            'recounts' => $row['recounts'],
            'count_url' => route('plg.cycle-counts.count', $row['count']->id),
            'sheet_url' => route('plg.cycle-counts.sheet', $row['count']->id),
        ])->all();

        $canReview = Permissions::allows($user, Permissions::REVIEW);
        $canApprove = Permissions::allows($user, Permissions::APPROVE);
        $canManage = Permissions::allows($user, Permissions::MANAGE);

        $open = [];
        if ($canReview || $canApprove || $canManage) {
            $open = CycleCount::query()
                ->forOrganization((int) $user->organization_id)
                ->whereIn('status', CycleCount::OPEN_STATUSES)
                ->with(['lines', 'location', 'assignee:id,name', 'team:id,name'])
                ->orderByRaw('due_on is null')
                ->orderBy('due_on')
                ->orderByDesc('id')
                ->limit(100)
                ->get()
                ->filter(fn (CycleCount $count) => $access->canSeeLocation($user, $count))
                ->map(fn (CycleCount $count) => $access->syncWithCore($count))
                ->filter(fn (CycleCount $count) => $count->isOpen())
                ->map(fn (CycleCount $count) => $view->summary($count) + ['show_url' => route('plg.cycle-counts.show', $count->id)])
                ->values()
                ->all();
        }

        return [
            'myCounts' => $mine,
            'openCounts' => $open,
            'can' => ['review' => $canReview, 'approve' => $canApprove, 'manage' => $canManage],
            'urls' => [
                'create' => $canManage ? route('plg.cycle-counts.create') : null,
                'history' => ($canReview || $canApprove || $canManage) ? route('plg.cycle-counts.history') : null,
                'settings' => $canManage ? route('plg.cycle-counts.settings') : null,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function create(User $user): array
    {
        abort_unless(Permissions::allows($user, Permissions::MANAGE), 403);

        $organizationId = (int) $user->organization_id;
        $warehouses = app(WarehouseAccessService::class);

        $locations = ProductLocation::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->with('warehouse:id,name')
            ->orderBy('code')
            ->limit(1000)
            ->get()
            ->filter(fn (ProductLocation $location) => $warehouses->canAccessLocation($user, $location))
            ->map(fn (ProductLocation $location) => [
                'id' => $location->id,
                'code' => $location->code,
                'name' => $location->name,
                'warehouse' => $location->warehouse?->name,
            ])
            ->values()
            ->all();

        $linked = CycleCount::query()->forOrganization($organizationId)->pluck('stock_audit_id');

        $drafts = StockAudit::query()
            ->where('organization_id', $organizationId)
            ->where('status', 'draft')
            ->whereNotIn('id', $linked)
            ->withCount('items')
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->filter(fn (StockAudit $audit) => $warehouses->canAccessLocation($user, $audit->warehouse_location_id))
            ->map(fn (StockAudit $audit) => [
                'id' => $audit->id,
                'number' => $audit->audit_number,
                'name' => $audit->name,
                'items' => $audit->items_count,
                'scheduled' => $audit->cycle_count_schedule_id !== null,
            ])
            ->values()
            ->all();

        return [
            'locations' => $locations,
            'drafts' => $drafts,
            'counters' => self::counters($organizationId),
            'teams' => Team::query()->where('organization_id', $organizationId)->orderBy('name')->get(['id', 'name'])->all(),
            'defaults' => Settings::for($organizationId)->all(),
            'restricted' => $warehouses->isRestricted($user),
            'urls' => [
                'store' => route('plg.cycle-counts.actions.counts.store'),
                'products' => route('plg.cycle-counts.actions.products'),
                'back' => route('plg.cycle-counts.queue'),
            ],
        ];
    }

    /**
     * The review page: expected against counted, recounts, reasons,
     * submission and approval.
     *
     * @return array<string, mixed>
     */
    public static function show(Request $request, User $user): array
    {
        $count = self::count($request, $user);
        $view = app(CountView::class);
        $review = app(ReviewService::class);

        $canReview = Permissions::allows($user, Permissions::REVIEW);
        $canApprove = Permissions::allows($user, Permissions::APPROVE);
        $canManage = Permissions::allows($user, Permissions::MANAGE);

        abort_unless($canReview || $canApprove || $canManage, 403);

        $audit = StockAudit::withTrashed()->find($count->stock_audit_id);

        return [
            'count' => $view->summary($count) + [
                'tolerance_percent' => (float) $count->tolerance_percent,
                'tolerance_value' => $count->tolerance_value === null ? null : (float) $count->tolerance_value,
                'require_second_counter' => $count->require_second_counter,
                'max_recounts' => $count->max_recounts,
                'submitted_at' => $count->submitted_at?->toIso8601String(),
                'submitted_by' => $count->submitted_by ? User::find($count->submitted_by)?->name : null,
                'decided_at' => $count->decided_at?->toIso8601String(),
                'decided_by' => $count->decided_by ? User::find($count->decided_by)?->name : null,
                'decision_note' => $count->decision_note,
                'adjustments_posted' => $count->adjustments_posted,
            ],
            'lines' => $view->reviewLines($count),
            'reasons' => Reason::forOrganization($count->organization_id, activeOnly: true)->map(fn (Reason $r) => ['id' => $r->id, 'label' => $r->label])->all(),
            'counters' => $canManage ? self::counters($count->organization_id) : [],
            'teams' => $canManage ? Team::query()->where('organization_id', $count->organization_id)->orderBy('name')->get(['id', 'name'])->all() : [],
            'can' => [
                'review' => $canReview,
                'approve' => $canApprove && $count->status === CycleCount::PENDING_APPROVAL && $review->approvalBlocker($user, $count) === null,
                'manage' => $canManage,
            ],
            'approvalBlocker' => $canApprove && $count->status === CycleCount::PENDING_APPROVAL ? $review->approvalBlocker($user, $count) : null,
            'urls' => self::actionUrls($count) + [
                'audit' => $audit && ! $audit->trashed() && Route::has('stock-audits.show') ? route('stock-audits.show', $audit->id) : null,
                'back' => route('plg.cycle-counts.queue'),
            ],
        ];
    }

    /**
     * The counting screen. Blind counts carry no expected quantity at all.
     *
     * @return array<string, mixed>
     */
    public static function counting(Request $request, User $user): array
    {
        $count = self::count($request, $user);
        abort_unless(Permissions::allows($user, Permissions::COUNT) || Permissions::allows($user, Permissions::MANAGE), 403);

        $view = app(CountView::class);

        return [
            'count' => $view->summary($count),
            'lines' => $view->counterLines($user, $count),
            'urls' => [
                'entry' => route('plg.cycle-counts.actions.entries', ['count' => $count->id, 'line' => '__LINE__']),
                'sheet' => route('plg.cycle-counts.sheet', $count->id),
                'back' => route('plg.cycle-counts.queue'),
            ],
        ];
    }

    /**
     * A printable count sheet: what to count and where, with a box to write
     * the quantity. Same blind rule as the counting screen.
     *
     * @return array<string, mixed>
     */
    public static function sheet(Request $request, User $user): array
    {
        $count = self::count($request, $user);
        $view = app(CountView::class);

        $lines = array_map(static fn (array $line) => array_intersect_key($line, array_flip(['id', 'product', 'location', 'expected'])), $view->counterLines($user, $count));

        return [
            'count' => $view->summary($count),
            'lines' => $lines,
            'printedBy' => $user->name,
            'urls' => ['back' => route('plg.cycle-counts.queue')],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function history(Request $request, User $user): array
    {
        $productId = $request->integer('product') ?: null;
        $locationId = $request->integer('location') ?: null;

        $locations = ProductLocation::query()
            ->where('organization_id', $user->organization_id)
            ->orderBy('code')
            ->limit(1000)
            ->get(['id', 'code', 'name', 'warehouse_id'])
            ->filter(fn (ProductLocation $l) => app(WarehouseAccessService::class)->canAccessLocation($user, $l))
            ->map(fn (ProductLocation $l) => ['id' => $l->id, 'code' => $l->code, 'name' => $l->name])
            ->values()
            ->all();

        return app(HistoryService::class)->for($user, $productId, $locationId) + [
            'filters' => ['product' => $productId, 'location' => $locationId],
            'locations' => $locations,
            'urls' => ['self' => route('plg.cycle-counts.history'), 'back' => route('plg.cycle-counts.queue')],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function settings(User $user): array
    {
        abort_unless(Permissions::allows($user, Permissions::MANAGE), 403);
        $organizationId = (int) $user->organization_id;

        return [
            'settings' => Settings::for($organizationId)->all(),
            'reasons' => Reason::forOrganization($organizationId)->map(fn (Reason $r) => ['id' => $r->id, 'code' => $r->code, 'label' => $r->label, 'is_active' => $r->is_active])->all(),
            'teams' => Team::query()->where('organization_id', $organizationId)->with('members:id,name')->orderBy('name')->get()
                ->map(fn (Team $team) => ['id' => $team->id, 'name' => $team->name, 'members' => $team->members->map(fn ($m) => ['id' => $m->id, 'name' => $m->name])->all()])
                ->all(),
            'counters' => self::counters($organizationId),
            'urls' => [
                'settings' => route('plg.cycle-counts.actions.settings'),
                'reasons' => route('plg.cycle-counts.actions.reasons.store'),
                'teams' => route('plg.cycle-counts.actions.teams.store'),
                'back' => route('plg.cycle-counts.queue'),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function actionUrls(CycleCount $count): array
    {
        return [
            'recount' => route('plg.cycle-counts.actions.recount', ['count' => $count->id, 'line' => '__LINE__']),
            'assignRecount' => route('plg.cycle-counts.actions.recount.assign', ['count' => $count->id, 'line' => '__LINE__']),
            'reason' => route('plg.cycle-counts.actions.reason', ['count' => $count->id, 'line' => '__LINE__']),
            'submit' => route('plg.cycle-counts.actions.submit', $count->id),
            'approve' => route('plg.cycle-counts.actions.approve', $count->id),
            'reject' => route('plg.cycle-counts.actions.reject', $count->id),
            'assign' => route('plg.cycle-counts.actions.assign', $count->id),
            'cancel' => route('plg.cycle-counts.actions.cancel', $count->id),
            'count' => route('plg.cycle-counts.count', $count->id),
            'sheet' => route('plg.cycle-counts.sheet', $count->id),
        ];
    }

    /**
     * People who may be given counting work.
     *
     * @return array<int, array{id: int, name: string}>
     */
    public static function counters(int $organizationId): array
    {
        return Members::query($organizationId)
            ->orderBy('users.name')
            ->limit(500)
            ->get()
            ->map(fn (User $u) => Members::userIn($u, $organizationId))
            ->filter()
            ->filter(fn (User $u) => Permissions::allows($u, Permissions::COUNT) || Permissions::allows($u, Permissions::MANAGE))
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])
            ->values()
            ->all();
    }

    private static function count(Request $request, User $user): CycleCount
    {
        try {
            return app(CountAccess::class)->find($user, (string) $request->route('count'));
        } catch (CountRefusal $e) {
            abort($e->status, $e->getMessage());
        }
    }
}
