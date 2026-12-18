<?php

declare(strict_types=1);

namespace Modules\Inventory\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\Enums\AuditResult;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Models\Audit;
use Modules\Inventory\Models\AuditItem;

/**
 * The close summary of an audit (I14): how many items were found, missing
 * or damaged, how many have no result yet, and how many are discrepancies.
 * One aggregate query whatever the number of items.
 *
 * A discrepancy is an item added off the list (`is_added`), or an item found
 * whose asset is registered somewhere else than the audit's location now:
 * another city, or, for a center audit, another center (an asset held by an
 * employee is not judged by its registered center: it is where its holder is).
 * The rule is written once (DISCREPANCY): the count, the list of items
 * (discrepancies()) and the per-item flag of the export (items()) all use it.
 */
final class AuditSummary
{
    /** The condition over `item` (audit item) and `asset`; bindings come from discrepancyBindings(). */
    private const string DISCREPANCY = '(item.is_added = 1 OR (item.result = ? AND (asset.city_id <> ?'
        .' OR (? IS NOT NULL AND asset.center_id IS NOT NULL AND asset.center_id <> ? AND asset.holder_type <> ?))))';

    /**
     * @return array{total: int, found: int, missing: int, damaged: int, unrecorded: int, discrepancies: int}
     */
    public static function of(Audit $audit): array
    {
        $row = DB::table('inventory_audit_items as item')
            ->join('inventory_assets as asset', 'asset.id', '=', 'item.asset_id')
            ->where('item.audit_id', $audit->id)
            ->selectRaw(
                'COUNT(*) as total,'
                .' COALESCE(SUM(item.result = ?), 0) as found,'
                .' COALESCE(SUM(item.result = ?), 0) as missing,'
                .' COALESCE(SUM(item.result = ?), 0) as damaged,'
                .' COALESCE(SUM(item.result IS NULL), 0) as unrecorded,'
                .' COALESCE(SUM('.self::DISCREPANCY.'), 0) as discrepancies',
                [
                    AuditResult::Found->value, AuditResult::Missing->value, AuditResult::Damaged->value,
                    ...self::discrepancyBindings($audit),
                ],
            )
            ->first();

        return [
            'total' => (int) $row->total,
            'found' => (int) $row->found,
            'missing' => (int) $row->missing,
            'damaged' => (int) $row->damaged,
            'unrecorded' => (int) $row->unrecorded,
            'discrepancies' => (int) $row->discrepancies,
        ];
    }

    /**
     * How many items have a result, from the items table alone (what a saved
     * row answers with: cheaper than of()).
     *
     * @return array{recorded: int, total: int}
     */
    public static function progress(int $auditId): array
    {
        $row = DB::table('inventory_audit_items')
            ->where('audit_id', $auditId)
            ->selectRaw('COUNT(*) as total, COALESCE(SUM(result IS NOT NULL), 0) as recorded')
            ->first();

        return ['recorded' => (int) $row->recorded, 'total' => (int) $row->total];
    }

    /**
     * Every item of the audit (`item`) joined to its asset (`asset`), each
     * with an `is_discrepancy` flag from the one rule. Add `with()` and an
     * order as needed.
     *
     * @return Builder<AuditItem>
     */
    public static function items(Audit $audit): Builder
    {
        return AuditItem::query()
            ->from('inventory_audit_items as item')
            ->join('inventory_assets as asset', 'asset.id', '=', 'item.asset_id')
            ->where('item.audit_id', $audit->id)
            ->select('item.*')
            ->selectRaw(self::DISCREPANCY.' as is_discrepancy', self::discrepancyBindings($audit));
    }

    /**
     * Only the discrepancy items, in the order they were listed: the same
     * rows the summary counts.
     *
     * @return Builder<AuditItem>
     */
    public static function discrepancies(Audit $audit): Builder
    {
        return self::items($audit)->whereRaw(self::DISCREPANCY, self::discrepancyBindings($audit))->orderBy('item.id');
    }

    /**
     * @return list<int|string|null>
     */
    private static function discrepancyBindings(Audit $audit): array
    {
        return [AuditResult::Found->value, $audit->city_id, $audit->center_id, $audit->center_id, HolderType::Employee->value];
    }
}
