<?php

namespace App\Http\Controllers;

use App\Exports\HarvestPledgerExport;
use App\Models\Harvest;
use App\Services\Harvest\HarvestPledgerList;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;

/** Downloads of the harvest pledger list. Read-only: they change nothing. */
class HarvestExportController extends Controller
{
    /** The most pledgers one PDF will hold; a longer list goes to Excel or a narrower search. */
    public const PDF_MAX_PLEDGERS = 2000;

    public function excel(Request $request, Harvest $harvest)
    {
        $list = HarvestPledgerList::for($harvest, $request->query('q'));

        return (new HarvestPledgerExport($list, $harvest))->download();
    }

    public function pdf(Request $request, Harvest $harvest)
    {
        $list  = HarvestPledgerList::for($harvest, $request->query('q'));
        $count = $list->rows()->count();

        $most = (int) config('harvest.pdf_max_pledgers', self::PDF_MAX_PLEDGERS);
        if ($count > $most) {
            return redirect()->route('harvests.show', $harvest)->withErrors(['pdf' => 'This list has ' . number_format($count)
                . ' pledgers, too many for a PDF (at most ' . number_format($most)
                . '). Use Export Excel, or type a search to narrow the list first.']);
        }

        $limit = (string) ini_get('memory_limit');
        if ($limit !== '-1' && ini_parse_quantity($limit) < ini_parse_quantity('512M')) {
            ini_set('memory_limit', '512M');
        }

        $pdf = Pdf::loadView('harvests.pdf.pledgers', [
            'harvest'     => $harvest,
            'list'        => $list,
            'campaign'    => $list->campaignTotals(),
            'totals'      => $list->rowTotals(),
            'churchName'  => config('app.name'),
            'generatedAt' => now()->format('M d, Y g:i A'),
        ])->setPaper('a4', 'landscape');

        return $pdf->download(HarvestPledgerExport::filename($harvest, $list->isFiltered(), 'pdf'));
    }
}
