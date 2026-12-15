<?php

namespace App\Http\Controllers;

use App\Exports\HarvestPledgerExport;
use App\Models\Harvest;
use App\Services\Harvest\HarvestPledgerList;
use Illuminate\Http\Request;

/** Downloads of the harvest pledger list. Read-only: they change nothing. */
class HarvestExportController extends Controller
{
    public function excel(Request $request, Harvest $harvest)
    {
        $list = HarvestPledgerList::for($harvest, $request->query('q'));

        return (new HarvestPledgerExport($list, $harvest))->download();
    }
}
