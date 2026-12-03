{{-- A checked entry's reference, linked to where it can be opened or fixed. --}}
@php $transferVoucher = ! empty($entry['transaction_id']) || ($entry['source_type'] ?? null) !== 'bank_transfer' ? null
    : \App\Models\PaymentVoucher::forEntry(\App\Models\JournalEntry::find($entry['journal_entry_id'])); @endphp
@if($entry['transaction_id'] ?? null)
    @can('view finance')
        <a href="{{ route('finance.show', $entry['transaction_id']) }}">{{ $entry['reference'] }}</a>
    @else
        {{ $entry['reference'] }}
    @endcan
@elseif($transferVoucher)
    @can('view finance')
        <a href="{{ route('vouchers.show', $transferVoucher) }}">{{ $entry['reference'] }}</a>
    @else
        {{ $entry['reference'] }}
    @endcan
@elseif(($entry['source_type'] ?? null) === 'bank_transfer' && auth()->user()->can('edit finance'))
    <a href="{{ route('bank.edit', $entry['journal_entry_id']) }}">{{ $entry['reference'] }}</a>
@elseif(auth()->user()->hasRole('Super Admin'))
    <a href="{{ route('finance.journals.show', $entry['journal_entry_id']) }}">{{ $entry['reference'] }}</a>
@else
    {{ $entry['reference'] }}
@endif
@if(! empty($entry['description']))
    <div style="color:#94a3b8; font-size:12px;">{{ $entry['description'] }}</div>
@endif
