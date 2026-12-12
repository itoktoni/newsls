<?php

namespace App\Http\Controllers\Dashboard;

use App\Charts\DashboardChart;
use App\Concerns\ResolvesDashboardRole;
use App\Enums\LinenStatusEnum;
use App\Enums\TransactionType;
use App\Http\Controllers\Controller;
use App\Models\DetailLinen;
use App\Models\Outstanding;
use App\Models\Rs;
use App\Models\Transaksi;
use App\Models\User;
use App\Support\DashboardCache;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class RsDashboardController extends Controller
{
    use ResolvesDashboardRole;

    public function __invoke(Request $request, DashboardChart $chart): RedirectResponse|View
    {
        if (! in_array(static::defaultDashboardRoute($request->user()?->role), ['dashboard.rs'], true)) {
            flash()->info('Halaman dashboard tidak sesuai peran Anda — dialihkan ke dashboard default.');

            return redirect()->route('dashboard');
        }

        // Role rs = 1 RS saja: kunci ke RS mapping pertama, tanpa dropdown.
        // Role user (management) = boleh pilih dari dropdown ?rs_id=.
        // Guard: RS di luar daftar milik user → 403 via ensureRsAccess.
        $isRsRole = strtolower(trim((string) ($request->user()?->role ?? ''))) === 'rs';
        if ($isRsRole) {
            $rsId = User::allowedRsIds();
            $rsId = $rsId === null ? null : ($rsId[0] ?? null);
        } else {
            $rsId = $request->filled('rs_id') ? (int) $request->input('rs_id') : null;
            if ($rsId !== null) {
                User::ensureRsAccess($rsId);
            }
        }

        return view('dashboard.rs', [
            'title' => 'Dashboard Rumah Sakit',
            'rsTitle' => $rsId ? Rs::where('rs_id', $rsId)->value('rs_nama') : null,
            'rsOptions' => User::rsOptions(),
            'selectedRs' => $rsId,
            'hideRsFilter' => $isRsRole,
            'chart' => $chart->kotorVsBersihRs($rsId, (int) config('dashboard.chart_days', 7)),
            ...$this->stats($rsId),
        ]);
    }

    /**
     * @return array{kpi: array, sebaran: Collection, alert: Collection}
     */
    private function stats(?int $rsId): array
    {
        $scope = DashboardCache::userScope();

        // Filter RS terpilih (null = semua RS milik user). Arrow fn
        // auto-capture $rsId; applyRsFilter sekaligus guard akses.
        $filter = fn ($query, string|array $columns) => User::applyRsFilter($query, $columns, $rsId);

        $payload = DashboardCache::remember($scope, 'rs:stats:v4:rs:'.($rsId ?? 'all'), function () use ($filter, $rsId) {
            // Kotor kemarin / hari ini = baris transaksi KOTOR pada tanggal
            // tersebut (sama dengan sumber report kotor) — bukan status detail_linen.
            $kemarin = today()->subDay()->toDateString();
            $hariIni = today()->toDateString();
            // 1 query grup untuk 2 hari (bukan 2x count + 2x sum) — DB remote.
            $kotor2Hari = $filter(
                Transaksi::query()
                    ->where('transaksi.transaksi_status', TransactionType::KOTOR)
                    ->whereDate('transaksi.transaksi_created_at', '>=', $kemarin),
                ['transaksi.transaksi_rs_ori', 'transaksi.transaksi_rs_scan']
            )->selectRaw('DATE(transaksi_created_at) as d, COUNT(*) as c')
                ->groupBy('d')->pluck('c', 'd');
            $timbang2Hari = DashboardCache::sumKotorTimbanganRange($rsId, $kemarin, $hariIni);
            // Bersih hari ini = baris tabel bersih hari ini (hasil delivery).
            $bersihQuery = fn () => $filter(
                DB::table('bersih')
                    ->where('bersih.bersih_status', 'BERSIH')
                    ->whereDate('bersih.bersih_created_at', today()),
                'bersih.bersih_id_rs'
            );
            $detailBase = $filter(
                DetailLinen::query(),
                'detail_linen.detail_id_rs'
            );

            $kpi = [
                'register' => (clone $detailBase)->where('detail_status_linen', LinenStatusEnum::REGISTER)->count(),
                'kotor_kemarin' => (int) ($kotor2Hari[$kemarin] ?? 0),
                'kotor' => (int) ($kotor2Hari[$hariIni] ?? 0),
                'pending' => $filter(
                    Outstanding::query()->whereNotNull('outstanding_pending_created_at'),
                    'outstanding.outstanding_rs_scan'
                )->count(),
                'bersih' => $bersihQuery()->count(),
                // Kg kotor dari timbangan transaksi_master (jenis_berat kosong).
                'kotor_kemarin_kg' => (float) ($timbang2Hari[$kemarin] ?? 0),
                'kotor_kg' => (float) ($timbang2Hari[$hariIni] ?? 0),
                'bersih_kg' => DashboardCache::sumBeratBersih($bersihQuery()),
                // Detail linen RS: available = stok BERSIH saat ini.
                'available' => (clone $detailBase)->where('detail_status_linen', LinenStatusEnum::BERSIH)->count(),
                'total_jenis' => (clone $detailBase)->distinct()->count('detail_linen.detail_id_jenis'),
                'total_ruangan' => (clone $detailBase)->distinct()->count('detail_linen.detail_id_ruangan'),
            ];

            // Sebaran = stok bersih per ruangan (posisi linen saat ini,
            // tetap dari detail_linen) — bukan arus delivery harian.
            $sebaran = $filter(
                DetailLinen::query()->where('detail_status_linen', LinenStatusEnum::BERSIH),
                'detail_linen.detail_id_rs'
            )
                ->join('ruangan', 'ruangan.ruangan_id', '=', 'detail_linen.detail_id_ruangan')
                ->leftJoin('jenis_linen', 'jenis_linen.jenis_id', '=', 'detail_linen.detail_id_jenis')
                ->selectRaw('detail_linen.detail_id_ruangan as ruangan_id, ruangan.ruangan_nama, COUNT(*) as stok, SUM(jenis_linen.jenis_berat) as kg')
                ->groupBy('detail_linen.detail_id_ruangan', 'ruangan.ruangan_nama')
                ->orderBy('stok')
                ->limit((int) config('dashboard.top_ruangan', 12))
                ->get()
                ->map(function ($row) {
                    $stok = (int) $row->stok;

                    return [
                        'ruangan_id' => $row->ruangan_id,
                        'ruangan_nama' => $row->ruangan_nama,
                        'stok' => $stok,
                        'kg' => (float) ($row->kg ?? 0),
                        'par' => null,
                        'fill' => null,
                        'level' => $stok === 0 ? 'danger' : ($stok < 5 ? 'warn' : 'ok'),
                    ];
                })
                ->values();

            $alert = $sebaran->filter(fn ($row) => $row['stok'] === 0)->values();

            return [
                'kpi' => $kpi,
                'sebaran' => $sebaran->all(),
                'alert' => $alert->all(),
            ];
        });

        return [
            'kpi' => $payload['kpi'],
            'sebaran' => collect($payload['sebaran']),
            'alert' => collect($payload['alert']),
        ];
    }
}
