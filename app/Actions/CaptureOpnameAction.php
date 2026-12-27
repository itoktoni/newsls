<?php

namespace App\Actions;

use App\Models\Opname;
use App\Models\OpnameDetail;
use App\Support\DashboardCache;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsAction;

class CaptureOpnameAction
{
    use AsAction;

    public function handle(Opname $opname): array
    {
        if (! empty($opname->opname_capture)) {
            throw new \RuntimeException('Opname sudah di capture !');
        }

        DB::beginTransaction();
        try {
            $tgl = now()->format('Y-m-d H:i:s');
            $opname->update(['opname_capture' => $tgl]);

            // Snapshot: semua linen yang ter-assign ke RS ini via config_linen + detail
            $rows = DB::table('config_linen')
                ->where('config_linen.rs_id', $opname->opname_id_rs)
                ->leftJoin('outstanding', 'config_linen.detail_rfid', '=', 'outstanding.outstanding_rfid')
                ->join('detail_linen', function ($q) {
                    $q->on('config_linen.detail_rfid', '=', 'detail_linen.detail_rfid');
                    // Legacy: snapshot hanya linen yang kepemilikannya (config_linen)
                    // memang milik RS opname ini, bukan sekadar sedang di RS itu.
                    $q->on('config_linen.rs_id', '=', 'detail_linen.detail_id_rs');
                })
                ->select([
                    'detail_linen.detail_id_jenis',
                    'config_linen.detail_rfid',
                    'outstanding.outstanding_status_transaksi',
                    'outstanding.outstanding_status_proses',
                    'outstanding.outstanding_status_hilang',
                    'outstanding.outstanding_pending_created_at',
                    'outstanding.outstanding_hilang_created_at',
                    'detail_linen.detail_updated_at',
                ])->get();

            if ($rows->isEmpty()) {
                $this->snapshotStockAwal($opname);

                DB::commit();
                DashboardCache::flush();

                return ['captured' => 0];
            }

            $userId = auth()->id();
            $data = [];
            foreach ($rows as $r) {
                $data[] = [
                    'opname_detail_id_opname' => $opname->opname_id,
                    'opname_detail_rfid' => $r->detail_rfid,
                    'opname_detail_transaksi' => $this->mapTransaksi($r->outstanding_status_transaksi),
                    'opname_detail_proses' => $this->mapProses($r->outstanding_status_proses),
                    'opname_detail_hilang' => $r->outstanding_status_hilang ?? 'NORMAL',
                    'opname_detail_ketemu' => 0,
                    'opname_detail_scan_rs' => 0,
                    'opname_detail_sync' => 0,
                    'opname_detail_waktu' => $tgl,
                    'opname_detail_created_at' => $tgl,
                    'opname_detail_created_by' => $userId,
                    'opname_detail_updated_at' => $r->detail_updated_at ? Carbon::parse($r->detail_updated_at)->format('Y-m-d H:i:s') : null,
                    'opname_detail_pending_at' => $r->outstanding_pending_created_at ? Carbon::parse($r->outstanding_pending_created_at)->format('Y-m-d H:i:s') : null,
                    'opname_detail_hilang_at' => $r->outstanding_hilang_created_at ? Carbon::parse($r->outstanding_hilang_created_at)->format('Y-m-d H:i:s') : null,
                ];
            }

            foreach (array_chunk($data, 500) as $chunk) {
                OpnameDetail::insert($chunk);
            }

            $this->freezeParstock($opname, $rows);
            $this->snapshotStockAwal($opname);

            DB::commit();
            DashboardCache::flush();

            return ['captured' => count($data)];
        } catch (\Throwable $th) {
            DB::rollBack();
            throw $th;
        }
    }

