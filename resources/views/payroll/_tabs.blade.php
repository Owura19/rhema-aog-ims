{{-- The tab bar of the Payroll area: $active is the key of the current tab. Each tab shows only to someone who may open it. --}}
@php
    $tabs = [
        ['key' => 'runs',       'route' => 'payroll.runs.index',      'label' => 'Payroll runs',          'icon' => 'fa-money-check-dollar', 'can' => 'manage payroll'],
        ['key' => 'staff',      'route' => 'payroll.staff.index',     'label' => 'Staff list',            'icon' => 'fa-users',              'can' => 'manage payroll'],
        ['key' => 'settings',   'route' => 'payroll.settings',        'label' => 'Rates and bands',       'icon' => 'fa-sliders',            'can' => 'manage payroll'],
        ['key' => 'nonstaff',   'route' => 'non-staff.runs.index',    'label' => 'Non-staff emoluments',  'icon' => 'fa-hand-holding-dollar', 'can' => 'manage non-staff emoluments'],
        ['key' => 'recipients', 'route' => 'non-staff.recipients.index', 'label' => 'Non-staff recipients', 'icon' => 'fa-address-book',      'can' => 'manage non-staff emoluments'],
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
