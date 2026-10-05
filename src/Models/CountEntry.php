<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A quantity one person counted for a line in one round.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $line_id
 * @property int|null $user_id
 * @property int $round
 * @property int $quantity
 * @property string $client_id
 * @property \Illuminate\Support\Carbon|null $created_at
 */
final class CountEntry extends Model
{
    protected $table = 'plg_cycle_counts_entries';

    protected $fillable = ['organization_id', 'line_id', 'user_id', 'round', 'quantity', 'client_id'];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'line_id' => 'integer',
            'user_id' => 'integer',
            'round' => 'integer',
            'quantity' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<CountLine, $this>
     */
    public function line(): BelongsTo
    {
        return $this->belongsTo(CountLine::class, 'line_id');
    }
}
