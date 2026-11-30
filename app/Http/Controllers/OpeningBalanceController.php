<?php

namespace App\Http\Controllers;

use App\Services\OpeningBalances;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Finance → Opening Balances (Super Admin only). */
class OpeningBalanceController extends Controller
{
    public function edit(OpeningBalances $balances)
    {
        $current = $balances->current();

        return view('finance.opening-balances', [
            'accounts' => $balances->accounts(),
            'current'  => $current,
            // The latest date saved: normally they all share one.
            'asAt'     => collect($current)->max('date'),
        ]);
    }

    public function update(Request $request, OpeningBalances $balances)
    {
        $accounts = $balances->accounts()->keyBy('id');

        $data = $request->validate(
            [
                'as_at'     => ['required', 'date_format:Y-m-d'],
                'amounts'   => ['required', 'array'],
                'amounts.*' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            ],
            [],
            ['as_at' => 'As at date'] + $accounts->mapWithKeys(fn ($a) => ["amounts.{$a->id}" => "amount for {$a->code} {$a->name}"])->all(),
        );

        if (array_diff(array_keys($data['amounts']), $accounts->keys()->all())) {
            throw ValidationException::withMessages(['amounts' => 'Only cash and bank accounts can have an opening balance.']);
        }

        // Blank counts as zero: no opening balance.
        $result = $balances->save(
            array_map(fn ($amount) => (int) round((float) $amount * 100), $data['amounts']),
            $data['as_at'],
        );

        return redirect()->route('finance.opening-balances')->with(
            'success',
            "Opening balances saved: {$result['added']} added, {$result['changed']} changed, {$result['removed']} removed.",
        );
    }
}
