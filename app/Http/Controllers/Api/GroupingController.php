<?php

namespace App\Http\Controllers\Api;

use App\Enums\LinenStatusEnum;
use App\Enums\LogType;
use App\Enums\RsStatusEnum;
use App\Enums\TransactionType;
use App\Http\Controllers\Controller;
use App\Models\DetailLinen;
use App\Models\Outstanding;
use App\Models\Rs;
use App\Models\Transaksi;
use App\Models\TransaksiMaster;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Plugins\Notes;
use Throwable;

/**
 * Grouping QC per RFID — adopsi closure legacy di routes/api.php.
 *
 * Kontrak desktop (GroupingDAO): response OBJEK MENTAH tanpa envelope Notes
 * (rfid, linen_id/linen_nama = jenis linen, status_*, tanggal_*, user_nama,
 * status_linen) + 1 baris activity GROUPING per scan bila RFID ketemu.
 *
 * Aturan main:
 * - Grouping = QC lolos = linen masuk gudang utama (GUDANG), simpan/refresh
 *   baris outstanding; tandai baris transaksi lahir-grouping (key prefix GRP)
 *   yang belum di-grouping (transaksi_grouping = 'YA',
 *   transaksi_grouping_date = hari ini). Baris sync kotor (flag 'TIDAK')
 *   tidak ikut diflag.
 * - Aturan pokok: cek outstanding dulu — RFID belum ada di outstanding =
 *   stay baru → insert SEKALIGUS ke outstanding + transaksi (satu tempat,
 *   key prefix GRP, grouping YA + tanggal hari ini, idempoten per hari
 *   anti dobel-scan). Outstanding sudah ada = cukup refresh (kecuali
 *   PACKING), tanpa baris transaksi baru.
 * - Outstanding (baru maupun sudah ada, termasuk REGISTER) →
 *   FREE → rs_ori + ruangan = null (gudang pusat tanpa pemilik), tapi
 *   rs_scan = RS asal (detail_id_rs) TETAP disimpan — tiruan legacy
 *   (andalan grouping: hanya FREE yang di-null, rs_scan dipertahankan)
 *   supaya counter total/outstanding per RS tetap ketemu sebelum packing.
 * - Non-FREE (DEDICATED/GROUP/lain) → JANGAN HAPUS (simpan
 *   detail_id_rs/detail_id_ruangan, fallback outstanding lama + pemilik
 *   config bila detail null).
 *   Asal RS tercatat di baris transaksi.
 * - RFID tak dikenal → Notes::error (bukan 404 mentah).
 */
class GroupingController extends Controller
{
    /** Cache hasil Schema::hasTable per request (hindari hit information_schema berulang). */
    private static array $tableCache = [];

