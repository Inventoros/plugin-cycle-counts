<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A request to count a line again (round 2 and on).
 *
 * @property int $id
 * @property int $organization_id
 * @property int $line_id
 * @property int $round
 * @property string $trigger
 * @property int $variance
 * @property string|null $variance_percent
 * @property string|null $variance_value
 * @property int|null $requested_by
 * @property int|null $assigned_to
 * @property string $status
 * @property \Illuminate\Support\Carbon|null $completed_at
 */
final class Recount extends Model
{
    public const TRIGGER_TOLERANCE = 'tolerance';

    public const TRIGGER_REVIEWER = 'reviewer';

    public const OPEN = 'open';

    public const DONE = 'done';

    public const CANCELLED = 'cancelled';

    protected $table = 'plg_cycle_counts_recounts';

    protected $fillable = [
        'organization_id', 'line_id', 'round', 'trigger', 'variance', 'variance_percent',
        'variance_value', 'requested_by', 'assigned_to', 'status', 'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'line_id' => 'integer',
            'round' => 'integer',
            'variance' => 'integer',
            'variance_percent' => 'decimal:2',
            'variance_value' => 'decimal:2',
            'requested_by' => 'integer',
            'assigned_to' => 'integer',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<CountLine, $this>
     */
    public function line(): BelongsTo
    {
        return $this->belongsTo(CountLine::class, 'line_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }
}
