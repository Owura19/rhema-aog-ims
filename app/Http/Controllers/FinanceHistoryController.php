<?php

namespace App\Http\Controllers;

use App\Models\FinanceHistoryImport;
use App\Services\Finance\FinanceHistoryImporter;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Finance › Financial Reports › History import: load the Jan to Jun 2026 workbook figures. Super Admin only. */
class FinanceHistoryController extends Controller
{
    public function index()
    {
        return view('finance.history-import', ['imports' => FinanceHistoryImport::with('importer')->orderByDesc('id')->get(), 'check' => null]);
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
            return view('finance.history-import', ['imports' => FinanceHistoryImport::with('importer')->orderByDesc('id')->get(), 'check' => $parsed + ['expected' => $expected,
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