    public function show(string $rfid)
    {

        $rfid = trim($rfid);

        if ($rfid === '') {
            return Notes::error(null, 'RFID tidak boleh kosong');
        }

        $prevIsolation = null;
        try {
            // Transaksi grouping di READ COMMITTED (bukan lock eksplisit):
            // REPEATABLE READ memasang gap lock pada insert/update baris yang
            // belum ada — itu bahan baku deadlock 1213 di insert outstanding
            // (log prod: semua deadlock dari storeNewStay) dan snapshot basi
            // penyebab 1020 di cabang update. Di READ COMMITTED hanya baris
            // yang benar-benar disentuh yang dikunci; request lain tetap
            // jalan paralel dan hanya bentrok tulis sungguhan yang menunggu
            // commit lawan (transaksi grouping selesai dalam mili-detik).
            // Isolation sesi dikembalikan di finally.
            // Nama variabel beda antar versi: MySQL 8 transaction_isolation,
            // MariaDB lama tx_isolation. Gagal baca isolation BUKAN error
            // grouping — prevIsolation tetap default REPEATABLE READ dan
            // SET di bawah juga dibungkus try terpisah.
            $prevIsolation = 'REPEATABLE READ';
            foreach (['transaction_isolation', 'tx_isolation'] as $isoVar) {
                try {
                    $row = DB::selectOne("SELECT @@SESSION.{$isoVar} AS iso");
                    $iso = strtoupper(str_replace('-', ' ', (string) ($row->iso ?? '')));
                    if (in_array($iso, ['REPEATABLE READ', 'READ COMMITTED', 'READ UNCOMMITTED', 'SERIALIZABLE'], true)) {
                        $prevIsolation = $iso;
                    }
                    break;
                } catch (\Throwable $ignored) {
                }
            }
            try {
                DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
            } catch (\Throwable $ignored) {
            }

            // ponytail: DB::transaction = commit/rollback otomatis — gagal di
            // tengah (termasuk log activity) me-rollback semuanya, tanpa
            // begin/commit manual yang rawan lupa rollback di cabang baru.
            //
            // TANPA lock dan TANPA menunggu siapa pun: bila transaksi ini
            // kalah konkurensi (deadlock 1213 / lock timeout 1205 / record
            // changed 1020 / duplicate key 1062 saat insert outstanding),
            // transaksi yang menang sudah commit dan ter-rollback total di
            // sini — jalankan SATU kali rerun fresh. Rerun membaca state
            // terbaru: outstanding sudah ada → jalur update (bukan insert
            // tabrakan), transaksi hari ini sudah ada → tidak dibuat dobel.
            // Hasilnya respons SUKSES seperti request pertama, bukan error,
            // dan tidak ada yang menunggu lock. Rerun yang kalah lagi jatuh
            // ke catch di bawah dan di-return pendek sebagai dilewati.
            try {
                $resource = DB::transaction(fn () => $this->process($rfid));
            } catch (QueryException $e) {
                if (! self::isConcurrencyLoser($e) && ! self::isDuplicateKey($e)) {
                    throw $e;
                }
                Log::warning('Grouping kalah konkurensi sekali, rerun fresh tanpa lock: '.$rfid);
                $resource = DB::transaction(fn () => $this->process($rfid));
            }
        } catch (ModelNotFoundException $e) {
            return Notes::error($rfid, 'RFID '.$rfid.' tidak ditemukan');
        } catch (GroupingTooSoonException $e) {
            return Notes::error($rfid, $e->getMessage());
        } catch (QueryException $e) {
            // Konflik konkurensi antar-transaksi: deadlock / lock wait timeout
            // (SQLSTATE 40001, driver 1213/1205), "Record has changed since
            // last read" (HY000/1020), atau duplicate key (23000/1062).
            // Titik ini hanya tercapai bila rerun fresh SATU kali di atas
            // ikut kalah — bukan jalur normal. Baru di sini request
            // digagalkan dan langsung di-return pendek, tanpa report()
            // sebagai ERROR (contention normal, bukan kegagalan sistem).
            // Desktop membaca pesan ini sebagai "sudah diproses di perangkat
            // lain": tag dilewati, tidak di-retry, antrean lanjut.
            if (self::isConcurrencyLoser($e) || self::isDuplicateKey($e)) {
                Log::warning('Grouping konflik konkurensi setelah rerun, tag dilewati (sudah diproses device lain): '.$rfid);

                return Notes::error($rfid, 'Tag sudah diproses di perangkat lain — dilewati.');
            }

            report($e);
            if ((int) $e->getCode() === 23000) {
                if (config('app.debug')) {
                    $message = explode('for key', $e->getMessage());
                    $clean = str_replace('SQLSTATE[23000]: Integrity constraint violation: 1062', 'RFID', $message[0] ?? $e->getMessage());

                    return Notes::error($clean);
                }

                return Notes::error($rfid, 'RFID sudah terdaftar.');
            }

            return Notes::error($rfid, config('app.debug') ? $e->getMessage() : 'Terjadi kesalahan pada server.');
        } catch (Throwable $e) {
            report($e);
            if ((int) $e->getCode() === 23000) {
                if (config('app.debug')) {
                    $message = explode('for key', $e->getMessage());
                    $clean = str_replace('SQLSTATE[23000]: Integrity constraint violation: 1062', 'RFID', $message[0] ?? $e->getMessage());

                    return Notes::error($clean);
                }

                return Notes::error($rfid, 'RFID sudah terdaftar.');
            }

            return Notes::error($rfid, config('app.debug') ? $e->getMessage() : 'Terjadi kesalahan pada server.');
        } finally {
            if ($prevIsolation) {
                $iso = strtoupper(str_replace('-', ' ', $prevIsolation));
                if (! in_array($iso, ['REPEATABLE READ', 'READ COMMITTED', 'READ UNCOMMITTED', 'SERIALIZABLE'], true)) {
                    $iso = 'REPEATABLE READ';
                }
                try {
                    DB::statement("SET SESSION TRANSACTION ISOLATION LEVEL {$iso}");
                } catch (\Throwable $ignored) {
                }
            }
        }

        // Desktop GroupingDAO expects raw object (bukan envelope Notes).
        return response()->json($resource);
    }

