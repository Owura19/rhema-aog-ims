<?php

namespace App\Http\Controllers;

use App\Exports\FinanceFigures;
use Illuminate\Http\Request;

/** The monthly Income & Expenditure statement on screen; the Excel is Finance › Export (FinanceExport). */
class MonthlyIncomeExpenditureController extends Controller
{
    public function show(Request $request)
    {
        $year = filter_var($request->query('year'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1900, 'max_range' => 2200]]);
        $year = $year === false ? now()->year : $year;

        return view('finance.monthly-ie', ['year' => $year, 'figures' => (new FinanceFigures($year))->build()]);
    }
}
