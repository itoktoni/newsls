<?php

namespace App\Charts;

use App\Models\DetailLinen;
use App\Models\Transaksi;
use App\Models\User;
use App\Support\DashboardCache;
use ArielMejiaDev\LarapexCharts\LarapexChart;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class DashboardChart
{
    /**
     * Kotor Kemarin vs Bersih vs Kotor per hari (7 hari) untuk dashboard RS —
     * ikut filter RS terpilih (null = semua RS milik user).
     */
    public function kotorVsBersihRs(?int $rsId, int $days = 7): LarapexChart
    {
        $data = $this->kotorVsBersihRsData($rsId, $days);

        return (new LarapexChart)->barChart()
            ->setTitle('Kotor Kemarin vs Bersih vs Kotor ('.$days.' hari)')
            ->setSubtitle('Kotor H-1 vs bersih vs kotor harian')
            ->addData($data['kotor_kemarin'], 'Kotor Kemarin')
            ->addData($data['bersih'], 'Bersih')
            ->addData($data['kotor'], 'Kotor')
            ->setXAxis($data['labels'])
            ->setColors(['#d97706', '#16a34a', '#dc2626'])
            ->setGrid();
    }

    /**
     * @return array{labels: string[], kotor_kemarin: int[], kotor: int[], bersih: int[]}
     */
    public function kotorVsBersihRsData(?int $rsId, int $days = 7): array
    {
        $segment = "chart:kotorBersihRs3:{$days}:rs:".($rsId ?? 'all');

        return DashboardCache::remember(DashboardCache::userScope(), $segment, function () use ($rsId, $days) {
            $start = Carbon::today()->subDays($days - 1);
            // 2 query grup (bukan 3x7 query) — penting karena DB remote.
            $kotorByDate = User::applyRsFilter(
                Transaksi::where('transaksi_status', 'KOTOR')
                    ->whereDate('transaksi_created_at', '>=', $start->copy()->subDay()),
                ['transaksi.transaksi_rs_ori', 'transaksi.transaksi_rs_scan'],
                $rsId
            )->selectRaw('DATE(transaksi_created_at) as d, COUNT(*) as c')
                ->groupBy('d')->pluck('c', 'd');
            $bersihByDate = User::applyRsFilter(
                DB::table('bersih')->where('bersih_status', 'BERSIH')
                    ->whereDate('bersih_created_at', '>=', $start),
                'bersih.bersih_id_rs',
                $rsId
            )->selectRaw('DATE(bersih_created_at) as d, COUNT(*) as c')
                ->groupBy('d')->pluck('c', 'd');

            $labels = [];
            $kotorKemarin = [];
            $kotor = [];
            $bersih = [];

            for ($i = 0; $i < $days; $i++) {
                $d = Carbon::today()->subDays($days - 1 - $i);
                $key = $d->toDateString();
                $labels[] = $d->format('d M');
                $kotorKemarin[] = (int) ($kotorByDate[$d->copy()->subDay()->toDateString()] ?? 0);
                $kotor[] = (int) ($kotorByDate[$key] ?? 0);
                $bersih[] = (int) ($bersihByDate[$key] ?? 0);
            }

            return [
                'labels' => $labels,
                'kotor_kemarin' => $kotorKemarin,
                'kotor' => $kotor,
                'bersih' => $bersih,
            ];
        });
    }

    /**
     * Kotor Kemarin vs Bersih vs Kotor Hari Ini per hari — N hari terakhir.
     * 3 seri warna beda: kotor kemarin (kotor H-1 tiap titik), bersih, kotor.
     */
    public function kotorVsBersih(int $days = 7): LarapexChart
    {
        $data = $this->kotorVsBersihData($days);

        return (new LarapexChart)->barChart()
            ->setTitle('Kotor Kemarin vs Bersih vs Kotor ('.$days.' hari)')
            ->setSubtitle('Kotor H-1 vs bersih vs kotor harian')
            ->addData($data['kotor_kemarin'], 'Kotor Kemarin')
            ->addData($data['bersih'], 'Bersih')
            ->addData($data['kotor'], 'Kotor')
            ->setXAxis($data['labels'])
            ->setColors(['#d97706', '#16a34a', '#dc2626'])
            ->setGrid();
    }

    /**
     * Data mentah chart (di-cache sebagai array — bukan object Larapex).
     *
     * @return array{labels: string[], kotor_kemarin: int[], kotor: int[], bersih: int[]}
     */
    public function kotorVsBersihData(int $days = 7): array
    {
        return DashboardCache::remember('global', "chart:kotorBersih3:{$days}", function () use ($days) {
            $start = Carbon::today()->subDays($days - 1);
            // 2 query grup (bukan 3x7 query) — penting karena DB remote.
            $kotorByDate = Transaksi::where('transaksi_status', 'KOTOR')
                ->whereDate('transaksi_created_at', '>=', $start->copy()->subDay())
                ->selectRaw('DATE(transaksi_created_at) as d, COUNT(*) as c')
                ->groupBy('d')->pluck('c', 'd');
            $bersihByDate = DB::table('bersih')
                ->where('bersih_status', 'BERSIH')
                ->whereDate('bersih_created_at', '>=', $start)
                ->selectRaw('DATE(bersih_created_at) as d, COUNT(*) as c')
                ->groupBy('d')->pluck('c', 'd');

            $labels = [];
            $kotorKemarin = [];
            $kotor = [];
            $bersih = [];

            for ($i = 0; $i < $days; $i++) {
                $d = Carbon::today()->subDays($days - 1 - $i);
                $key = $d->toDateString();
                $labels[] = $d->format('d M');
                $kotorKemarin[] = (int) ($kotorByDate[$d->copy()->subDay()->toDateString()] ?? 0);
                $kotor[] = (int) ($kotorByDate[$key] ?? 0);
                $bersih[] = (int) ($bersihByDate[$key] ?? 0);
            }

            return [
                'labels' => $labels,
                'kotor_kemarin' => $kotorKemarin,
                'kotor' => $kotor,
                'bersih' => $bersih,
            ];
        });
    }

    /**
     * Distribusi status linen (Register / Kotor / Bersih) — donut global.
     */
    public function statusLinenDonut(): LarapexChart
    {
        $data = $this->statusLinenDonutData();

        return (new LarapexChart)->donutChart()
            ->setTitle('Status Linen')
            ->setSubtitle('Register / Kotor / Bersih')
            ->addData($data)
            ->setLabels(['Register', 'Kotor', 'Bersih'])
            ->setColors(['#3755c3', '#d97706', '#16a34a']);
    }

    /**
     * @return array{0: int, 1: int, 2: int} [register, kotor, bersih]
     */
    public function statusLinenDonutData(): array
    {
        return DashboardCache::remember('global', 'chart:statusLinenDonut', function () {
            return [
                DetailLinen::where('detail_status_linen', 'REGISTER')->count(),
                DetailLinen::whereIn('detail_status_linen', ['KOTOR', 'GUDANG'])->count(),
                DetailLinen::where('detail_status_linen', 'BERSIH')->count(),
            ];
        });
    }
}
