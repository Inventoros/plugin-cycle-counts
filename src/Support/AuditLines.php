<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Support;

use App\Models\Inventory\Product;
use App\Models\Inventory\StockAudit;
use Illuminate\Support\Collection;

/**
 * Whether a core stock audit can be counted here.
 *
 * A count line is a product at a bin, and the lines of a product are written
 * back to its one audit line. Newer cores also make audits with a line per
 * variant, or per bin of a warehouse: such a product has no single line to
 * write to, and writing its difference to each of them would book it more
 * than once.
 */
final class AuditLines
{
    /**
     * @return array{0: string, 1: string}|null [message, error code], or null when every product has one line
     */
    public static function problem(StockAudit $audit): ?array
    {
        $items = $audit->items()->get();

        $variants = $items->filter(fn ($item) => ($item->getAttributes()['product_variant_id'] ?? null) !== null);
        if ($variants->isNotEmpty()) {
            return ['Cycle counts cannot count products with variants ('.self::skus($variants).'). Count them with a stock audit.', 'variants'];
        }

        $repeated = $items->groupBy('product_id')->filter(fn (Collection $lines) => $lines->count() > 1)->flatten(1);
        if ($repeated->isNotEmpty()) {
            return ['This stock audit has a line for each bin of a product ('.self::skus($repeated).'), which cycle counts cannot count. Count it on the stock audit page.', 'audit_per_bin'];
        }

        return null;
    }

    /**
     * Whether the lines of this audit are bins of one warehouse: core then
     * measures and books each line at its own location. (Audits limited to a
     * warehouse exist since Inventoros 2.1.)
     */
    public static function areBinsOfAWarehouse(StockAudit $audit): bool
    {
        return ($audit->getAttributes()['warehouse_id'] ?? null) !== null;
    }

    private static function skus(Collection $items): string
    {
        $skus = Product::withoutGlobalScopes()->whereIn('id', $items->pluck('product_id')->unique()->all())->orderBy('sku')->pluck('sku');

        return $skus->take(5)->implode(', ').($skus->count() > 5 ? ', ...' : '');
    }
}
