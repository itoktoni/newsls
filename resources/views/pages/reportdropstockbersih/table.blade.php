<x-layouts::app>
    <x-breadcrumb :items="[['url' => '/dashboard', 'label' => 'Home'], ['url' => '', 'label' => moduleLabel()]]" />
    <div class="content mt-4 lg:mt-0 space-y-4">

        {{-- Form filter saja. Tampilkan -> buka halaman print + Export Excel.
             Stock bersih dihitung dari tabel bersih (bersih_report) pada
             periode terpilih; isi tgl awal = akhir untuk satu hari. --}}
        <form method="GET" action="{{ moduleRoute('getPrint') }}" target="_blank" id="filter-dropstock-bersih">
            <x-card :label="'Filter Dropstock Bersih'" :icon="'filter_alt'">
                @if(empty($hideRsFilter))
                    <x-select name="rs_id" label="Rumah Sakit" col="3" :options="$rsOptions" :default="request('rs_id')" placeholder="-- Pilih RS --" />
                @else
                    <input type="hidden" name="rs_id" value="{{ $lockedRsId }}">
                @endif
                <x-select name="jenis_id" label="Jenis Linen" col="3" :options="$jenisOptions" :default="request('jenis_id')" placeholder="-- Semua Jenis --" />
                <div class="col-span-12 md:col-span-3">
                    <label class="font-body-sm text-body-sm font-bold text-on-surface-variant block mb-1">Tanggal Awal Bersih</label>
                    <input type="date" name="start_rekap" value="{{ request('start_rekap') }}"
                        class="w-full h-12 px-4 bg-white border border-outline-variant rounded-lg font-body-sm focus:border-primary-container focus:ring-1 focus:ring-primary-container outline-none transition-all" />
                </div>
                <div class="col-span-12 md:col-span-3">
                    <label class="font-body-sm text-body-sm font-bold text-on-surface-variant block mb-1">Tanggal Akhir Bersih</label>
                    <input type="date" name="end_rekap" value="{{ request('end_rekap') }}"
                        class="w-full h-12 px-4 bg-white border border-outline-variant rounded-lg font-body-sm focus:border-primary-container focus:ring-1 focus:ring-primary-container outline-none transition-all" />
                </div>
            </x-card>
            <p class="text-xs text-gray-500 mt-2">Stock awal (parstock) vs stock bersih pada periode terpilih per jenis linen.</p>

            {{-- Action bar standar bottom-fixed, hilang saat print --}}
            <div class="no-print print:hidden">
                <x-action :model="null" :action="['print']" :cancel="moduleRoute('getTable')">
                    <x-slot:right>
                        <button type="submit"
                            class="inline-flex items-center justify-center gap-1 h-8 md:h-10 px-2.5 md:px-4 text-xs md:text-sm font-semibold rounded-lg bg-primary text-on-primary hover:bg-primary/90 shadow-sm transition-all active:scale-95 shrink-0">
                            <span class="material-symbols-outlined text-base md:text-xl">print</span>
                            <span class="hidden sm:inline">Tampilkan</span>
                        </button>
                        <button type="submit" formaction="{{ moduleRoute('getExportExcel') }}" formtarget="_self"
                            class="inline-flex items-center justify-center gap-1 h-8 md:h-10 px-2.5 md:px-4 text-xs md:text-sm font-semibold rounded-lg bg-green-600 text-white hover:opacity-90 shadow-sm transition-all active:scale-95 shrink-0">
                            <span class="material-symbols-outlined text-base md:text-xl">download</span>
                            <span class="hidden sm:inline">Export Excel</span>
                        </button>
                    </x-slot:right>
                </x-action>
            </div>
            <style>
                @media print {
                    .no-print { display: none !important; }
                }
            </style>
        </form>

    </div>

    @if(!empty($hideRsFilter))
    @else
    @push('scripts')
    <script>
        // Dropdown dependen: jenis difilter mengikuti RS (pivot rs_dan_jenis).
        (function () {
            var jenisByRs = @json($jenisByRs ?? []);
            var rsSel = document.querySelector('#filter-dropstock-bersih select[name="rs_id"]');
            var jenisSel = document.querySelector('#filter-dropstock-bersih select[name="jenis_id"]');
            if (!rsSel || !jenisSel) return;
            var allJenis = Array.from(jenisSel.options).map(function (o) { return { v: o.value, t: o.text }; });
            function apply() {
                var ids = jenisByRs[String(rsSel.value)] || null;
                var cur = jenisSel.value;
                jenisSel.innerHTML = '';
                allJenis.forEach(function (o) {
                    if (!o.v || ids === null || ids.map(String).includes(String(o.v))) {
                        var opt = document.createElement('option');
                        opt.value = o.v; opt.textContent = o.t;
                        jenisSel.appendChild(opt);
                    }
                });
                jenisSel.value = cur;
            }
            rsSel.addEventListener('change', apply);
            apply();
        })();
    </script>
    @endpush
    @endif
</x-layouts::app>
