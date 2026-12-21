<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\CsvExport;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Modules\Inventory\Models\Audit;
use Modules\Inventory\Models\AuditItem;
use Modules\Inventory\Support\AuditSummary;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Every item of one audit as a CSV (I14): tag, category, name, result, note,
 * who checked and when, and whether it is a discrepancy (the same condition as
 * the summary's count). The audit is read through Audit::visibleTo (another
 * city's is a 404) and `view` is checked; CsvExport keeps a cell that starts
 * like a formula (a note, a brand) from running in a spreadsheet.
 */
final class AuditExportController extends Controller
{
    public function __invoke(int $audit): StreamedResponse
    {
        $record = Audit::query()->visibleTo(Auth::user())->findOrFail($audit);

        Gate::authorize('view', $record);

        $headings = array_map(
            fn (string $column): string => __('inventory.audits.export.'.$column),
            ['tag', 'category', 'name', 'result', 'note', 'checked_by', 'checked_at', 'discrepancy'],
        );

        $rows = AuditSummary::items($record)
            ->with(['asset:id,asset_tag,category_id,brand,model', 'asset.category:id,name_en,name_ar', 'checkedBy:id'])
            ->orderBy('item.id')
            ->lazy(200)
            ->map(fn (AuditItem $item): array => [
                $item->asset->asset_tag,
                $item->asset->category->name,
                trim($item->asset->brand.' '.$item->asset->model),
                $item->result?->label() ?? __('inventory.audits.export.not_checked'),
                $item->note,
                $item->checkedBy?->name,
                $item->checked_at?->format('Y-m-d H:i'),
                __($item->getAttribute('is_discrepancy') ? 'common.yes' : 'common.no'),
            ]);

        return CsvExport::download('stock-take_'.$record->id.'_'.now()->format('Y-m-d').'.csv', $headings, $rows);
    }
}
