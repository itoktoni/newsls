<x-layouts::app>
    <x-breadcrumb :items="[['url' => '/dashboard', 'label' => 'Home'], ['url' => '', 'label' => moduleLabel()]]" />
    <div class="content mt-4 lg:mt-0 space-y-4">

        {{-- Form filter saja. Tampilkan -> buka halaman print + Export Excel. --}}
        <form method="GET" action="{{ moduleRoute('getPrint') }}" target="_blank">
            <x-card :label="'Filter Detail Workshop LP'" :icon="'filter_alt'">
                <x-select name="rs_id" label="Rumah Sakit (Scan)" col="12" :options="$rsOptions" :default="request('rs_id')" placeholder="-- Semua RS --" />
                <div class="col-span-12 md:col-span-6">
                    <label class="font-body-sm text-body-sm font-bold text-on-surface-variant block mb-1">Tanggal Awal (Update)</label>
                    <input type="date" name="start_date" value="{{ request('start_date') }}"
                        class="w-full h-12 px-4 bg-white border border-outline-variant rounded-lg font-body-sm focus:border-primary-container focus:ring-1 focus:ring-primary-container outline-none transition-all" />
                </div>
                <div class="col-span-12 md:col-span-6">
                    <label class="font-body-sm text-body-sm font-bold text-on-surface-variant block mb-1">Tanggal Akhir (Update)</label>
                    <input type="date" name="end_date" value="{{ request('end_date') }}"
                        class="w-full h-12 px-4 bg-white border border-outline-variant rounded-lg font-body-sm focus:border-primary-container focus:ring-1 focus:ring-primary-container outline-none transition-all" />
                </div>
                {{-- REMARK SEMENTARA (2026-12-08): filter status nonaktif, hanya GUDANG.
                <x-select name="status_transaksi" label="Status Transaksi" col="4" :options="$statusOptions" :default="request('status_transaksi')" placeholder="-- Semua Status --" />
                <x-select name="status_proses" label="Status Proses" col="4" :options="$prosesOptions" :default="request('status_proses')" placeholder="-- Semua Proses --" />
                --}}
                <p class="text-sm text-gray-500 col-span-12">Data outstanding dengan status proses GUDANG. Kosongkan RS dan tanggal untuk semua data.</p>
            </x-card>
            <p class="text-xs text-gray-500 mt-2">Detail per RFID di outstanding (Workshop LP). RS diambil dari rs_scan, tanggal dari outstanding_updated_at.</p>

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
</x-layouts::app>
