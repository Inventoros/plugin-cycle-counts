<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Models;

use App\Models\Inventory\ProductLocation;
use App\Models\Inventory\StockAudit;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A cycle count: the plugin's layer over one core stock audit.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $stock_audit_id
 * @property string $kind
 * @property int|null $location_id
 * @property bool $blind
 * @property string $status
 * @property int|null $assignee_user_id
 * @property int|null $assignee_team_id
 * @property \Illuminate\Support\Carbon|null $due_on
 * @property string $tolerance_percent
 * @property string|null $tolerance_value
 * @property bool $require_second_counter
 * @property int $max_recounts
 * @property int|null $created_by
 * @property int|null $submitted_by
 * @property \Illuminate\Support\Carbon|null $submitted_at
 * @property int|null $decided_by
 * @property \Illuminate\Support\Carbon|null $decided_at
 * @property string|null $decision_note
 * @property \Illuminate\Support\Carbon|null $completed_at
 * @property int $adjustments_posted
 * @property-read StockAudit $audit
 * @property-read \Illuminate\Database\Eloquent\Collection<int, CountLine> $lines
 */
final class CycleCount extends Model
{
    public const KIND_LOCATION = 'location';

    public const KIND_SKU = 'sku';

    public const KIND_AUDIT = 'audit';

    public const KINDS = [self::KIND_LOCATION, self::KIND_SKU, self::KIND_AUDIT];

    /** Counting is under way (some lines still need a count or a recount). */
    public const COUNTING = 'counting';

    /** Every line is counted; a reviewer checks the differences. */
    public const REVIEW = 'review';

    /** Submitted by a reviewer, waiting for an approver. */
    public const PENDING_APPROVAL = 'pending_approval';

    /** Approved: counts written to the core audit, which was completed. */
    public const COMPLETED = 'completed';

    public const CANCELLED = 'cancelled';

    /** The core audit was completed or removed outside this plugin. */
    public const CLOSED_IN_CORE = 'closed_in_core';

    public const OPEN_STATUSES = [self::COUNTING, self::REVIEW, self::PENDING_APPROVAL];

    protected $table = 'plg_cycle_counts_counts';

    protected $fillable = [
        'organization_id', 'stock_audit_id', 'kind', 'location_id', 'blind', 'status',
        'assignee_user_id', 'assignee_team_id', 'due_on', 'tolerance_percent', 'tolerance_value',
        'require_second_counter', 'max_recounts', 'created_by', 'submitted_by', 'submitted_at',
        'decided_by', 'decided_at', 'decision_note', 'completed_at', 'adjustments_posted',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'stock_audit_id' => 'integer',
            'location_id' => 'integer',
            'blind' => 'boolean',
            'assignee_user_id' => 'integer',
            'assignee_team_id' => 'integer',
            'due_on' => 'date',
            'tolerance_percent' => 'decimal:2',
            'tolerance_value' => 'decimal:2',
            'require_second_counter' => 'boolean',
            'max_recounts' => 'integer',
            'created_by' => 'integer',
            'submitted_by' => 'integer',
            'submitted_at' => 'datetime',
            'decided_by' => 'integer',
            'decided_at' => 'datetime',
            'completed_at' => 'datetime',
            'adjustments_posted' => 'integer',
        ];
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForOrganization(Builder $query, int $organizationId): Builder
    {
        return $query->where($this->qualifyColumn('organization_id'), $organizationId);
    }

    /**
     * @return BelongsTo<StockAudit, $this>
     */
    public function audit(): BelongsTo
    {
        return $this->belongsTo(StockAudit::class, 'stock_audit_id')->withTrashed();
    }

    /**
     * @return BelongsTo<ProductLocation, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(ProductLocation::class, 'location_id')->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_user_id');
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'assignee_team_id');
    }

    /**
     * @return HasMany<CountLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(CountLine::class, 'count_id')->orderBy('position')->orderBy('id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    public function isOverdue(): bool
    {
        return $this->due_on !== null && $this->isOpen() && $this->due_on->endOfDay()->isPast();
    }

    public function isUnassigned(): bool
    {
        return $this->assignee_user_id === null && $this->assignee_team_id === null;
    }
}
