<?php

namespace App\Http\Controllers\Api;

use App\Enums\LogType;
use App\Enums\TransactionType;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Plugins\Notes;

/**
 * BARU — endpoint untuk tab Hapus Packing desktop.
 * Tidak mengubah controller yang sudah ada.
 */
class HapusPackingController extends Controller
{
    /**
     * POST /api/detail/packing-check — status packing per RFID dari tabel
     * bersih + outstanding.
     *
     * Response per RFID: rfid, jenis_nama, rs_nama, ruangan_nama,
     * status_transaksi, status_proses (dari outstanding, fallback BERSIH),
     * bersih_barcode + bersih_delivery (null = belum delivery = layak hapus).
     * RFID tak dikenal tetap dikembalikan dengan nilai null.
     */
    public function packingCheck(Request $request)
    {
        $request->validate([
            'rfid' => 'required|array|min:1',
            'rfid.*' => 'required|string',
        ]);

        $rfids = array_values(array_unique($request->input('rfid')));

        $details = DB::table('detail_linen')
            ->leftJoin('outstanding', 'detail_linen.detail_rfid', '=', 'outstanding.outstanding_rfid')
            ->leftJoin('jenis_linen', 'jenis_linen.jenis_id', '=', 'detail_linen.detail_id_jenis')
            ->leftJoin('ruangan', 'ruangan.ruangan_id', '=', 'detail_linen.detail_id_ruangan')
            ->leftJoin('rs', 'rs.rs_id', '=', 'detail_linen.detail_id_rs')
            ->whereIn('detail_linen.detail_rfid', $rfids)
            ->select([
                'detail_linen.detail_rfid',
                'jenis_linen.jenis_nama',
                'rs.rs_nama',
                'ruangan.ruangan_nama',
                'outstanding.outstanding_status_transaksi',
                'outstanding.outstanding_status_proses',
            ])
            ->get()
            ->keyBy('detail_rfid');

        // Baris bersih TERBUKA (belum delivery) + TERAKHIR (untuk info),
        // satu query untuk semua RFID.
        $bersih = DB::table('bersih')
            ->whereIn('bersih_rfid', $rfids)
            ->orderByDesc('bersih_id')
            ->get()
            ->groupBy('bersih_rfid');

        $data = [];
        foreach ($rfids as $rfid) {
            $row = $details->get($rfid);
            $rows = $bersih->get($rfid, collect());
            $open = $rows->first(fn ($r) => $r->bersih_delivery === null || $r->bersih_delivery === '');
            $last = $rows->first();
            $data[] = [
                'rfid' => $rfid,
                'jenis_nama' => $row->jenis_nama ?? null,
                'rs_nama' => $row->rs_nama ?? null,
                'ruangan_nama' => $row->ruangan_nama ?? null,
                'status_transaksi' => $row->outstanding_status_transaksi ?? ($row ? TransactionType::BERSIH : null),
                'status_proses' => $row->outstanding_status_proses ?? ($row ? TransactionType::BERSIH : null),
                'bersih_barcode' => $open?->bersih_barcode ?? $last?->bersih_barcode,
                'bersih_delivery' => $open?->bersih_delivery ?? $last?->bersih_delivery,
            ];
        }

        return Notes::data($data);
    }

    /**
     * DELETE /api/packing/{rfid} — hapus satu packing: baris bersih TERBUKA
     * (bersih_delivery null) dihapus, outstanding kembali ke GUDANG.
     * Tanpa baris terbuka = 422 (sudah delivery / belum pernah packing).
     */
    public function deletePacking($rfid)
    {
        $res = $this->removePackingRow(trim((string) $rfid));
        if (! $res['ok']) {
            return Notes::validation($res['message'], ['rfid' => [$res['message']]]);
        }

        return Notes::data(['rfid' => $res['rfid']]);
    }

    /**
     * POST /api/packing/delete — hapus packing batch {rfid[]}.
     * Berhasil sebagian tetap 200 + daftar gagal; semua gagal = 422.
     */
    public function deletePackingBatch(Request $request)
    {
        $request->validate([
            'rfid' => 'required|array|min:1',
            'rfid.*' => 'required|string',
        ]);

        $deleted = [];
        $failed = [];
        foreach (array_values(array_unique($request->input('rfid'))) as $rfid) {
            $res = $this->removePackingRow(trim((string) $rfid));
            if ($res['ok']) {
                $deleted[] = $res['rfid'];
            } else {
                $failed[] = $res['message'];
            }
        }

        if ($deleted === []) {
            return Notes::validation('Tidak ada RFID yang bisa dihapus: '.implode('; ', $failed), ['rfid' => $failed]);
        }
        $msg = 'Berhasil hapus packing '.count($deleted).' RFID.';
        if ($failed !== []) {
            $msg .= ' Gagal: '.implode('; ', $failed);
        }

        return Notes::data(['deleted' => $deleted, 'failed' => $failed]);
    }

    /**
     * Hapus packing satu RFID dalam satu transaksi: baris bersih TERBUKA
     * dihapus, outstanding kembali ke GUDANG.
     */
    private function removePackingRow(string $rfid): array
    {
        $open = DB::table('bersih')
            ->where('bersih_rfid', $rfid)
            ->where(function ($q) {
                $q->whereNull('bersih_delivery')->orWhere('bersih_delivery', '');
            })
            ->orderByDesc('bersih_id')
            ->get();

        if ($open->isEmpty()) {
            $done = DB::table('bersih')->where('bersih_rfid', $rfid)->whereNotNull('bersih_delivery')->orderByDesc('bersih_id')->first();
            if ($done) {
                return ['ok' => false, 'rfid' => $rfid, 'message' => "{$rfid} sudah delivery ({$done->bersih_delivery})"];
            }

            return ['ok' => false, 'rfid' => $rfid, 'message' => "{$rfid} belum pernah packing"];
        }

        DB::beginTransaction();
        try {
            DB::table('bersih')->whereIn('bersih_id', $open->pluck('bersih_id')->all())->delete();

            DB::table('outstanding')->where('outstanding_rfid', $rfid)->update([
                'outstanding_status_proses' => 'GUDANG',
                'outstanding_updated_at' => now()->format('Y-m-d H:i:s'),
                'outstanding_updated_by' => auth()->id(),
            ]);

            try {
                activity(LogType::PACKING)
                    ->causedBy(auth()->user())
                    ->withProperties(['rfid' => $rfid, 'codes' => $open->pluck('bersih_barcode')->unique()->values()->all()])
                    ->log("Hapus packing RFID {$rfid} (kembali ke GUDANG)");
            } catch (\Throwable $e) {
            }

            DB::commit();

            return ['ok' => true, 'rfid' => $rfid, 'message' => 'OK'];
        } catch (\Throwable $th) {
            DB::rollBack();
            report($th);

            return ['ok' => false, 'rfid' => $rfid, 'message' => "{$rfid} gagal: ".(config('app.debug') ? $th->getMessage() : 'kesalahan server')];
        }
    }
}
