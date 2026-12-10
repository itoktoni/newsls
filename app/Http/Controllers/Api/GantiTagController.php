<?php

namespace App\Http\Controllers\Api;

use App\Enums\LogType;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Plugins\Notes;

/**
 * BARU — endpoint untuk tab Ganti Tag desktop.
 * Tidak mengubah controller yang sudah ada.
 */
class GantiTagController extends Controller
{
    /**
     * POST /api/detail/ganti-rfid — tukar RFID lama ke baru.
     * Update detail_linen + outstanding + baris bersih yang masih terbuka,
     * dalam satu transaksi. Riwayat transaksi/cetak/delivery yang sudah
     * terjadi TIDAK diubah.
     */
    public function gantiRfid(Request $request)
    {
        $request->validate([
            'rfid_lama' => 'required|string',
            'rfid_baru' => 'required|string|different:rfid_lama',
        ]);

        $lama = trim($request->input('rfid_lama'));
        $baru = trim($request->input('rfid_baru'));

        if (! DB::table('detail_linen')->where('detail_rfid', $lama)->exists()) {
            return Notes::validation("RFID lama {$lama} tidak ditemukan di detail_linen.", ['rfid_lama' => [$lama]]);
        }
        foreach (['detail_linen:detail_rfid', 'outstanding:outstanding_rfid', 'transaksi:transaksi_rfid', 'bersih:bersih_rfid'] as $col) {
            [$table, $field] = explode(':', $col);
            if (DB::table($table)->where($field, $baru)->exists()) {
                return Notes::validation("RFID baru {$baru} sudah dipakai.", ['rfid_baru' => [$baru]]);
            }
        }

        DB::beginTransaction();
        try {
            $now = now()->format('Y-m-d H:i:s');
            DB::table('detail_linen')->where('detail_rfid', $lama)->update([
                'detail_rfid' => $baru,
                'detail_updated_at' => $now,
                'detail_updated_by' => auth()->id(),
            ]);
            DB::table('outstanding')->where('outstanding_rfid', $lama)->update([
                'outstanding_rfid' => $baru,
                'outstanding_updated_at' => $now,
                'outstanding_updated_by' => auth()->id(),
            ]);
            DB::table('bersih')
                ->where('bersih_rfid', $lama)
                ->where(function ($q) {
                    $q->whereNull('bersih_delivery')->orWhere('bersih_delivery', '');
                })
                ->update(['bersih_rfid' => $baru, 'bersih_updated_at' => $now, 'bersih_updated_by' => auth()->id()]);

            try {
                activity(LogType::GANTI_LINEN)
                    ->causedBy(auth()->user())
                    ->withProperties(['rfid_lama' => $lama, 'rfid_baru' => $baru])
                    ->log("Ganti RFID {$lama} ke {$baru}");
            } catch (\Throwable $e) {
            }

            DB::commit();

            return Notes::data(['rfid_lama' => $lama, 'rfid_baru' => $baru]);
        } catch (\Throwable $th) {
            DB::rollBack();
            report($th);

            return Notes::error(config('app.debug') ? $th->getMessage() : 'Terjadi kesalahan pada server.');
        }
    }
}