    /**
     * True bila exception adalah konflik konkurensi yang membuat transaksi
     * ini kalah dari transaksi lain: deadlock (SQLSTATE 40001 / driver 1213),
     * lock wait timeout (driver 1205), atau record changed since last read
     * (SQLSTATE HY000 / driver 1020 — baris outstanding berubah setelah
     * snapshot transaksi ini dibaca). Bukan error sistem.
     */
    private static function isConcurrencyLoser(QueryException $e): bool
    {
        $sqlState = $e->errorInfo[0] ?? null;
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        return $sqlState === '40001'
            || in_array($driverCode, [1213, 1205, 1020], true)
            || str_contains($e->getMessage(), 'Deadlock found')
            || str_contains($e->getMessage(), 'Lock wait timeout exceeded')
            || str_contains($e->getMessage(), 'Record has changed since last read');
    }

    /**
     * True bila exception adalah duplicate key (SQLSTATE 23000 / driver 1062)
     * — di grouping berarti baris outstanding/transaksi/master yang sama
     * baru saja dibuat transaksi lain lebih dulu.
     */
    private static function isDuplicateKey(QueryException $e): bool
    {
        $sqlState = $e->errorInfo[0] ?? null;
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        return $sqlState === '23000'
            || $driverCode === 1062
            || str_contains($e->getMessage(), 'Duplicate entry');
    }

    /**
     * Bentuk alternatif RFID untuk lookup (aturan sama dengan desktop
     * R700Service::CanonicalEpc): hex genap yang byte-nya printable ASCII
     * <-> teksnya, dua arah karena DB campuran (register handheld = hex,
     * register R700 = teks). Maksimal 2 kandidat, tanpa query bila tak ada.
     *
     * @return string[]
     */
    private static function alternateRfids(string $rfid): array
    {
        $alts = [];

        if (strlen($rfid) > 0 && strlen($rfid) % 2 === 0 && preg_match('/\A[0-9A-Fa-f]+\z/', $rfid)) {
            $bin = @hex2bin($rfid);
            if (is_string($bin) && $bin !== '' && preg_match('/\A[\x20-\x7E]+\z/', $bin)) {
                $alts[] = strtoupper($bin);
            }
        }

        if (preg_match('/\A[\x20-\x7E]+\z/', $rfid)) {
            $hex = strtoupper(bin2hex($rfid));
            if ($hex !== $rfid) {
                $alts[] = $hex;
            }
        }

        return array_values(array_unique($alts));
    }

