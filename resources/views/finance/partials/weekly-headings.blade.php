{{-- The top of a report page: church headings, this page's heading, the title line. --}}
<div style="text-align:center; border-bottom:2px solid #1a3c5e; padding-bottom:12px; margin-bottom:12px; color:#1a3c5e;">
    @foreach(config('weekly_report.church_headings') as $heading)
        <div style="font-size:{{ $headingSize ?? '15px' }}; font-weight:bold;">{{ $heading }}</div>
    @endforeach
    <div style="font-size:{{ $headingSize ?? '15px' }}; font-weight:bold;">{{ config("weekly_report.page_headings.{$page}") }}</div>
    <div style="font-size:{{ $titleSize ?? '14px' }}; margin-top:4px;">{{ $title }}</div>
</div>
