<?php
/** @var array $kpi */
/** @var int|null $selectedRs */
/** @var string|null $rsTitle */
/** @var array $rsOptions */
/** @var \Illuminate\Support\Collection $alert */
/** @var \ArielMejiaDev\LarapexCharts\LarapexChart $chart */
/** @var string $title */

use App\Enums\LinenStatusEnum;
?>

<x-layouts::app :title="$title">
    <div class="content mt-4 lg:mt-0 space-y-4">
        <div class="mb-2">
            <h2 class="text-2xl font-bold text-on-surface">{{ $title }}</h2>
        </div>

        <x-breadcrumb :items="[
            ['url' => route('dashboard.rs'), 'label' => ! empty($rsTitle) ? $rsTitle : 'Dashboard RS'],
        ]" />

        @if(empty($hideRsFilter))
        <form method="GET" action="{{ route('dashboard.rs') }}">
            <x-card label="Filter Rumah Sakit" icon="local_hospital">
                <x-select name="rs_id" label="Rumah Sakit" col="4" :options="$rsOptions" :default="$selectedRs" placeholder="-- Semua RS Saya --" />
            </x-card>
            <script>
                (function () {
                    var sel = document.querySelector('select[name="rs_id"]');
                    if (sel) sel.addEventListener('change', function () { this.form.submit(); });
                })();
            </script>
        </form>
        @endif

        <x-stat-widget :items="[
            [
                'value' => number_format($kpi['kotor_kemarin'] ?? 0),
                'label' => 'Kotor Kemarin',
                'icon_name' => 'history',
                'bg_color' => 'bg-warning/10',
                'icon_color' => 'text-warning',
                'badge' => formatQty($kpi['kotor_kemarin_kg'] ?? 0).' kg',
            ],
            [
                'value' => number_format($kpi['kotor'] ?? 0),
                'label' => 'Kotor Hari Ini',
                'icon_name' => 'local_laundry_service',
                'bg_color' => 'bg-warning/10',
                'icon_color' => 'text-warning',
                'badge' => formatQty($kpi['kotor_kg'] ?? 0).' kg',
            ],
            [
                'value' => number_format($kpi['bersih'] ?? 0),
                'label' => 'Bersih Hari Ini',
                'icon_name' => 'task_alt',
                'bg_color' => 'bg-success/10',
                'icon_color' => 'text-success',
                'badge' => formatQty($kpi['bersih_kg'] ?? 0).' kg',
            ],
            [
                'value' => number_format($kpi['available'] ?? 0),
                'label' => 'Available Linen',
                'icon_name' => 'inventory_2',
                'bg_color' => 'bg-success/10',
                'icon_color' => 'text-success',
            ],
        ]" />

        @if(empty($hideRsFilter))
        <x-card label="Detail Linen Rumah Sakit" icon="qr_code_2" :noGrid="true">
            <x-stat-widget :items="[
                [
                    'value' => number_format($kpi['available'] ?? 0),
                    'label' => 'Total Available Linen',
                    'icon_name' => 'inventory_2',
                    'bg_color' => 'bg-success/10',
                    'icon_color' => 'text-success',
                ],
                [
                    'value' => number_format($kpi['total_jenis'] ?? 0),
                    'label' => 'Jenis',
                    'icon_name' => 'laundry',
                    'bg_color' => 'bg-info/10',
                    'icon_color' => 'text-info',
                ],
                [
                    'value' => number_format($kpi['total_ruangan'] ?? 0),
                    'label' => 'Ruangan',
                    'icon_name' => 'meeting_room',
                    'bg_color' => 'bg-primary/10',
                    'icon_color' => 'text-primary',
                ],
            ]" />
        </x-card>
        @endif

        @if ($alert->isNotEmpty())
            <div class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800" role="alert">
                <p class="font-semibold mb-1">Ruangan kurang stok</p>
                <ul class="list-disc pl-5 space-y-0.5">
                    @foreach ($alert as $row)
                        <li>{{ $row['ruangan_nama'] }} — stok 0</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <x-chart-widget title="Kotor Kemarin vs Bersih vs Kotor 7 Hari" :chart="$chart" />
    </div>
</x-layouts::app>
