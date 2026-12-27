@props(['items', 'mobile' => false])

@php
    $menu = config('menu.sidebar');
    // Report-only (user) + RS: hanya report, kecuali invoice internal.
    // Normalisasi ke string lowercase agar kebal format nilai role di DB.
    $role = strtolower(trim((string) (auth()->user()?->role ?? '')));
    $reportOnly = in_array($role, ['user', 'rs'], true);
    // Role user: allowlist menu print. Role rs: sama minus retur/rewash
    // (detail, rekap, summary).
    $userPrintRoutes = [
        'report-data-linen.getTable',
        'report-detail-kotor.getTable',
        'report-detail-retur.getTable',
        'report-detail-rewash.getTable',
        'report-rekap-kotor.getTable',
        'report-rekap-bersih.getTable',
        'report-rekap-retur.getTable',
        'report-rekap-rewash.getTable',
        'report-detail-pengiriman-bersih.getTable',
        'report-detail-pengiriman-retur.getTable',
        'report-detail-pengiriman-rewash.getTable',
        'report-detail-pengiriman-linen-baru.getTable',
        'report-summary-pengiriman-bersih.getTable',
        'report-summary-pengiriman-retur.getTable',
        'report-summary-pengiriman-rewash.getTable',
        'report-summary-pengiriman-linen-baru.getTable',
        'report-rekap-opname.getTable',
        'report-opname-detail.getTable',
        // 'report-opname-summary.getTable',
        // 'report-opname-hilang.getTable',
        'report-summary-linen.getTable',
        'report-dropstock-bersih.getTable',
    ];
    $rsHiddenRoutes = [
        'report-detail-retur.getTable',
        'report-detail-rewash.getTable',
        'report-rekap-retur.getTable',
        'report-rekap-rewash.getTable',
        'report-detail-pengiriman-retur.getTable',
        'report-detail-pengiriman-rewash.getTable',
        'report-summary-pengiriman-retur.getTable',
        'report-summary-pengiriman-rewash.getTable',
    ];
    $rsPrintRoutes = array_values(array_diff($userPrintRoutes, $rsHiddenRoutes));
    // Admin: sembunyikan section CMS dan Settings.
    $adminHide = auth()->user()?->role === \App\Enums\RoleEnum::ADMIN;
@endphp

@foreach($menu as $section)
    @if($adminHide && in_array($section['label'], ['CMS', 'Settings'], true)) @continue @endif
    @php
        $sectionItems = $section['items'];
        if ($reportOnly) {
            // Dashboard (router sesuai role) tetap tampil; user = allowlist
            // print, rs = allowlist minus retur/rewash.
            $allowedRoutes = $role === 'rs' ? $rsPrintRoutes : $userPrintRoutes;
            $sectionItems = array_values(array_filter($sectionItems, function ($i) use ($allowedRoutes) {
                if ($i['route'] === 'dashboard') {
                    return true;
                }
                $key = $i['route'];
                // $item['route'] di menu.php tanpa suffix method; normalisasi ke .getTable.
                if (! str_contains($key, '.')) {
                    $key .= '.getTable';
                }

                return in_array($key, $allowedRoutes, true);
            }));
        }
    @endphp
    @if(count($sectionItems) === 0) @continue @endif
    @if($section['label'])
        <div class="px-4 pt-4 pb-1 font-label-caps text-label-caps text-on-surface-variant uppercase tracking-widest">{{ $section['label'] }}</div>
    @endif
    @foreach($sectionItems as $item)
        @php
            // Link Dashboard diarahkan langsung ke dashboard sesuai role
            // (dashboard.admin/rs/laundry), bukan ke route /dashboard yang
            // hanya me-redirect (302) sehingga klik wire:navigate terasa mati.
            $routeName = $item['route'] === 'dashboard' ? dashboardHomeRoute() : $item['route'];
            $url = route($routeName);
            $matchRoutes = $item['match'] ?? [];
            $isActive = request()->routeIs($routeName)
                || request()->routeIs($routeName . '.*')
                || collect($matchRoutes)->contains(fn ($m) => request()->routeIs($m));
        @endphp
        <a
            href="{{ $url }}"
            wire:navigate
            @if($mobile) @click="drawerOpen = false" @endif
            class="flex items-center gap-3 px-4 py-3 rounded-xl transition-all {{ $mobile ? '' : 'group' }} {{ $isActive ? 'bg-primary text-on-primary font-semibold' : 'bg-surface-container text-on-surface-variant hover:bg-surface-container-high hover:text-on-surface' }}"
        >
            <span class="material-symbols-outlined {{ $isActive ? 'text-on-primary' : 'text-on-surface-variant' . ($mobile ? '' : ' group-hover:text-on-surface') }}">{{ $item['icon'] }}</span>
            <span class="font-body-sm">{{ $item['label'] }}</span>
        </a>
    @endforeach
@endforeach
