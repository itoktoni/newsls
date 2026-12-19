<?php

namespace App\Charts;

use App\Models\DetailLinen;
use App\Models\Outstanding;
use App\Models\Transaksi;
use App\Models\User;
use App\Models\Warehouse;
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
     * Donut Status Linen — tiap slice mengikuti angka KPI dashboard admin:
     * Register = stok detail REGISTER, Kotor = transaksi KOTOR hari ini,
     * Gudang = outstanding GUDANG gudang utama, Bersih = tabel bersih
     * hari ini. (Sebelumnya Bersih/Kotor diambil dari stok posisi
     * detail_linen sehingga hover Bersih menunjukkan ±89rb — tidak sama
     * dengan KPI Bersih hari ini di kartu atasnya.)
     */
    public function statusLinenDonut(): LarapexChart
    {
        $data = $this->statusLinenDonutData();

        return (new LarapexChart)->donutChart()
            ->setTitle('Status Linen')
            ->setSubtitle('Register / Kotor / Gudang / Bersih')
            ->addData($data)
            ->setLabels(['Register', 'Kotor', 'Gudang', 'Bersih'])
            ->setColors(['#3755c3', '#d97706', '#7c3aed', '#16a34a']);
    }

    /**
     * @return array{0: int, 1: int, 2: int, 3: int} [register, kotor, gudang, bersih]
     */
    public function statusLinenDonutData(): array
    {
        return DashboardCache::remember('global', 'chart:statusLinenDonut2', function () {
            return [
                DetailLinen::where('detail_status_linen', 'REGISTER')->count(),
                Transaksi::where('transaksi_status', 'KOTOR')->whereDate('transaksi_created_at', today())->count(),
                Outstanding::where('outstanding_status_proses', 'GUDANG')
                    ->where('outstanding_id_warehouse', Warehouse::utamaId())->count(),
                DB::table('bersih')->where('bersih_status', 'BERSIH')->whereDate('bersih_report', today())->count(),
            ];
        });
    }

    /**
     * Daftar slice di atas untuk satu RS terpilih (null = semua RS milik
     * user) — versi filter-RS dari statusLinenDonut() untuk dashboard admin.
     */
    public function statusLinenDonutRs(?int $rsId = null): LarapexChart
    {
        $data = $this->statusLinenDonutRsData($rsId);

        return (new LarapexChart)->donutChart()
            ->setTitle('Status Linen')
            ->setSubtitle('Register / Kotor / Gudang / Bersih')
            ->addData($data)
            ->setLabels(['Register', 'Kotor', 'Gudang', 'Bersih'])
            ->setColors(['#3755c3', '#d97706', '#7c3aed', '#16a34a']);
    }

    /**
     * @return array{0: int, 1: int, 2: int, 3: int} [register, kotor, gudang, bersih]
     */
    public function statusLinenDonutRsData(?int $rsId = null): array
    {
        $segment = 'chart:statusLinenDonutRs2:rs:'.($rsId ?? 'all');

        return DashboardCache::remember(DashboardCache::userScope(), $segment, function () use ($rsId) {
            $register = User::applyRsFilter(
                DetailLinen::query()->where('detail_status_linen', 'REGISTER'),
                'detail_linen.detail_id_rs',
                $rsId
            )->count();
            $kotor = User::applyRsFilter(
                Transaksi::query()->where('transaksi_status', 'KOTOR')->whereDate('transaksi_created_at', today()),
                ['transaksi.transaksi_rs_ori', 'transaksi.transaksi_rs_scan'],
                $rsId
            )->count();
            $gudang = User::applyRsFilter(
                Outstanding::query()
                    ->where('outstanding_status_proses', 'GUDANG')
                    ->where('outstanding_id_warehouse', Warehouse::utamaId()),
                'outstanding.outstanding_rs_scan',
                $rsId
            )->count();
            $bersih = User::applyRsFilter(
                DB::table('bersih')->where('bersih_status', 'BERSIH')->whereDate('bersih_report', today()),
                'bersih.bersih_id_rs',
                $rsId
            )->count();

            return [$register, $kotor, $gudang, $bersih];
        });
    }
}