    /**
     * Bekukan Stock Awal dari capture ini: parstock `rs_dan_jenis` per
     * jenis yang masih kosong (NULL / belum ada baris) diisi jumlah hasil
     * capture. Parstock yang sudah terisi tidak pernah ditimpa capture
     * berikutnya — datanya tidak berubah setelah pertama kali tercapture.
     */
    private function freezeParstock(Opname $opname, $rows): void
    {
        if (empty($opname->opname_id_rs)) {
            return;
        }

        $rsId = (int) $opname->opname_id_rs;
        $counts = $rows->groupBy('detail_id_jenis')->map(fn ($group) => $group->count());
        if ($counts->isEmpty()) {
            return;
        }

        $existing = DB::table('rs_dan_jenis')
            ->where('rs_id', $rsId)
            ->whereIn('jenis_id', $counts->keys()->map(fn ($id) => (int) $id)->all())
            ->get()
            ->keyBy('jenis_id');

        foreach ($counts as $jenisId => $total) {
            $jenisId = (int) $jenisId;
            if (! isset($existing[$jenisId])) {
                DB::table('rs_dan_jenis')->insert([
                    'rs_id' => $rsId,
                    'jenis_id' => $jenisId,
                    'parstock' => $total,
                ]);
            } elseif ($existing[$jenisId]->parstock === null) {
                DB::table('rs_dan_jenis')
                    ->where('rs_id', $rsId)
                    ->where('jenis_id', $jenisId)
                    ->update(['parstock' => $total]);
            }
        }
    }

    /**
     * Salin parstock `rs_dan_jenis` RS opname saat ini ke tabel snapshot
     * `opname_stock_awal` untuk opname ini (dipanggil sesudah
     * freezeParstock, dalam transaksi capture yang sama). Report Rekap
     * Opname membaca snapshot ini — perubahan `rs_dan_jenis` sesudah
     * capture tidak mengubah Stock Awal di report opname ini.
     */
    private function snapshotStockAwal(Opname $opname): void
    {
        // DB yang belum migrate: lewati snapshot (report jatuh ke
        // parstock live), capture tetap jalan.
        if (empty($opname->opname_id_rs) || ! Schema::hasTable('opname_stock_awal')) {
            return;
        }

        $rows = DB::table('rs_dan_jenis')
            ->where('rs_id', (int) $opname->opname_id_rs)
            ->get(['jenis_id', 'parstock']);

        DB::table('opname_stock_awal')
            ->where('opname_stock_awal_id_opname', $opname->opname_id)
            ->delete();

        if ($rows->isEmpty()) {
            return;
        }

        $data = [];
        foreach ($rows as $row) {
            $data[] = [
                'opname_stock_awal_id_opname' => $opname->opname_id,
                'opname_stock_awal_id_jenis' => (int) $row->jenis_id,
                'opname_stock_awal_parstock' => $row->parstock === null ? null : (int) $row->parstock,
            ];
        }

        foreach (array_chunk($data, 500) as $chunk) {
            DB::table('opname_stock_awal')->insert($chunk);
        }
    }

    /** Nilai valid enum opname_detail_proses. */
    private const PROSES_OPNAME = ['SCAN', 'QC', 'PACKING', 'PENDING', 'HILANG', 'REGISTER', 'BERSIH'];

    /** Nilai valid enum opname_detail_transaksi. */
    private const TRANSAKSI_OPNAME = ['KOTOR', 'REJECT', 'REWASH', 'REGISTER', 'BERSIH'];

    /**
     * GUDANG tidak ada di enum opname_detail_proses (ProcessType legacy juga tidak)
     * → dipetakan ke QC. Nilai lain yang tidak dikenal jatuh ke BERSIH.
     */
    private function mapProses(?string $value): string
    {
        if ($value === 'GUDANG') {
            return 'QC';
        }

        return in_array($value, self::PROSES_OPNAME, true) ? $value : 'BERSIH';
    }

    private function mapTransaksi(?string $value): string
    {
        return in_array($value, self::TRANSAKSI_OPNAME, true) ? $value : 'BERSIH';
    }
}
