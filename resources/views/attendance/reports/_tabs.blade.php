{{-- The tab bar of "Att. Reports": $active is the key of the current tab. --}}
@php
    $tabs = [
        ['key' => 'services', 'route' => 'attendance.report',           'label' => 'Last 12 services', 'icon' => 'fa-church',     'can' => 'view attendance'],
        ['key' => 'weekly',   'route' => 'attendance.reports.weekly',   'label' => 'Weekly summary',   'icon' => 'fa-calendar-week', 'can' => 'view attendance'],
        ['key' => 'trend',    'route' => 'attendance.reports.trend',    'label' => 'Trend',            'icon' => 'fa-chart-line', 'can' => 'view attendance'],
        ['key' => 'absentees','route' => 'attendance.reports.absentees','label' => 'Absentee follow-up','icon' => 'fa-phone',      'can' => 'view attendance follow-up'],
        ['key' => 'members',  'route' => 'attendance.reports.members',  'label' => 'Member record',    'icon' => 'fa-user-check', 'can' => 'view attendance'],
    ];
@endphp
<div style="display:flex; flex-wrap:wrap; gap:6px; margin-bottom:20px; border-bottom:1px solid #e2e8f0; padding-bottom:10px;">
    @foreach($tabs as $tab)
        @continue(! \Illuminate\Support\Facades\Route::has($tab['route']))
        @can($tab['can'])
            <a href="{{ route($tab['route']) }}"
               style="padding:8px 14px; border-radius:8px; font-size:13px; font-weight:600; text-decoration:none; {{ $active === $tab['key'] ? 'background:#2563eb; color:#fff;' : 'background:#f1f5f9; color:#475569;' }}">
                <i class="fas {{ $tab['icon'] }}" style="margin-right:6px;"></i>{{ $tab['label'] }}
            </a>
        @endcan
    @endforeach
</div>
