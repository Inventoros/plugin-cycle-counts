<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Services;

use App\Exceptions\BusinessRuleException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\InvalidStateException;
use App\Models\Inventory\Product;
use App\Models\Inventory\ProductLocationStock;
use App\Models\Inventory\StockAudit;
use App\Models\Inventory\StockAuditItem;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\ProductLocationStockService;
use App\Services\StockAuditReviewService;
use App\Services\StockAuditService;
use App\Support\ApprovalSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Inventoros\Plugins\CycleCounts\Models\CountLine;
use Inventoros\Plugins\CycleCounts\Models\CycleCount;
use Inventoros\Plugins\CycleCounts\Models\Reason;
use Inventoros\Plugins\CycleCounts\Models\Recount;
use Inventoros\Plugins\CycleCounts\Support\AuditLines;
use Inventoros\Plugins\CycleCounts\Support\CompletionGuard;
use Inventoros\Plugins\CycleCounts\Support\Members;
use Inventoros\Plugins\CycleCounts\Support\Permissions;
use ReflectionMethod;
use ReflectionParameter;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Review, approval and the hand-over to core.
 *
 * Review: a reviewer sees expected against counted, asks for recounts and
 * gives every difference a reason code, then submits the count.
 *
 * Approval: an approver who is not the submitter (core's self-approval rule
 * from the organization's approval settings applies to admins) approves or
 * rejects. On approval, in one transaction:
 *
 *  1. the counts are written to the core audit items through
 *     StockAuditService::recordCount() (per product: core's system quantity
 *     plus the bin differences found when the bins were counted, so stock
 *     that moved since stays moved),
 *  2. the core audit is completed through StockAuditService::complete(),
 *     which books one `recount` stock adjustment per product that differs,
 *     referencing the audit, through StockAdjustment::adjust(). When core
 *     asks for a variance review first, the approval is that review: it is
 *     recorded through StockAuditReviewService::decide(), as the approver
 *     and under core's permission and self-approval rules,
 *  3. each counted bin is brought to its counted quantity through core's
 *     ProductLocationStockService::applyDelta() (see settleBins(): core
 *     versions differ in what completion does to bins), so the per-bin
 *     breakdown matches the count and the new totals.
 *
 * Nothing touches stock before approval, and a count is decided once: the
 * count row is locked and re-read, so a second approval (a double click, two
 * approvers) finds it already completed and books nothing.
 */
final class ReviewService
{
    private const REVIEW_PERMISSIONS_NEEDED = 'Differences on this stock audit need a variance review, so approving needs View Stock Audits and Approve Stock Adjustments.';

    public function __construct(
        private readonly CountAccess $access,
        private readonly CountingService $counting,
        private readonly StockAuditService $audits,
        private readonly ProductLocationStockService $bins,
        private readonly ApprovalService $approvals,
    ) {}

    // ---------- review ----------

    /**
     * @throws CountRefusal
     */
    public function requestRecount(User $reviewer, CycleCount $count, int $lineId, ?int $assignTo = null): Recount
    {
        $this->authorize($reviewer, Permissions::REVIEW);

        if ($assignTo !== null) {
            $this->assertRecountAssignee($reviewer, $count, $lineId, $assignTo);
        }

        $recount = DB::transaction(function () use ($reviewer, $count, $lineId, $assignTo) {
            $locked = $this->lock($count, [CycleCount::COUNTING, CycleCount::REVIEW]);
            $line = $this->lockLine($locked, $lineId);

            if ($line->status !== CountLine::COUNTED) {
                throw CountRefusal::conflict('Only a counted line can be recounted.', 'not_counted');
            }

            if ($line->round >= 250) {
                throw CountRefusal::conflict('This line has been recounted too many times.', 'too_many_recounts');
            }

            $recount = $this->counting->requestRecount($locked, $line, (int) $line->counted_quantity, Recount::TRIGGER_REVIEWER, $reviewer, $assignTo);
            $locked->forceFill(['status' => CycleCount::COUNTING])->save();

            return $recount;
        });

        DB::afterCommit(fn () => do_action('cycle_counts_recount_requested', $recount->line, $count));

        return $recount;
    }

    /**
     * Give an open recount to a particular person (for example when the only
     * assignee counted it first and a second counter is required).
     *
     * @throws CountRefusal
     */
    public function assignRecount(User $manager, CycleCount $count, int $lineId, ?int $userId): Recount
    {
        $this->authorize($manager, Permissions::MANAGE);

        if ($userId !== null) {
            $this->assertRecountAssignee($manager, $count, $lineId, $userId);
        }

        return DB::transaction(function () use ($count, $lineId, $userId) {
            $locked = $this->lock($count, [CycleCount::COUNTING]);
            $line = $this->lockLine($locked, $lineId);
            $recount = $this->access->openRecount($line);

            if ($recount === null) {
                throw CountRefusal::conflict('This line has no open recount.', 'no_recount');
            }

            $recount->forceFill(['assigned_to' => $userId])->save();

            return $recount;
        });
    }

    /**
     * @throws CountRefusal
     */
    public function setReason(User $reviewer, CycleCount $count, int $lineId, ?int $reasonId, ?string $note): CountLine
    {
        $this->authorize($reviewer, Permissions::REVIEW);

        if ($reasonId !== null && ! Reason::query()->where('organization_id', $count->organization_id)->where('is_active', true)->whereKey($reasonId)->exists()) {
            throw CountRefusal::invalid('Choose one of your reason codes.', 'reason_id');
        }

        return DB::transaction(function () use ($count, $lineId, $reasonId, $note) {
            $locked = $this->lock($count, [CycleCount::COUNTING, CycleCount::REVIEW]);
            $line = $this->lockLine($locked, $lineId);

            if ($line->status !== CountLine::COUNTED) {
                throw CountRefusal::conflict('Give a reason once the line is counted.', 'not_counted');
            }

            $line->forceFill([
                'reason_id' => $reasonId,
                'review_note' => $note === null ? null : mb_substr(trim($note), 0, 500),
            ])->save();

            return $line;
        });
    }

    /**
     * @throws CountRefusal
     */
    public function submit(User $reviewer, CycleCount $count): CycleCount
    {
        $this->authorize($reviewer, Permissions::REVIEW);

        $submitted = DB::transaction(function () use ($reviewer, $count) {
            $locked = $this->lock($count, [CycleCount::REVIEW]);

            $lines = CountLine::query()->where('count_id', $locked->id)->get();

            if ($lines->contains(fn (CountLine $line) => $line->status !== CountLine::COUNTED)) {
                throw CountRefusal::conflict('Every line must be counted first.', 'not_counted');
            }

            $missing = $lines->filter(fn (CountLine $line) => $line->variance() !== 0 && $line->reason_id === null)->count();
            if ($missing > 0) {
                throw CountRefusal::invalid("Give a reason for every difference ({$missing} still without one).", 'reasons_missing');
            }

            $locked->forceFill([
                'status' => CycleCount::PENDING_APPROVAL,
                'submitted_by' => $reviewer->id,
                'submitted_at' => now(),
                'decided_by' => null,
                'decided_at' => null,
                'decision_note' => null,
            ])->save();

            return $locked;
        });

        DB::afterCommit(fn () => do_action('cycle_counts_count_submitted', $submitted, $reviewer));

        return $submitted;
    }

    // ---------- approval ----------

    /**
     * Whether $approver may decide this count, and if not, why.
     */
    public function approvalBlocker(User $approver, CycleCount $count): ?string
    {
        if (! Permissions::allows($approver, Permissions::APPROVE)) {
            return 'You may not approve cycle counts (this needs Approve cycle counts and Manage Stock Audits).';
        }

        if (! $this->access->canSeeLocation($approver, $count)) {
            return 'You do not have access to the warehouse this count is in.';
        }

        if ($count->submitted_by === $approver->id) {
            $settings = ApprovalSettings::forOrganization($count->organization_id);
            if (! ($approver->isAdmin() && $settings->adminsCanSelfApprove)) {
                return 'You submitted this count, so someone else has to approve it.';
            }
        }

        if ($this->needsVarianceReview($count)) {
            return $this->varianceReviewBlocker($approver, $count);
        }

        // When the organization sends stock adjustments to approval, booking
        // the differences of this count needs the same approval permission.
        if ($this->needsAdjustmentApprover($count) && ! $approver->hasPermission(ApprovalService::permissionFor(ApprovalService::STOCK_ADJUSTMENT))) {
            return 'Your organization requires approval for adjustments this size, so approving needs Approve Stock Adjustments.';
        }

        return null;
    }

    /**
     * @throws CountRefusal
     */
    public function approve(User $approver, CycleCount $count, ?string $note = null): CycleCount
    {
        $blocker = $this->approvalBlocker($approver, $count);
        if ($blocker !== null) {
            throw CountRefusal::forbidden($blocker);
        }

        try {
            $approved = DB::transaction(function () use ($approver, $count, $note) {
                $locked = CycleCount::query()->whereKey($count->id)->lockForUpdate()->firstOrFail();

                if ($locked->status !== CycleCount::PENDING_APPROVAL) {
                    throw CountRefusal::conflict('This count has already been decided.', 'already_decided');
                }

                // Every read up to the product locks takes a lock itself: on
                // MySQL the first plain read fixes what the later ones see,
                // and a movement that commits while we wait for the products
                // would be missed and undone.
                $audit = StockAudit::query()->whereKey($locked->stock_audit_id)->lockForUpdate()->first();
                if ($audit === null || $audit->status !== 'in_progress') {
                    throw CountRefusal::conflict('The stock audit behind this count was completed or removed outside cycle counts; nothing was booked.', 'closed_in_core');
                }

                $lines = CountLine::query()->where('count_id', $locked->id)->lockForUpdate()->get();

                // Lock every product once, in id order, before core books
                // anything: the bin moves below run under the same locks.
                $products = Product::withoutGlobalScopes()->withTrashed()
                    ->whereIn('id', $lines->pluck('product_id')->unique()->all())
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $problem = AuditLines::problem($audit);
                if ($problem !== null) {
                    throw CountRefusal::conflict($problem[0].' Nothing was booked.', $problem[1]);
                }

                $before = $this->binSnapshot($lines);

                $this->writeCountsToAudit($locked, $audit, $lines, $products, $approver);

                $posted = $this->completeAudit($audit, $lines, $approver, $note);

                $this->settleBins($lines, $before, $products);

                foreach ($lines as $line) {
                    $line->forceFill(['status' => CountLine::POSTED, 'posted_at' => now()])->save();
                }

                $locked->forceFill([
                    'status' => CycleCount::COMPLETED,
                    'decided_by' => $approver->id,
                    'decided_at' => now(),
                    'decision_note' => $note === null ? null : mb_substr(trim($note), 0, 1000),
                    'completed_at' => now(),
                    'adjustments_posted' => $posted,
                ])->save();

                return $locked;
            });
        } catch (AuthorizationException $e) {
            throw CountRefusal::forbidden($e->getMessage());
        } catch (BusinessRuleException $e) {
            throw CountRefusal::conflict($e->getMessage(), 'core_rule');
        }

        DB::afterCommit(fn () => do_action('cycle_counts_count_completed', $approved, $approver));

        return $approved;
    }

    /**
     * @throws CountRefusal
     */
    public function reject(User $approver, CycleCount $count, string $note): CycleCount
    {
        if (! Permissions::allows($approver, Permissions::APPROVE)) {
            throw CountRefusal::forbidden('You may not reject cycle counts.');
        }

        if (trim($note) === '') {
            throw CountRefusal::invalid('Say why the count is sent back.', 'note');
        }

        return DB::transaction(function () use ($approver, $count, $note) {
            $locked = $this->lock($count, [CycleCount::PENDING_APPROVAL]);

            $locked->forceFill([
                'status' => CycleCount::REVIEW,
                'decided_by' => $approver->id,
                'decided_at' => now(),
                'decision_note' => mb_substr(trim($note), 0, 1000),
            ])->save();

            return $locked;
        });
    }

    // ---------- management ----------

    /**
     * @throws CountRefusal
     */
    public function assign(User $manager, CycleCount $count, ?int $userId, ?int $teamId, ?string $dueOn): CycleCount
    {
        $this->authorize($manager, Permissions::MANAGE);
        app(CountPlanner::class)->assertAssignee($count->organization_id, $userId, $teamId);

        return DB::transaction(function () use ($count, $userId, $teamId, $dueOn) {
            $locked = $this->lock($count, CycleCount::OPEN_STATUSES);
            $locked->forceFill([
                'assignee_user_id' => $userId,
                'assignee_team_id' => $teamId,
                'due_on' => $dueOn,
            ])->save();

            return $locked;
        });
    }

    /**
     * Cancel an open count. The core audit is closed without booking
     * anything: no count reaches it, and core leaves uncounted items alone.
     *
     * @throws CountRefusal
     */
    public function cancel(User $manager, CycleCount $count): CycleCount
    {
        $this->authorize($manager, Permissions::MANAGE);

        try {
            return DB::transaction(function () use ($manager, $count) {
                $locked = $this->lock($count, CycleCount::OPEN_STATUSES);

                $audit = StockAudit::query()->whereKey($locked->stock_audit_id)->first();
                if ($audit !== null && $audit->status === 'in_progress') {
                    if (StockAuditItem::query()->where('stock_audit_id', $audit->id)->whereNotNull('counted_quantity')->exists()) {
                        throw CountRefusal::conflict('Someone recorded counts on the stock audit itself; finish or clear it on the stock audit page.', 'audit_has_counts');
                    }
                    CompletionGuard::allow($audit->id, fn () => $this->audits->complete($audit, $manager, allowUncounted: true));
                }

                Recount::query()
                    ->whereIn('line_id', CountLine::query()->where('count_id', $locked->id)->select('id'))
                    ->where('status', Recount::OPEN)
                    ->update(['status' => Recount::CANCELLED]);

                $locked->forceFill(['status' => CycleCount::CANCELLED, 'decided_by' => $manager->id, 'decided_at' => now()])->save();

                return $locked;
            });
        } catch (AuthorizationException $e) {
            throw CountRefusal::forbidden($e->getMessage());
        } catch (BusinessRuleException $e) {
            throw CountRefusal::conflict($e->getMessage(), 'core_rule');
        }
    }

    // ---------- helpers ----------

    /**
     * Quantities of every bin that holds a counted binned product, read
     * under the product locks just before core completes the audit.
     *
     * @param  \Illuminate\Support\Collection<int, CountLine>  $lines
     * @return array<int, array<int, int>> product id => [location id => quantity]
     */
    private function binSnapshot($lines): array
    {
        $productIds = $lines->filter(fn (CountLine $line) => $line->binned)->pluck('product_id')->unique()->all();

        $snapshot = [];
        foreach (ProductLocationStock::query()->whereIn('product_id', $productIds)->get() as $row) {
            $snapshot[(int) $row->product_id][(int) $row->location_id] = (int) $row->quantity;
        }

        return $snapshot;
    }

    /**
     * Bring every bin of the counted products to exactly what the count
     * says: its quantity before completion plus the counted bin's
     * difference (bins not on the count keep theirs).
     *
     * Core decides on its own what completion does to the bins: before
     * Inventoros#254 it left them alone (product totals only); since then a
     * location audit books into the audited bin and an organization-wide
     * one drains shortfalls in fulfilment order and puts overages in the
     * primary bin. Comparing against the snapshot, rather than adding the
     * differences again, gives the same per-bin result on every core and
     * never books a difference twice. Only products that had bins before are
     * corrected, so a bin core seeds for a never-binned product stays; a bin
     * core adds to a binned product is emptied again. Units missing from a
     * bin are gone, held or not, as they are for core's own recounts.
     *
     * @param  \Illuminate\Support\Collection<int, CountLine>  $lines
     * @param  array<int, array<int, int>>  $before
     * @param  \Illuminate\Support\Collection<int, Product>  $products
     */
    private function settleBins($lines, array $before, $products): void
    {
        $asCorrection = in_array('respectHolds', array_map(fn (ReflectionParameter $parameter) => $parameter->getName(), (new ReflectionMethod($this->bins, 'applyDelta'))->getParameters()), true)
            ? ['respectHolds' => false]
            : []; // Inventoros 2.0 has no bin holds.

        $target = $before;
        foreach ($lines as $line) {
            if ($line->binned && $line->location_id !== null && isset($before[$line->product_id])) {
                $target[$line->product_id][$line->location_id] = ($before[$line->product_id][$line->location_id] ?? 0)
                    + (int) $line->counted_quantity - $line->expected_quantity;
            }
        }

        foreach ($target as $productId => $bins) {
            $now = ProductLocationStock::query()->where('product_id', $productId)->pluck('quantity', 'location_id');

            // Lower bins first, so stock moving between bins never needs a
            // bin to go below zero on the way.
            $corrections = [];
            foreach ($bins + $now->map(fn () => 0)->all() as $locationId => $quantity) {
                $delta = $quantity - (int) ($now[$locationId] ?? 0);
                if ($delta !== 0) {
                    $corrections[$locationId] = $delta;
                }
            }
            asort($corrections);

            foreach ($corrections as $locationId => $delta) {
                try {
                    $this->bins->applyDelta($products[$productId], (int) $locationId, $delta, ...['allowNegativeBin' => false] + $asCorrection);
                } catch (InsufficientStockException) {
                    throw $this->binMoved();
                }
            }
        }
    }

    /**
     * The net difference per product, as core will book it.
     *
     * @return array<int, int> product id => difference
     */
    public function netByProduct(CycleCount $count): array
    {
        $net = [];

        foreach (CountLine::query()->where('count_id', $count->id)->get() as $line) {
            if ($line->counted_quantity === null) {
                continue;
            }
            $net[$line->product_id] = ($net[$line->product_id] ?? 0) + ($line->counted_quantity - $line->expected_quantity);
        }

        return $net;
    }

    /**
     * Complete the core audit, recording its variance review first when core
     * asks for one.
     *
     * Core decides whether the review is needed and refuses the completion
     * with `unreviewed_variances` until it is recorded (a refused completion
     * books nothing). Cores without the review never answer that.
     *
     * @param  \Illuminate\Support\Collection<int, CountLine>  $lines
     */
    private function completeAudit(StockAudit $audit, $lines, User $approver, ?string $note): int
    {
        $complete = fn (): int => CompletionGuard::allow($audit->id, fn () => $this->audits->complete($audit->fresh(), $approver, allowUncounted: true));

        try {
            return $complete();
        } catch (InvalidStateException $e) {
            if ($e->errorCode !== 'unreviewed_variances' || ! class_exists(StockAuditReviewService::class)) {
                throw $e;
            }
        }

        $this->reviewVariances($audit->fresh(), $lines, $approver, $note);

        return $complete();
    }

    /**
     * Record this approval as core's variance review of the counted products
     * that differ. Audit lines that are not on the count are not reviewed:
     * the approver never saw them.
     *
     * @param  \Illuminate\Support\Collection<int, CountLine>  $lines
     */
    private function reviewVariances(StockAudit $audit, $lines, User $approver, ?string $note): void
    {
        $note = trim((string) $note);
        $notes = mb_substr('Basic Cycle Counts approval'.($note === '' ? '' : ': '.$note), 0, 500);

        foreach ($audit->items()->whereIn('product_id', $lines->pluck('product_id')->unique()->all())->orderBy('id')->get() as $item) {
            if (! StockAuditReviewService::needsReview($item)) {
                continue;
            }

            try {
                app(StockAuditReviewService::class)->decide($audit, $item, $approver, 'approved', $item->count_revision, $notes);
            } catch (InvalidStateException $e) {
                throw $e->errorCode === 'self_approval' ? CountRefusal::forbidden($e->getMessage()) : $e;
            } catch (HttpException $e) {
                throw $e->getStatusCode() === 403 ? CountRefusal::forbidden(self::REVIEW_PERMISSIONS_NEEDED) : $e;
            }
        }
    }

    /**
     * Whether core will ask for a variance review before it books this
     * count: the audit requires one, or (since Inventoros 2.6) the
     * organization sends stock adjustments to approval, whatever the size of
     * the difference.
     */
    private function needsVarianceReview(CycleCount $count): bool
    {
        if (! class_exists(StockAuditReviewService::class)) {
            return false;
        }

        $audit = StockAudit::query()->whereKey($count->stock_audit_id)->first();
        $required = (bool) $audit?->require_variance_approval
            || (method_exists(StockAuditService::class, 'organizationRequiresReview') && StockAuditService::organizationRequiresReview((int) $count->organization_id));

        return $required && array_filter($this->netByProduct($count)) !== [];
    }

    /**
     * Why core would not take the variance review from $approver, checked up
     * front so the review page can say it. Core checks again when it records
     * the review.
     */
    private function varianceReviewBlocker(User $approver, CycleCount $count): ?string
    {
        if (! $approver->hasPermission('view_stock_audits') || ! $approver->hasPermission(ApprovalService::permissionFor(ApprovalService::STOCK_ADJUSTMENT))) {
            return self::REVIEW_PERMISSIONS_NEEDED;
        }

        if ($approver->isAdmin() && ApprovalSettings::forOrganization($count->organization_id)->adminsCanSelfApprove) {
            return null;
        }

        // Core records one counter per audit line. A line here can be several
        // bins, and having counted any of them makes it the approver's own.
        $counted = CountLine::query()
            ->where('count_id', $count->id)
            ->where('last_counter_id', $approver->id)
            ->whereIn('product_id', array_keys(array_filter($this->netByProduct($count))))
            ->exists();

        return $counted ? 'You counted stock that differs on this count, so someone else has to approve it.' : null;
    }

    private function needsAdjustmentApprover(CycleCount $count): bool
    {
        if (! ApprovalSettings::forOrganization($count->organization_id)->stockAdjustmentsEnabled) {
            return false;
        }

        foreach ($this->netByProduct($count) as $productId => $delta) {
            if ($delta === 0) {
                continue;
            }

            $product = Product::withoutGlobalScopes()->withTrashed()->find($productId);
            if ($product !== null && $this->approvals->stockAdjustmentNeedsApproval($product, null, $delta)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Roll the bin lines up into the core audit items: per product, core's
     * system quantity plus the sum of the bin differences (bins not on the
     * count are taken as recorded), so core books exactly that sum. Recorded
     * under the last counter when they may still reach the location, else
     * under whoever submitted the count, else under the approver.
     *
     * The system quantity is the one from when the audit started, or, since
     * Inventoros 2.6, the stock on hand when the count is recorded (which is
     * now). They differ only when stock moved in between: the count is
     * measured against what is on hand, and once more against the system
     * quantity core kept when that is another one.
     *
     * @param  \Illuminate\Support\Collection<int, CountLine>  $lines
     * @param  \Illuminate\Support\Collection<int, Product>  $products  locked by the caller
     */
    private function writeCountsToAudit(CycleCount $count, StockAudit $audit, $lines, $products, User $approver): void
    {
        $byProduct = $lines->groupBy('product_id');
        $people = User::query()->whereIn('id', $lines->pluck('last_counter_id')->push($count->submitted_by)->filter()->unique()->all())->get()->keyBy('id');

        foreach ($audit->items()->get() as $item) {
            $productLines = $byProduct->get($item->product_id);
            if ($productLines === null) {
                continue;
            }

            $difference = $productLines->sum(fn (CountLine $line) => (int) $line->counted_quantity - $line->expected_quantity);
            $product = $products[$item->product_id];
            $locationId = AuditLines::areBinsOfAWarehouse($audit) ? $item->location_id : $audit->warehouse_location_id;
            $onHand = $locationId === null ? (int) $product->stock : $this->bins->onHandAt($product, (int) $locationId);
            $counted = $onHand + $difference;

            if ($counted < 0) {
                // Already below zero on record: nothing to book here, and
                // core cannot take a count below zero.
                if ($difference === 0) {
                    continue;
                }

                throw $locationId === null ? $this->stockMoved($product) : $this->binMoved();
            }
            $bins = $productLines->count();
            $note = 'Basic Cycle Counts: '.$bins.' '.($bins === 1 ? 'line' : 'lines').' counted';

            // The approver comes last: core does not let people approve a
            // count recorded under their own name.
            $candidates = array_values(array_filter([
                $people->get($productLines->last()->last_counter_id),
                $people->get($count->submitted_by),
                $approver,
            ]));

            $this->recordCount($audit, $item, $candidates, $counted, $note);

            if ((int) $item->system_quantity !== $onHand) {
                $counted = (int) $item->system_quantity + $difference;
                if ($counted < 0) {
                    throw $this->stockMoved($product);
                }
                $this->recordCount($audit, $item, $candidates, $counted, $note);
            }

            // Core books this without asking whether the total can take it.
            $booked = $counted - (int) $item->system_quantity;
            if ($booked < 0 && (int) $product->stock + $booked < 0) {
                throw $this->stockMoved($product);
            }
        }
    }

    /**
     * Record the count under the first of $candidates core accepts.
     *
     * @param  array<int, User>  $candidates
     */
    private function recordCount(StockAudit $audit, StockAuditItem $item, array $candidates, int $counted, string $note): void
    {
        foreach ($candidates as $index => $candidate) {
            try {
                $this->audits->recordCount($audit, $item, $candidate, $counted, $note);

                return;
            } catch (AuthorizationException $e) {
                if ($index === array_key_last($candidates)) {
                    throw $e;
                }
            }
        }
    }

    private function stockMoved(Product $product): CountRefusal
    {
        return CountRefusal::conflict(
            "Stock of {$product->sku} left after it was counted, so booking its difference would take it below zero. Send the count back and request a recount.",
            'stock_moved',
        );
    }

    private function binMoved(): CountRefusal
    {
        return CountRefusal::conflict(
            'Stock left a counted bin after it was counted, so its difference cannot be booked. Send the count back and request a recount of that bin.',
            'bin_moved',
        );
    }

    /**
     * @param  array<int, string>  $statuses
     */
    private function lock(CycleCount $count, array $statuses): CycleCount
    {
        $locked = CycleCount::query()->whereKey($count->id)->lockForUpdate()->firstOrFail();

        if (! in_array($locked->status, $statuses, true)) {
            throw CountRefusal::conflict('This count has moved on; reload it.', 'invalid_status');
        }

        return $locked;
    }

    private function lockLine(CycleCount $count, int $lineId): CountLine
    {
        $line = CountLine::query()->where('count_id', $count->id)->whereKey($lineId)->lockForUpdate()->first();

        if ($line === null) {
            throw CountRefusal::notFound('That line is not on this count.');
        }

        return $line;
    }

    private function authorize(User $user, string $permission): void
    {
        if (! Permissions::allows($user, $permission)) {
            throw CountRefusal::forbidden();
        }
    }

    private function assertRecountAssignee(User $actor, CycleCount $count, int $lineId, int $userId): void
    {
        $assignee = Members::userIn($userId, (int) $count->organization_id);

        if ($assignee === null) {
            throw CountRefusal::invalid('That person is not in your organization.', 'assigned_to');
        }

        if (! Permissions::allows($assignee, Permissions::COUNT) && ! Permissions::allows($assignee, Permissions::MANAGE)) {
            throw CountRefusal::invalid('That person may not count stock.', 'assigned_to');
        }

        if (! $this->access->canSeeLocation($assignee, $count)) {
            throw CountRefusal::invalid('That person has no access to the warehouse this count is in.', 'assigned_to');
        }

        $line = CountLine::query()->where('count_id', $count->id)->whereKey($lineId)->first();

        if ($line !== null && $count->require_second_counter && in_array($userId, $this->access->countersOf($line), true)) {
            throw CountRefusal::invalid('That person already counted this line; a second counter is required.', 'assigned_to');
        }
    }
}
