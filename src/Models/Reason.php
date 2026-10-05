<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A discrepancy reason code of one organization.
 *
 * @property int $id
 * @property int $organization_id
 * @property string $code
 * @property string $label
 * @property bool $is_active
 */
final class Reason extends Model
{
    /**
     * Created for an organization the first time it opens a review.
     *
     * @var array<string, string>
     */
    public const DEFAULTS = [
        'damaged' => 'Damaged or expired stock',
        'loss' => 'Loss or theft',
        'unrecorded_receipt' => 'Receipt not recorded',
        'unrecorded_shipment' => 'Shipment or pick not recorded',
        'misplaced' => 'Stock in the wrong bin',
        'unit_error' => 'Unit of measure or pack size error',
        'previous_miscount' => 'Earlier count was wrong',
        'other' => 'Other (see note)',
    ];

    protected $table = 'plg_cycle_counts_reasons';

    protected $fillable = ['organization_id', 'code', 'label', 'is_active'];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * The organization's reasons, creating the defaults the first time.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, self>
     */
    public static function forOrganization(int $organizationId, bool $activeOnly = false)
    {
        if (! self::query()->where('organization_id', $organizationId)->exists()) {
            foreach (self::DEFAULTS as $code => $label) {
                self::query()->firstOrCreate(
                    ['organization_id' => $organizationId, 'code' => $code],
                    ['label' => $label, 'is_active' => true],
                );
            }
        }

        return self::query()
            ->where('organization_id', $organizationId)
            ->when($activeOnly, fn ($q) => $q->where('is_active', true))
            ->orderBy('label')
            ->get();
    }
}