    /**
     * Inti transaksional: differential update — hanya tabel yang berubah
     * yang ditulis (1× update outstanding ATAU 1× insert outstanding +
     * 1× insert transaksi untuk stay baru).
     *
     * @return array<string,mixed> resource mentah untuk desktop
     */
    private function process(string $rfid): array
    {
        $user = auth()->user();
        $userId = $user->id;
        $userName = $user->name ?? (string) $userId;
        $now = now();
        $date = $now->format('Y-m-d H:i:s');
        $today = $now->format('Y-m-d');

        // BKA: DetailLinen primary = detail_rfid, bukan id. Satu query
        // dengan semua relasi yang dipakai response (tanpa N+1).
        // Format ganda: handheld RWDev kirim hex mentah ("4430..."), R700 +
        // DB pakai teks ASCII ("D000..."). Cari bentuk persis dulu, lalu
        // bentuk alternatif — tulis/balas selalu pakai bentuk tersimpan.
        // TANPA lockForUpdate (sengaja): request yang kalah tidak boleh
        // MENUNGGU request lain selesai — itu terasa seperti hang/not
        // responding di desktop. Dua device men-scan RFID yang sama
        // bersamaan → insert outstanding tabrakan → MariaDB langsung
        // memilih korban deadlock (1213) atau duplicate key; show()
        // menjalankan satu rerun fresh (state terbaru → jalur update),
        // bukan menunggu dan bukan me-return error.
        $detail = DetailLinen::with(['hasRs', 'hasRuangan', 'hasJenis', 'hasBahan', 'hasSupplier'])
            ->where('detail_rfid', $rfid)
            ->first();

        if (! $detail) {
            $alts = self::alternateRfids($rfid);
            if ($alts !== []) {
                $detail = DetailLinen::with(['hasRs', 'hasRuangan', 'hasJenis', 'hasBahan', 'hasSupplier'])
                    ->whereIn('detail_rfid', $alts)
                    ->first();
            }
        }

        if (! $detail) {
            throw new ModelNotFoundException("RFID {$rfid} tidak ditemukan");
        }

        $rfid = $detail->detail_rfid;

        $this->log("Grouping QC RFID {$rfid}", $detail, $rfid);

        $statusLinen = $detail->detail_status_linen;

        // Cooldown 24 jam: linen yang baru di-delivery (BERSIH, tanpa
        // outstanding) tidak boleh masuk kotor lagi — cegah salah scan /
        // double cycle. Lewat 24 jam boleh kotor lagi seperti biasa.
        // Patokan = detail_updated_at yang ditulis delivery
        // (PackingDeliveryController::updateDetailsToBersih).
        if ($statusLinen === TransactionType::BERSIH && $detail->detail_updated_at) {
            try {
                $deliveredAt = Carbon::parse($detail->detail_updated_at);
                if ($deliveredAt->greaterThan($now->copy()->subDay())) {
                    $readyAt = $deliveredAt->copy()->addDay()->format('d/m/Y H:i');
                    throw new GroupingTooSoonException(
                        'Linen baru di-delivery ('.$deliveredAt->format('d/m/Y H:i').'), baru boleh kotor lagi setelah '.$readyAt.'.'
                    );
                }
            } catch (GroupingTooSoonException $e) {
                throw $e;
            } catch (Throwable $e) {
                // Tanggal korup/tak terbaca → lewatkan guard, jangan blokir operasional.
            }
        }

        // Key prefix GRP = penanda baris lahir dari grouping (bukan scan kotor).
        $key = $this->uniqueKey((string) env('CODE_GROUPING', 'GRP'));

        $outstanding = Outstanding::where('outstanding_rfid', $rfid)->first();

        // ponytail: flag response HANYA terisi bila request ini membuat baris
        // transaksi (KOTOR/REGISTER) — status linen yang sudah ada sebelumnya
        // tidak ikut (legacy: $flag default 'Normal').
        $flag = 'Normal';

        if ($outstanding) {
            // Sudah PACKING jangan diturunkan lagi ke GUDANG — pertahankan
            // status packing (RS/ruangan/timestamp ikut utuh).
            if (($outstanding->outstanding_status_proses ?? null) !== 'PACKING') {
                $outstanding->update($this->outstandingData($detail, $rfid, $date, $userId, $outstanding));
            }
        } else {
            // Stay baru (belum ada di outstanding): insert SEKALIGUS ke
            // outstanding + transaksi — satu-satunya tempat grouping
            // melahirkan baris transaksi.
            [$outstanding, $flag] = $this->storeNewStay($detail, $rfid, $key, $date, $today, $userId, $statusLinen);
        }

        // Posisi linen = gudang utama (QC lolos = masuk gudang). Satu-satunya
        // tulis ke detail_linen di flow ini (tanpa dead-store status perantara).
        $detail->update(['detail_status_linen' => LinenStatusEnum::GUDANG]);

        // Tandai transaksi RFID ini yang lahir dari grouping (key prefix GRP)
        // sebagai sudah di-grouping — hanya baris yang masih kosong.
        // Baris sync kotor (flag TIDAK) tidak ikut diflag YA.
        $grpPrefix = (string) env('CODE_GROUPING', 'GRP');
        Transaksi::where('transaksi_rfid', $rfid)
            ->whereNull('transaksi_grouping_date')
            ->where('transaksi_key', 'like', $grpPrefix.'%')
            ->update(['transaksi_grouping_date' => $today, 'transaksi_grouping' => 'YA']);

        $this->touchOpnameScan($rfid, $outstanding->outstanding_key ?? $key, $date);

        return $this->toResource($detail, $outstanding, $rfid, $userName, $flag);
    }

