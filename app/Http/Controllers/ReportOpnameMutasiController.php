<?php

namespace App\Http\Controllers;

use App\Enums\LinenStatusEnum;
use App\Http\Controllers\Concerns\BuildsOpnameReports;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Report Opname Mutasi — ringkasan mutasi per hari selama periode opname
 * (opname_mulai .. opname_selesai, termasuk hari tanpa data).
 *
 * Definisi tiap kolom:
 * - REGISTER SAAT SO          : jumlah linen terdaftar di opname ini (kolom konstan,
 *                               sama untuk semua baris).
 * - TERBACA SAAT SO DI RS     : pivot opname_detail_waktu per hari — hanya yang
 *                               opname_detail_transaksi = BERSIH dan
 *                               opname_detail_ketemu = 1 pada hari itu.
 * - BELUM TERBACA DI LAUNDRY  : saldo berjalan = REGISTER - kumulatif TERBACA.
 *                               Setiap ada yang terbaca otomatis mengurangi kolom ini
 *                               (mis. 100 -> 80 -> ... -> 0). Status selain BERSIH
 *                               tetap tampil di sini sebagai yang belum di laundry.
 * - LINEN MASIH DALAM PROSES  : sudah ketemu tapi prosesnya belum selesai
 *                               (opname_detail_proses masih SCAN/QC/PACKING/PENDING).
 * - TOTAL OPNAME              : baris opname yang sudah terdaftar (transaksi tidak null)
 *                               pada hari itu — total kolomnya = REGISTER.
 * - LINEN BERCHIP TIDAK TERINDENTIFIKASI : RFID yang dibaca (transaksi) pada hari itu
 *                               tapi tidak punya detail linen terdaftar.
 */
class ReportOpnameMutasiController extends Controller
{
    use BuildsOpnameReports;

    /** Proses yang dianggap belum selesai di laundry. */
    private const PROSES_BERJALAN = ['SCAN', 'QC', 'PACKING', 'PENDING'];

    public function getTable(Request $request)
    {
        $share = $this->reportShare();

        if ($request->filled('opname_id')) {
            $share = $this->mutasiData($request);
        }

        return view('pages.report-opname-mutasi.table', $share);
    }

    public function getPrint(Request $request)
    {
        set_time_limit(0);

        return view('pages.report-opname-mutasi.print', $this->mutasiData($request));
    }

    public function getExportExcel(Request $request)
    {
        set_time_limit(0);
        $data = $this->mutasiData($request);

        return $this->reportExport('pages.report-opname-mutasi.print', $data, 'opname-mutasi-'.now()->format('Ymd-His').'.xls');
    }

    protected function mutasiData(Request $request): array
    {
        $opname = $this->reportOpname($request);
        $mulai = Carbon::parse($opname->opname_mulai)->startOfDay();
        $selesai = Carbon::parse($opname->opname_selesai)->startOfDay();

        // Agregasi per hari di DB (GROUP BY DATE(waktu)) — dulu semua
        // baris dimuat lalu dihitung di PHP. register per grup = total
        // per hari itu; grup waktu NULL ikut register tapi tak masuk
        // kolom hari mana pun (sama seperti perilaku lama).
        $perHari = DB::table('opname_detail')
            ->where('opname_detail_id_opname', $opname->opname_id)
            ->selectRaw(
                'DATE(opname_detail_waktu) as tgl,
                SUM(opname_detail_transaksi IS NOT NULL) as register,
                SUM(opname_detail_ketemu = 1 AND opname_detail_transaksi = ?) as scan,
                SUM(opname_detail_ketemu = 1 AND opname_detail_proses IN (?, ?, ?, ?)) as proses',
                [LinenStatusEnum::BERSIH, ...self::PROSES_BERJALAN]
            )
            ->groupByRaw('DATE(opname_detail_waktu)')
            ->get()
            ->keyBy(fn ($row) => $row->tgl ?? '');

        $register = (int) $perHari->sum('register');

        // Berchip: anti-join ke detail_linen (PK unik, tanpa fan-out),
        // dihitung per hari di DB — dulu semua timestamp dimuat ke PHP.
        $berchip = DB::table('transaksi')
            ->leftJoin('detail_linen', 'detail_linen.detail_rfid', '=', 'transaksi.transaksi_rfid')
            ->whereBetween('transaksi.transaksi_created_at', [$mulai, $selesai->copy()->endOfDay()])
            ->whereNotNull('transaksi.transaksi_rfid')
            ->whereNull('detail_linen.detail_rfid')
            ->selectRaw('DATE(transaksi.transaksi_created_at) as tgl, COUNT(*) as total')
            ->groupByRaw('DATE(transaksi.transaksi_created_at)')
            ->pluck('total', 'tgl');

        $rows = [];
        $no = 1;
        $saldo = null;

        for ($hari = $mulai->copy(); $hari->lte($selesai); $hari->addDay()) {
            $key = $hari->format('Y-m-d');
            $harian = $perHari->get($key);

            $scan = (int) ($harian->scan ?? 0);
            $proses = (int) ($harian->proses ?? 0);
            $total = (int) ($harian->register ?? 0);

            $saldo = $saldo === null ? $register - $scan : $saldo - $scan;

            $rows[] = [
                'no' => $no++,
                'tanggal' => $hari->format('d/m/Y'),
                'register' => $register,
                'scan' => $scan,
                'belum' => $saldo,
                'proses' => $proses,
                'total' => $total,
                'berchip' => (int) ($berchip[$key] ?? 0),
            ];
        }

        return $this->reportShare([
            'opname' => $opname,
            'rows' => $rows,
            'sum' => [
                'register' => $register,
                'scan' => array_sum(array_column($rows, 'scan')),
                'belum' => $saldo,
                'proses' => array_sum(array_column($rows, 'proses')),
                'total' => array_sum(array_column($rows, 'total')),
                'berchip' => array_sum(array_column($rows, 'berchip')),
            ],
        ]);
    }
}
