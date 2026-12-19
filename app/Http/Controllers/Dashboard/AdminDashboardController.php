<?php

namespace App\Http\Controllers\Dashboard;

use App\Charts\DashboardChart;
use App\Concerns\ResolvesDashboardRole;
use App\Enums\LinenStatusEnum;
use App\Enums\TransactionType;
use App\Http\Controllers\Controller;
use App\Models\DetailLinen;
use App\Models\JenisLinen;
use App\Models\Opname;
use App\Models\Outstanding;
use App\Models\Rs;
use App\Models\Ruangan;
use App\Models\Transaksi;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\DashboardCache;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AdminDashboardController extends Controller
{
    use ResolvesDashboardRole;

    public function __invoke(Request $request, DashboardChart $chart): RedirectResponse|View
    {
        if (static::defaultDashboardRoute($request->user()?->role) !== 'dashboard.admin') {
            flash()->info('Halaman dashboard tidak sesuai peran Anda — dialihkan ke dashboard default.');

            return redirect()->route('dashboard');
        }

        $scope = DashboardCache::userScope();
        $rsId = $request->integer('rs_id') ?: null;
        $rsOptions = Rs::orderBy('rs_nama')->pluck('rs_nama', 'rs_id')->all();

        $payload = DashboardCache::remember($scope, 'admin:stats:v7:rs-'.($rsId ?? 'all'), function () use ($rsId) {
            $gudangId = Warehouse::utamaId();

            // Kotor = baris transaksi KOTOR hari ini (sama dengan sumber
            // report kotor). Bersih = baris tabel bersih hari ini.
            // Register = posisi detail REGISTER. Filter rs_id ditaati bila ada.
            $kotorBase = Transaksi::query()
                ->where('transaksi.transaksi_status', TransactionType::KOTOR)
                ->whereDate('transaksi.transaksi_created_at', today());
            $bersihBase = DB::table('bersih')
                ->where('bersih.bersih_status', 'BERSIH')
                ->whereDate('bersih.bersih_report', today());
            $registerBase = DetailLinen::query()->where('detail_status_linen', LinenStatusEnum::REGISTER);
            $outstandingBase = Outstanding::query();
            $totalRegisterBase = $rsId
                ? \App\Models\ConfigLinen::where('rs_id', $rsId)
                : DetailLinen::query();

            if ($rsId) {
                $kotorBase->where(function ($q) use ($rsId) {
                    $q->where('transaksi.transaksi_rs_ori', $rsId)
                        ->orWhere('transaksi.transaksi_rs_scan', $rsId);
                });
                $bersihBase->where('bersih.bersih_id_rs', $rsId);
                $registerBase->where('detail_linen.detail_id_rs', $rsId);
                $outstandingBase->where('outstanding.outstanding_rs_scan', $rsId);
            }

            $kpi = [
                'register' => (clone $registerBase)->count(),
                'kotor' => (clone $kotorBase)->count(),
                'total_register' => $rsId
                    ? (clone $totalRegisterBase)->count()
                    : DetailLinen::count(),
                'bersih' => (clone $bersihBase)->count(),
                'outstanding' => (clone $outstandingBase)->count(),
                'warehouse' => (clone $outstandingBase)
                    ->where('outstanding_status_proses', 'GUDANG')
                    ->where('outstanding_id_warehouse', $gudangId)
                    ->count(),
                'kotor_kg' => DashboardCache::sumBeratTransaksi($kotorBase),
                'bersih_kg' => DashboardCache::sumBeratBersih($bersihBase),
            ];

            // Sebaran = breakdown KPI Bersih hari ini per jenis (sumber sama
            // dengan $bersihBase), terbesar dulu — total semua baris sama
            // dengan KPI Bersih. RFID tanpa detail/jenis tetap terhitung
            // sebagai "Tanpa Jenis" (pola sama Dashboard Laundry).
            $sebaran = (clone $bersihBase)
                ->leftJoin('detail_linen', 'detail_linen.detail_rfid', '=', 'bersih.bersih_rfid')
                ->leftJoin('jenis_linen', 'jenis_linen.jenis_id', '=', 'detail_linen.detail_id_jenis')
                ->selectRaw('detail_linen.detail_id_jenis as jenis_id, COALESCE(jenis_linen.jenis_nama, ?) as jenis_nama, COUNT(*) as stok', ['Tanpa Jenis'])
                ->groupBy('detail_linen.detail_id_jenis', 'jenis_linen.jenis_nama')
                ->orderByDesc('stok')
                ->orderBy('jenis_nama')
                ->limit((int) config('dashboard.top_ruangan', 12))
                ->get()
                ->map(fn ($row) => [
                    'jenis_id' => $row->jenis_id,
                    'jenis_nama' => $row->jenis_nama,
                    'stok' => (int) $row->stok,
                    'par' => null,
                    'level' => (int) $row->stok === 0 ? 'danger' : ((int) $row->stok < 5 ? 'warn' : 'ok'),
                ])
                ->all();

            // Kartu Detail Linen ikut filter RS: tanpa filter = hitung master,
            // terfilter = 1 RS terpilih + jenis/ruangan distinct yang benar-benar
            // dipakai linen RS itu (sama dengan Dashboard RS) — bukan pivot
            // rs_dan_jenis/rs_dan_ruangan yang terisi semua jenis untuk tiap RS.
            $health = $rsId ? [
                'rs' => Rs::where('rs_id', $rsId)->count(),
                'jenis_linen' => DetailLinen::query()->where('detail_linen.detail_id_rs', $rsId)->distinct()->count('detail_linen.detail_id_jenis'),
                'ruangan' => DetailLinen::query()->where('detail_linen.detail_id_rs', $rsId)->distinct()->count('detail_linen.detail_id_ruangan'),
            ] : [
                'rs' => Rs::count(),
                'jenis_linen' => JenisLinen::count(),
                'ruangan' => Ruangan::count(),
            ];

            $opnameBase = Opname::query()
                ->when($rsId, fn ($q) => $q->where('opname.opname_id_rs', $rsId));

            $opname = [
                'total' => (clone $opnameBase)->count(),
                'selesai' => (clone $opnameBase)->whereNotNull('opname_capture')->count(),
                'proses' => (clone $opnameBase)->whereNull('opname_capture')->count(),
                'hilang_warehouse' => (clone $opnameBase)
                    ->whereHas('hasDetail', fn ($q) => $q->where('opname_detail_ketemu', 0))
                    ->count(),
            ];

            // Dashboard overview.
            $recentUsers = [];

            return compact('kpi', 'sebaran', 'health', 'opname', 'recentUsers');
        });

        return view('dashboard.admin', [
            'title' => 'Dashboard Admin',
            'kpi' => $payload['kpi'],
            'rsId' => $rsId,
            'rsOptions' => $rsOptions,
            'sebaran' => collect($payload['sebaran']),
            'health' => $payload['health'],
            'opname' => $payload['opname'],
            'recentUsers' => collect($payload['recentUsers']),
            'userChart' => $chart->kotorVsBersihRs($rsId, (int) config('dashboard.chart_days', 7)),
            'notifChart' => $chart->statusLinenDonutRs($rsId),
        ]);
    }
}
