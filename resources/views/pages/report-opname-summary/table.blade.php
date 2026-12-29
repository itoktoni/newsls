<x-layouts::app>
    <x-breadcrumb :items="[['url' => '/dashboard', 'label' => 'Home'], ['url' => '', 'label' => moduleLabel()]]" />
    <div class="content mt-4 lg:mt-0 space-y-4">
        @include('pages.report-rekap-opname._filter', [
            'title' => 'Report Opname Summary',
            'showJenis' => false,
        ])

        @isset($opname)

        <div>
            <h2 class="text-sm font-bold uppercase tracking-wide text-on-surface-variant mb-2">Total Ketemu per Jenis</h2>
            <x-table>
                <x-slot:head>
                    <th width="1">No.</th>
                    <th>Nama Linen</th>
                    <th>STOCK AWAL</th>
                    <th>TOTAL KETEMU</th>
                    <th>SELISIH</th>
                </x-slot:head>

                <x-slot:body>
                    @forelse($linens as $jenisId => $jenisNama)
                    @php($rowSa = $saParstock[$jenisId] ?? null)
                    @php($rowKetemu = $ketemu[$jenisId] ?? 0)
                    <tr>
                        <td>{{ $loop->iteration }}</td>
                        <td>{{ $jenisNama }}</td>
                        <td class="text-right">{{ $rowSa ?? '-' }}</td>
                        <td class="text-right font-semibold">{{ $rowKetemu }}</td>
                        <td class="text-right font-semibold">{{ $rowSa === null ? '-' : $rowKetemu - $rowSa }}</td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="5" class="text-center text-on-surface-variant">Tidak ada data.</td>
                    </tr>
                    @endforelse
                    <tr class="bg-surface-container font-bold">
                        <td colspan="2">Total Snapshot</td>
                        <td class="text-right">{{ $hasSa ? $totalSa : '-' }}</td>
                        <td class="text-right">{{ $totalKetemu }}</td>
                        <td class="text-right">{{ $totalSelisih ?? '-' }}</td>
                    </tr>
                </x-slot:body>

                <x-slot:mobile>
                    <div class="p-3 space-y-3">
                        @forelse($linens as $jenisId => $jenisNama)
                        @php($rowSa = $saParstock[$jenisId] ?? null)
                        @php($rowKetemu = $ketemu[$jenisId] ?? 0)
                        <div class="border border-outline-variant rounded-xl p-4 bg-surface-container-lowest shadow-sm">
                            <div class="flex items-center justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="text-[10px] text-on-surface-variant uppercase tracking-wide">{{ $loop->iteration }}. Stock Awal: {{ $rowSa ?? '-' }}</p>
                                    <p class="text-sm font-bold text-on-surface truncate">{{ $jenisNama }}</p>
                                </div>
                                <div class="text-right shrink-0">
                                    <p class="text-[10px] text-on-surface-variant uppercase tracking-wide">Ketemu</p>
                                    <p class="text-lg font-bold text-primary">{{ $rowKetemu }}</p>
                                    <p class="text-[10px] text-on-surface-variant uppercase tracking-wide">Selisih: <span class="font-bold text-on-surface">{{ $rowSa === null ? '-' : $rowKetemu - $rowSa }}</span></p>
                                </div>
                            </div>
                        </div>
                        @empty
                        <div class="border border-outline-variant rounded-xl p-4 text-sm text-on-surface-variant text-center">
                            Tidak ada data.
                        </div>
                        @endforelse
                        <div class="border border-outline-variant rounded-xl p-4 bg-surface-container shadow-sm">
                            <p class="text-xs font-bold uppercase tracking-wide text-on-surface mb-2">Total Snapshot</p>
                            <div class="flex items-center justify-between gap-3 text-sm">
                                <span class="text-on-surface-variant">Stock Awal: <strong class="text-on-surface">{{ $hasSa ? $totalSa : '-' }}</strong></span>
                                <span class="text-on-surface-variant">Ketemu: <strong class="text-on-surface">{{ $totalKetemu }}</strong></span>
                                <span class="text-on-surface-variant">Selisih: <strong class="text-on-surface">{{ $totalSelisih ?? '-' }}</strong></span>
                            </div>
                        </div>
                    </div>
                </x-slot:mobile>
            </x-table>
        </div>

        <div>
            <h2 class="text-sm font-bold uppercase tracking-wide text-on-surface-variant mb-2">Summary</h2>
            <x-table>
                <x-slot:head>
                    <th>Total Register</th>
                    <th>Total Scan Linen</th>
                    <th>Total belum terbaca di Rs</th>
                    <th>Total belum terbaca di Laundry</th>
                    <th>Total Summary</th>
                </x-slot:head>

                <x-slot:body>
                    <tr>
                        <td class="text-right font-semibold">{{ $register }}</td>
                        <td class="text-right font-semibold">{{ $subTembak }}</td>
                        <td class="text-right font-semibold">{{ $subHilangRs }}</td>
                        <td class="text-right font-semibold">{{ $subHilangWh }}</td>
                        <td class="text-right font-bold">{{ $grandTotal }}</td>
                    </tr>
                </x-slot:body>

                <x-slot:mobile>
                    <div class="p-3">
                        <div class="grid grid-cols-2 gap-3">
                            <div class="border border-outline-variant rounded-xl p-4 bg-surface-container-lowest shadow-sm">
                                <p class="text-[10px] text-on-surface-variant uppercase tracking-wide mb-0.5">Total Register</p>
                                <p class="text-lg font-bold text-on-surface">{{ $register }}</p>
                            </div>
                            <div class="border border-outline-variant rounded-xl p-4 bg-surface-container-lowest shadow-sm">
                                <p class="text-[10px] text-on-surface-variant uppercase tracking-wide mb-0.5">Total Scan Linen</p>
                                <p class="text-lg font-bold text-on-surface">{{ $subTembak }}</p>
                            </div>
                            <div class="border border-outline-variant rounded-xl p-4 bg-surface-container-lowest shadow-sm">
                                <p class="text-[10px] text-on-surface-variant uppercase tracking-wide mb-0.5">Belum terbaca di Rs</p>
                                <p class="text-lg font-bold text-on-surface">{{ $subHilangRs }}</p>
                            </div>
                            <div class="border border-outline-variant rounded-xl p-4 bg-surface-container-lowest shadow-sm">
                                <p class="text-[10px] text-on-surface-variant uppercase tracking-wide mb-0.5">Belum terbaca di Laundry</p>
                                <p class="text-lg font-bold text-on-surface">{{ $subHilangWh }}</p>
                            </div>
                        </div>
                        <div class="border border-outline-variant rounded-xl p-4 bg-surface-container mt-3 shadow-sm flex items-center justify-between gap-3">
                            <p class="text-xs font-bold uppercase tracking-wide text-on-surface">Total Summary</p>
                            <p class="text-xl font-bold text-primary">{{ $grandTotal }}</p>
                        </div>
                    </div>
                </x-slot:mobile>
            </x-table>
        </div>
        @endisset
    </div>
</x-layouts::app>