    /**
     * Stay baru (RFID belum ada di outstanding): insert SEKALIGUS ke
     * outstanding + transaksi — satu-satunya tempat grouping melahirkan
     * baris transaksi (key prefix GRP, grouping YA + tanggal hari ini).
     * Idempoten per hari: bila transaksi hasil scan (KOTOR/REJECT/REWASH/...)
     * hari ini sudah ada, transaksi tidak dibuat lagi — outstanding tetap
     * dibuat. (Baris status REGISTER dikecualikan: itu jejak grouping,
     * bukan hasil scan — scan kotor sesudahnya di hari yang sama harus
     * tetap tercatat. Lihat todayExisting di TransaksiApiController.)
     * Status ikut linen: fresh REGISTER → REGISTER, selain itu KOTOR.
     * RS + lokasi ikut aturan outstandingData (dedicated tidak di-null).
     *
     * @return array{0: Outstanding, 1: string} model + flag status_linen response
     */
    private function storeNewStay(
        DetailLinen $detail,
        string $rfid,
        string $key,
        string $date,
        string $today,
        int $userId,
        ?string $statusLinen,
    ): array {
        $isRegister = $statusLinen === LinenStatusEnum::REGISTER || $statusLinen === 'REGISTER';
        $transaksiStatus = $isRegister ? 'REGISTER' : TransactionType::KOTOR;
        $flag = 'Normal';

        // Hanya transaksi hasil scan yang menahan pembuatan baris baru —
        // baris REGISTER lahir dari grouping, bukan dari scan.
        $existsToday = Transaksi::where('transaksi_rfid', $rfid)
            ->whereDate('transaksi_created_at', $today)
            ->where('transaksi_status', '!=', 'REGISTER')
            ->exists();

        if (! $existsToday) {
            $this->log("Grouping QC_TRANSACTION RFID {$rfid}", $detail, $rfid);

            Transaksi::create([
                'transaksi_key' => $key,
                'transaksi_rfid' => $rfid,
                'transaksi_rs_ori' => $detail->detail_id_rs,
                'transaksi_rs_scan' => $detail->detail_id_rs,
                'transaksi_beda_rs' => 'TIDAK',
                'transaksi_id_ruangan' => $detail->detail_id_ruangan,
                'transaksi_status' => $transaksiStatus,
                'transaksi_grouping' => 'YA',
                'transaksi_grouping_date' => $today,
                'transaksi_created_at' => $date,
                'transaksi_created_by' => $userId,
                'transaksi_updated_at' => $date,
                'transaksi_updated_by' => $userId,
            ]);

            $this->persistMaster($key, $detail->detail_id_rs, $transaksiStatus, $today, $date, $userId);

            $flag = $isRegister ? 'REGISTER' : 'KOTOR';
        }

        $this->touchPending($rfid, $transaksiStatus, $date);

        $data = $this->outstandingData($detail, $rfid, $date, $userId);

        // ponytail: outstanding_status_transaksi = ENUM KOTOR/REJECT/REWASH/
        // REGISTER/WAREHOUSE/HUB — status linen lain (mis. BERSIH/GUDANG)
        // dipaksa KOTOR agar tidak 500 truncation.
        $allowed = [
            TransactionType::KOTOR, TransactionType::REJECT,
            TransactionType::REWASH, 'REGISTER', 'WAREHOUSE', 'HUB',
        ];

        $createdAt = $date;
        if ($isRegister && $detail->detail_created_at) {
            $createdAt = Carbon::parse($detail->detail_created_at)->format('Y-m-d H:i:s');
        }

        $outstanding = Outstanding::create($data + [
            'outstanding_key' => $key,
            'outstanding_status_transaksi' => in_array($statusLinen, $allowed, true) ? $statusLinen : TransactionType::KOTOR,
            'outstanding_created_at' => $createdAt,
            'outstanding_created_by' => $userId,
        ]);

        return [$outstanding, $flag];
    }

