<?php

namespace App\Http\Controllers;

use App\Models\FinanceHistoryImport;
use App\Services\Finance\FinanceHistoryImporter;
use App\Services\Finance\HistoryReclass;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Finance › Financial Reports › History import: load the Jan to Jun 2026 workbook figures. Super Admin only. */
class FinanceHistoryController extends Controller
{
    public function index()
    {
        return view('finance.history-import', ['imports' => FinanceHistoryImport::with('importer')->orderByDesc('id')->get(), 'check' => null,
            'reclass' => app(HistoryReclass::class)->preview()]);
    }

    /** Posts the one reclassification entry (Dr 3200 / Cr 3100), only when the typed amount equals the imported surplus. */
    public function reclass(Request $request, HistoryReclass $reclass)
    {
        $request->validate(['amount' => ['required', 'string', 'max:30']]);

        try {
            $entry = $reclass->post((string) $request->input('amount'));
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return redirect()->route('finance.history')->with('success', "Posted {$entry->reference}: the Jan-Jun 2026 surplus moved from 3200 Opening Balance Equity to 3100 Accumulated Fund. No total changed.");
    }

    /** Posts the opposite entry; the original stays in the journal. */
    public function reclassReverse(Request $request, HistoryReclass $reclass)
    {
        $request->validate(['amount' => ['required', 'string', 'max:30']]);

        try {
            $entry = $reclass->reverse((string) $request->input('amount'));
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return redirect()->route('finance.history')->with('success', "Posted {$entry->reference}: the reclassification is reversed. Both entries stay in the journal.");
    }

    /** "Check" reads the file and shows what it adds up to; "Import" writes it, only when the typed totals match. */
    public function store(Request $request, FinanceHistoryImporter $importer)
    {
        $request->validate([
            'file'     => ['required', 'file', 'max:2048'],
            'label'    => ['required', 'string', 'max:200'],
            'income'   => ['nullable', 'string', 'max:30'],
            'expense'  => ['nullable', 'string', 'max:30'],
            'balance'  => ['nullable', 'string', 'max:30'],
            'confirm'  => ['nullable', 'string', 'max:20'],
        ]);

        $csv = file_get_contents($request->file('file')->getRealPath());
        $parsed = $importer->parse($csv);
        $expected = [];
        foreach (['income', 'expense', 'balance'] as $key) {
            $expected[$key] = $importer->pesewas((string) $request->input($key, ''));
        }

        if ($request->input('action') !== 'import') {
            return view('finance.history-import', ['imports' => FinanceHistoryImport::with('importer')->orderByDesc('id')->get(), 'reclass' => app(HistoryReclass::class)->preview(), 'check' => $parsed + ['expected' => $expected,
                'mismatch' => $parsed['errors'] ? [] : $importer->reconcile($parsed, $expected)]]);
        }

        $replace = $request->input('confirm') === 'REPLACE';

        try {
            $import = $importer->import($csv, $expected, $replace, $request->user(), $request->input('label'), $request->file('file')->getClientOriginalName());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput($request->except('file'));
        }

        return redirect()->route('finance.history')->with('success', "Imported {$import->row_count} figures for " . count($parsed['months']) . ' month(s). Nothing else in the books was touched.');
    }
}
