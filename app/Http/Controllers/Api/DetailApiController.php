<?php

namespace App\Http\Controllers\Api;

use App\Enums\TransactionType;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Plugins\Notes;

class DetailApiController extends Controller
{
    /**
     * POST /api/detail/rfid — detail linen per RFID.
     *
     * Kontrak legacy andalan: satu item per RFID yang diminta, urutannya mengikuti
     * input, dan RFID yang tidak dikenal tetap dikembalikan dengan nilai null.
     */
    public function rfid(Request $request)
    {
        $request->validate([
            'rfid' => 'required|array|min:1',
            'rfid.*' => 'required|string',
        ]);

        $rfids = array_values(array_unique($request->input('rfid')));

        // ponytail: hanya kolom + join yang benar-benar dipakai desktop
        // (ApiModels\RfidDetail): jenis/rs/ruangan/outstanding. Dulu
        // detail_linen.* + join jenis_bahan/supplier/users ikut terambil
        // padahal tidak ada yang membaca bahan_nama/supplier_nama/user_nama/
        // tanggal/pemakaian — dibuang supaya query scan batch tetap ringan.
        $rows = DB::table('detail_linen')
            ->leftJoin('outstanding', 'detail_linen.detail_rfid', '=', 'outstanding.outstanding_rfid')
            ->leftJoin('jenis_linen', 'jenis_linen.jenis_id', '=', 'detail_linen.detail_id_jenis')
            ->leftJoin('ruangan', 'ruangan.ruangan_id', '=', 'detail_linen.detail_id_ruangan')
            ->leftJoin('rs', 'rs.rs_id', '=', 'detail_linen.detail_id_rs')
            ->whereIn('detail_linen.detail_rfid', $rfids)
            ->select([
                'detail_linen.detail_rfid',
                'detail_linen.detail_id_jenis',
                'detail_linen.detail_status_cuci',
                'detail_linen.detail_status_kepemilikan',
                'outstanding.outstanding_status_transaksi',
                'outstanding.outstanding_status_proses',
                'jenis_linen.jenis_nama',
                'ruangan.ruangan_nama',
                'rs.rs_nama',
            ])
            ->get()
            ->keyBy('detail_rfid');

        $kosong = array_fill_keys([
            'jenis_id', 'jenis_nama', 'rs_nama', 'ruangan_nama', 'status_cuci',
            'status_transaksi', 'status_proses', 'status_kepemilikan',
        ], null);

        $data = [];
        foreach ($rfids as $rfid) {
            $row = $rows->get($rfid);

            if ($row === null) {
                $data[] = ['rfid' => $rfid] + $kosong;

                continue;
            }

            $data[] = [
                'rfid' => $rfid,
                'jenis_id' => $row->detail_id_jenis,
                'jenis_nama' => $row->jenis_nama ?? '',
                'rs_nama' => $row->rs_nama ?? '',
                'ruangan_nama' => $row->ruangan_nama ?? '',
                'status_cuci' => $row->detail_status_cuci,
                'status_transaksi' => $row->outstanding_status_transaksi ?? TransactionType::BERSIH,
                'status_proses' => $row->outstanding_status_proses ?? TransactionType::BERSIH,
                'status_kepemilikan' => $row->detail_status_kepemilikan,
            ];
        }

        return Notes::data($data);
    }
}