    /**
     * Auto number CODE + ymd + 4 digit random, retry ≤5x bila duplikat.
     */
    private function uniqueKey(string $prefix): string
    {
        $ymd = date('ymd');
        $key = $prefix.$ymd.str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);

        $try = 0;
        while ($try < 5 && Transaksi::where('transaksi_key', $key)->exists()) {
            $key = $prefix.$ymd.str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
            $try++;
        }

        return $key;
    }

    /**
     * Payload outstanding saat grouping (QC lolos → GUDANG), tiruan legacy
     * (backup/routes/api.php closure grouping):
     * - FREE → rs_ori + ruangan = null, tapi rs_scan = RS asal
     *   (detail_id_rs) TETAP disimpan agar counter total/outstanding per RS
     *   dan packing tetap tahu asal linen sebelum packing mengisi ulang
     *   rs_scan + ruangan tujuan.
     * - Non-FREE (DEDICATED/GROUP/lain) → JANGAN HAPUS: simpan
     *   detail_id_rs/detail_id_ruangan (fallback ke outstanding lama bila
     *   detail null supaya tidak ke-reset, fallback ke pemilik config bila
     *   detail_id_rs null) agar RS + lokasi tidak hilang di outstanding.
     * - Kedua cabang menandai transaksi_grouping = 'YA' +
     *   transaksi_grouping_date = hari ini bila kolomnya ada di tabel
     *   outstanding (kolom warisan produksi) supaya tidak selalu null.
     */
    private function outstandingData(DetailLinen $detail, string $rfid, string $date, int $userId, ?Outstanding $existing = null): array
    {
        $base = [
            'outstanding_rfid' => $rfid,
            'outstanding_status_proses' => 'GUDANG',
            'outstanding_id_warehouse' => (int) env('GUDANG_UTAMA_ID', 1),
            'outstanding_updated_at' => $date,
            'outstanding_updated_by' => $userId,
            'outstanding_status_hilang' => 'NORMAL',
            'outstanding_hilang_created_at' => null,
            'outstanding_pending_created_at' => null,
        ];

        // Tandai grouping di outstanding (kolom warisan, tidak ada di semua env).
        if (self::hasColumn('outstanding', 'transaksi_grouping')) {
            $base['transaksi_grouping'] = 'YA';
        }
        if (self::hasColumn('outstanding', 'transaksi_grouping_date')) {
            $base['transaksi_grouping_date'] = substr($date, 0, 10);
        }

        // Legacy hanya me-null-kan kepemilikan FREE (rs_ori + ruangan),
        // rs_scan asal tetap disimpan. Non-FREE (termasuk GROUP) keep semua.
        $isFree = strtoupper(trim((string) ($detail->detail_status_kepemilikan ?? ''))) === RsStatusEnum::FREE;

        if ($isFree) {
            return $base + [
                'outstanding_rs_ori' => null,
                'outstanding_rs_scan' => $detail->detail_id_rs ?? $existing?->outstanding_rs_scan ?? $existing?->outstanding_rs_ori,
                'outstanding_id_ruangan' => null,
            ];
        }

        return $base + [
            'outstanding_rs_ori' => $detail->detail_id_rs ?? $existing?->outstanding_rs_ori ?? $this->dedicatedOwnerId($detail),
            'outstanding_rs_scan' => $detail->detail_id_rs ?? $existing?->outstanding_rs_scan ?? $existing?->outstanding_rs_ori ?? $this->dedicatedOwnerId($detail),
            'outstanding_id_ruangan' => $detail->detail_id_ruangan ?? $existing?->outstanding_id_ruangan,
        ];
    }

    /**
     * Satu pemilik RS DEDICATED dari config_linen (fallback bila
     * detail_id_rs null pada linen dedicated — jangan kembalikan null).
     */
    private function dedicatedOwnerId(DetailLinen $detail): ?int
    {
        try {
            $ownerIds = DB::table('config_linen')->where('detail_rfid', $detail->detail_rfid)->pluck('rs_id')->all();

            if ($ownerIds === []) {
                return null;
            }

            return Rs::whereIn('rs_id', $ownerIds)
                ->where('rs_status', RsStatusEnum::DEDICATED)
                ->value('rs_id');
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Header master 1 baris per key grouping (idempoten) supaya muncul di
     * /transaksi/table + report berbasis master. Qty = SUM jenis_berat
     * (berat jenis linen), bukan inputan — grouping tidak menimbang.
     * Null bila jenis tidak punya berat (belum diketahui).
     */
    private function persistMaster(string $key, ?int $rsId, string $status, string $today, string $date, int $userId): void
    {
        try {
            if (! self::hasTable('transaksi_master')) {
                return;
            }

            // ponytail: hitung dari baris transaksi key ini (pola sama dengan
            // beratBersih() di TransaksiApiController) — 1 RFID per key
            // grouping, tapi SUM tetap benar bila key dipakai ulang.
            $qty = (float) DB::table('transaksi')
                ->join('detail_linen', 'detail_linen.detail_rfid', '=', 'transaksi.transaksi_rfid')
                ->join('jenis_linen', 'jenis_linen.jenis_id', '=', 'detail_linen.detail_id_jenis')
                ->where('transaksi.transaksi_key', $key)
                ->sum('jenis_linen.jenis_berat');

            $master = TransaksiMaster::firstOrNew(['master_kode' => $key]);
            $isNew = ! $master->exists;

            $master->master_rs_id = $rsId;
            $master->master_status = $status;
            $master->master_tanggal = $today;
            $master->master_qty = $qty > 0 ? round($qty, 3) : null;
            $master->master_updated_at = $date;
            $master->master_updated_by = $userId;

            if ($isNew) {
                $master->master_created_at = $date;
                $master->master_created_by = $userId;
            }

            $master->save();
        } catch (Throwable $e) {
        }
    }

    /**
     * Pending update legacy — hanya bila tabel ada (cached).
     */
    private function touchPending(string $rfid, string $transaksiStatus, string $date): void
    {
        try {
            if (! self::hasTable('pending')) {
                return;
            }

            DB::table('pending')
                ->where('pending_transaksi', '!=', TransactionType::BERSIH)
                ->where('pending_rfid', $rfid)
                ->update([
                    'pending_updated_at' => $date,
                    'pending_transaksi' => $transaksiStatus,
                    'pending_proses' => 'QC',
                ]);
        } catch (Throwable $e) {
        }
    }

    /**
     * Opname aktif: tandai RFID ini ketemu via QC (kolom tinyint 0|1).
     */
    private function touchOpnameScan(string $rfid, string $key, string $date): void
    {
        try {
            if (! self::hasTable('opname') || ! self::hasTable('opname_detail')) {
                return;
            }

            $opname = DB::table('opname')->where('opname_status', 1)->first();

            if (! $opname) {
                return;
            }

            DB::table('opname_detail')
                ->where('opname_detail_id_opname', $opname->opname_id)
                ->where('opname_detail_rfid', $rfid)
                ->where('opname_detail_ketemu', 0)
                ->update([
                    'opname_detail_scan_rs' => 1,
                    'opname_detail_ketemu' => 1,
                    'opname_detail_waktu' => $date,
                    'opname_detail_sync' => 1,
                    'opname_detail_reff' => $key,
                    'opname_detail_scan_by' => 'QC',
                ]);
        } catch (Throwable $e) {
        }
    }

    private static function hasTable(string $table): bool
    {
        return self::$tableCache[$table] ??= Schema::hasTable($table);
    }

    private static function hasColumn(string $table, string $column): bool
    {
        $key = $table.'.'.$column;

        if (! array_key_exists($key, self::$tableCache)) {
            try {
                self::$tableCache[$key] = Schema::hasColumn($table, $column);
            } catch (Throwable $e) {
                self::$tableCache[$key] = false;
            }
        }

        return (bool) self::$tableCache[$key];
    }

    private function log(string $message, DetailLinen $detail, string $rfid): void
    {
        try {
            activity(LogType::GROUPING)
                ->causedBy(auth()->user())
                ->performedOn($detail)
                ->withProperties(['rfid' => $rfid])
                ->log($message);
        } catch (Throwable $e) {
        }
    }

    /**
     * Resource mentah GroupingDAO desktop — key & tipe string dipertahankan
     * (linen_id/linen_nama = jenis linen, bukan RFID).
     *
     * @return array<string,mixed>
     */
    private function toResource(
        DetailLinen $detail,
        Outstanding $outstanding,
        string $rfid,
        string $userName,
        string $flag,
    ): array {
        // ponytail: pakai model outstanding yang sudah dipegang (tanpa
        // re-query fresh) — created_at/updated_at sudah sinkron di memori.
        $fmt = fn ($v) => $v ? Carbon::parse($v)->format('Y-m-d') : null;

        return [
            'rfid' => $rfid,
            'linen_id' => (string) ($detail->detail_id_jenis ?? ''),
            'linen_nama' => $detail->hasJenis?->jenis_nama ?? '',
            'rs_id' => (string) ($detail->detail_id_rs ?? ''),
            'rs_nama' => $detail->hasRs?->rs_nama ?? '',
            'ruangan_id' => (string) ($detail->detail_id_ruangan ?? ''),
            'ruangan_nama' => $detail->hasRuangan?->ruangan_nama ?? '',
            'status_transaksi' => $outstanding->outstanding_status_transaksi ?? '',
            'status_proses' => $outstanding->outstanding_status_proses ?? 'GUDANG',
            'status_kepemilikan' => $detail->detail_status_kepemilikan ?? null,
            'tanggal_create' => $fmt($outstanding->outstanding_created_at),
            'tanggal_update' => $fmt($outstanding->outstanding_updated_at),
            'user_nama' => $userName,
            'status_linen' => $flag,
        ];
    }
}

/**
 * Guard cooldown grouping: linen < 24 jam sejak delivery.
 * Ditangkap show() menjadi Notes::error (jalur error yang sama
 * dengan RFID tak dikenal, sudah ditangani desktop).
 */
class GroupingTooSoonException extends \RuntimeException
{
}
