{{-- Tab bar of the Funeral page: $active is the key of the current tab. --}}
@php
    $tabs = [
        ['key' => 'linked',  'route' => 'funeral.index',   'label' => 'Linked members ('.$linkedCount.')',    'icon' => 'fa-link'],
        ['key' => 'holding', 'route' => 'funeral.holding', 'label' => 'Not yet linked ('.$holdingCount.')',   'icon' => 'fa-inbox'],
        ['key' => 'events',  'route' => 'funeral.events',  'label' => 'Funerals and levies',                  'icon' => 'fa-dove'],
        ['key' => 'arrears', 'route' => 'funeral.arrears', 'label' => 'Arrears',                              'icon' => 'fa-exclamation-circle'],
    ];
@endphp
<div style="display:flex; flex-wrap:wrap; gap:6px; margin-bottom:20px; border-bottom:1px solid #e2e8f0; padding-bottom:10px;">
    @foreach($tabs as $tab)
        <a href="{{ route($tab['route']) }}"
           style="padding:8px 14px; border-radius:8px; font-size:13px; font-weight:600; text-decoration:none; {{ $active === $tab['key'] ? 'background:#2563eb; color:#fff;' : 'background:#f1f5f9; color:#475569;' }}">
            <i class="fas {{ $tab['icon'] }}" style="margin-right:6px;"></i>{{ $tab['label'] }}
        </a>
    @endforeach
</div>
<div style="font-size:12px; color:#94a3b8; margin:-8px 0 16px;">Funeral board records as imported. They are kept apart from the church's accounts.</div>
