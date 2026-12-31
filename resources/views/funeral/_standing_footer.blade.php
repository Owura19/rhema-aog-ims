{{-- Under the list. $standingMeta from FuneralStandingColumn::meta(). --}}
<div style="padding:12px 24px; border-top:1px solid #f1f5f9; font-size:13px; color:#64748b;">
    @if(! $standingMeta['has_records'])
        No funeral records have been imported yet, so no standing is shown.
    @else
        @if($standingMeta['stale'])
            <div style="padding:8px 12px; margin-bottom:8px; border-radius:6px; background:#fef3c7; color:#92400e;">These records stop on {{ \Carbon\Carbon::parse($standingMeta['records_to'])->format('j M Y') }}, which is more than a month ago. Payments made since then are not counted, so arrears may be overstated.</div>
        @endif
        Standing per records to {{ \Carbon\Carbon::parse($standingMeta['records_to'])->format('j M Y') }}. Later payments are not counted yet.
    @endif
</div>
