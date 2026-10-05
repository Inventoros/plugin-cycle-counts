<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Models;

use App\Models\Inventory\Product;
use App\Models\Inventory\ProductLocation;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One product at one bin (or the product as a whole) on a count.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $count_id
 * @property int $product_id
 * @property int|null $location_id
 * @property bool $binned
 * @property int $expected_quantity
 * @property int|null $counted_quantity
 * @property string $status
 * @property int $round
 * @property int|null $first_counter_id
 * @property int|null $last_counter_id
 * @property \Illuminate\Support\Carbon|null $counted_at
 * @property int|null $reason_id
 * @property string|null $review_note
 * @property int $position
 * @property \Illuminate\Support\Carbon|null $posted_at
 * @property-read CycleCount $cycleCount
 * @property-read Product $product
 * @property-read ProductLocation|null $location
 * @property-read Reason|null $reason
 */
final class CountLine extends Model
{
    /** Waiting for its first count. */
    public const PENDING = 'pending';

    /** A recount was requested; the line waits for the next round. */
    public const RECOUNT = 'recount';

    /** Counted (within tolerance, or out of recounts); ready for review. */
    public const COUNTED = 'counted';

    public const POSTED = 'posted';

    protected $table = 'plg_cycle_counts_lines';

    protected $fillable = [
        'organization_id', 'count_id', 'product_id', 'location_id', 'binned', 'expected_quantity',
        'counted_quantity', 'status', 'round', 'first_counter_id', 'last_counter_id', 'counted_at',
        'reason_id', 'review_note', 'position', 'posted_at',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'count_id' => 'integer',
            'product_id' => 'integer',
            'location_id' => 'integer',
            'binned' => 'boolean',
            'expected_quantity' => 'integer',
            'counted_quantity' => 'integer',
            'round' => 'integer',
            'first_counter_id' => 'integer',
            'last_counter_id' => 'integer',
            'counted_at' => 'datetime',
            'reason_id' => 'integer',
            'position' => 'integer',
            'posted_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<CycleCount, $this>
     */
    public function cycleCount(): BelongsTo
    {
        return $this->belongsTo(CycleCount::class, 'count_id');
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<ProductLocation, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(ProductLocation::class, 'location_id')->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<Reason, $this>
     */
    public function reason(): BelongsTo
    {
        return $this->belongsTo(Reason::class, 'reason_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function lastCounter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'last_counter_id');
    }

    /**
     * @return HasMany<CountEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(CountEntry::class, 'line_id')->orderBy('round');
    }

    /**
     * @return HasMany<Recount, $this>
     */
    public function recounts(): HasMany
    {
        return $this->hasMany(Recount::class, 'line_id')->orderBy('round');
    }

    public function variance(): ?int
    {
        return $this->counted_quantity === null ? null : $this->counted_quantity - $this->expected_quantity;
    }

    public function needsCount(): bool
    {
        return in_array($this->status, [self::PENDING, self::RECOUNT], true);
    }
}
