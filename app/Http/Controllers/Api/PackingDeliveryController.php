<?php

namespace App\Http\Controllers\Api;

use App\Enums\LogType;
use App\Enums\RsStatusEnum;
use App\Enums\TransactionType;
use App\Http\Controllers\Controller;
use App\Models\DetailLinen;
use App\Models\Outstanding;
use App\Models\Rs;
use App\Models\Ruangan;
use App\Models\User;
use App\Support\DashboardCache;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Plugins\Notes;

class PackingDeliveryController extends Controller
{
    // =========================================================================
    // 1) PACKING — Outstanding QC/GUDANG → PACKING + cetak barcode
    // =========================================================================

    public function packing(Request $request)
    {
        if ($err = $this->validatePacking($request)) {
            return $err;
        }
        User::ensureRsAccess((int) $request->input('rs_id'));

        $input = $this->normalizePacking($request);

        if ($err = $this->assertNotAlreadyPacked($input)) {
            return $err;
        }

        if ($err = $this->assertNoOpenBersih($input)) {
            return $err;
        }

        if ($err = $this->assertReadyForPacking($input)) {
            return $err;
        }
        if ($err = $this->assertRuanganMatch($input)) {
            return $err;
        }
        if ($err = $this->assertOwnership($input)) {
            return $err;
        }
        if ($err = $this->assertNotClean($input)) {
            return $err;
        }
        if ($err = $this->assertBarcodeLimit($input)) {
            return $err;
        }

        return $this->executePacking($input);
    }

    private function validatePacking(Request $request)
    {
        $v = Validator::make($request->all(), [
            'rfid' => 'required|array|min:1',
            'rfid.*' => 'required|string',
            'rs_id' => 'required|integer|exists:rs,rs_id',
            'ruangan_id' => 'required|integer|exists:ruangan,ruangan_id',
            'status_transaksi' => 'required|string',
        ], [
            'rfid.required' => 'Kirim minimal satu RFID.',
            'rs_id.required' => 'RS wajib dipilih.',
            'ruangan_id.required' => 'Ruangan wajib dipilih.',
            'status_transaksi.required' => 'Status transaksi wajib diisi.',
        ]);
        if ($v->fails()) {
            return Notes::validation($v->errors()->first(), $v->errors()->toArray());
        }

        return null;
    }

    private function normalizePacking(Request $request): array
    {
        $rfids = collect($request->input('rfid'))->filter()->unique()->values()->all();
        $status = $request->input('status_transaksi');
        if ($status === TransactionType::BERSIH) {
            $status = TransactionType::KOTOR;
        }

        return [
            'rfids' => $rfids,
            'rsId' => (int) $request->input('rs_id'),
            'ruanganId' => (int) $request->input('ruangan_id'),
            'status' => $status,
        ];
    }

    /**
     * RFID yang masih berstatus PACKING (RS/status apa pun) tidak boleh
     * di-packing ulang — cegah dobel packing seperti ...75 yang tercatat
     * di 2 RS (Kuningan + Cakung) tanpa delivery di antaranya.
     */
    private function assertNotAlreadyPacked(array $input)
    {
        $rows = Outstanding::whereIn('outstanding_rfid', $input['rfids'])
            ->where('outstanding_status_proses', 'PACKING')
            ->get(['outstanding_rfid', 'outstanding_rs_scan']);
        if ($rows->isEmpty()) {
            return null;
        }
        $names = Rs::whereIn('rs_id', $rows->pluck('outstanding_rs_scan')->unique()->all())->pluck('rs_nama', 'rs_id');
        $bad = [];
        foreach ($rows as $row) {
            $bad[] = $row->outstanding_rfid.' ('.($names[$row->outstanding_rs_scan] ?? 'rs#'.$row->outstanding_rs_scan).')';
        }

        return Notes::validation('RFID sudah di packing: '.implode(', ', $bad), ['rfid' => $bad]);
    }

    /**
     * RFID yang masih punya baris bersih dengan delivery kosong (= sudah
     * di-packing tapi belum di-delivery, walau outstanding-nya sempat
     * di-grouping balik ke GUDANG) tidak boleh di-packing ulang.
     */
    private function assertNoOpenBersih(array $input)
    {
        $open = DB::table('bersih')
            ->whereIn('bersih_rfid', $input['rfids'])
            ->where(function ($q) {
                $q->whereNull('bersih_delivery')->orWhere('bersih_delivery', '');
            })
            ->pluck('bersih_rfid')
            ->all();
        if ($open === []) {
            return null;
        }

        return Notes::validation('RFID sudah di packing (belum delivery): '.implode(', ', $open), ['rfid' => $open]);
    }

    private function assertReadyForPacking(array $input)
    {
        $count = Outstanding::whereIn('outstanding_rfid', $input['rfids'])
            ->where('outstanding_status_transaksi', $input['status'])
            ->where('outstanding_status_proses', '!=', 'PACKING')
            ->count();
        if ($count != count($input['rfids'])) {
            return Notes::validation('RFID dengan status ready packing tidak ditemukan!', ['rfid' => ['RFID dengan status ready packing tidak ditemukan!']]);
        }

        return null;
    }

    /**
     * Ruangan yang dipilih wajib sama dengan ruangan tercatat tiap RFID
     * (outstanding, fallback detail_linen) — cegah packing ruangan A untuk
     * linen ruangan B lolos. RFID yang ruangannya tidak tercatat dilewati.
     */
    private function assertRuanganMatch(array $input)
    {
        $out = Outstanding::whereIn('outstanding_rfid', $input['rfids'])
            ->get(['outstanding_rfid', 'outstanding_id_ruangan'])
            ->keyBy('outstanding_rfid');
        $unknown = [];
        foreach ($input['rfids'] as $rfid) {
            if (! isset($out[$rfid])) {
                $unknown[] = $rfid;
            }
        }
        $details = $unknown === []
            ? collect()
            : DetailLinen::whereIn('detail_rfid', $unknown)->get(['detail_rfid', 'detail_id_ruangan'])->keyBy('detail_rfid');
        $names = Ruangan::pluck('ruangan_nama', 'ruangan_id');
        $bad = [];
        foreach ($input['rfids'] as $rfid) {
            $row = $out->get($rfid);
            $known = $row !== null
                ? $row->outstanding_id_ruangan
                : ($details->get($rfid)->detail_id_ruangan ?? null);
            if ($known !== null && (int) $known !== $input['ruanganId']) {
                $bad[] = $rfid.' (ruangan '.($names[$known] ?? 'ruangan#'.$known).')';
            }
        }
        if ($bad !== []) {
            return Notes::validation('Ruangan RFID tidak sesuai: '.implode(', ', $bad), ['rfid' => $bad]);
        }

        return null;
    }

    private function assertOwnership(array $input)
    {
        try {
            $total = count($input['rfids']);
            $check = DB::table('config_linen')->where('rs_id', $input['rsId'])->whereIn('detail_rfid', $input['rfids'])->count();
            $hasConfig = DB::table('config_linen')->whereIn('detail_rfid', $input['rfids'])->exists();
            if ($hasConfig && $check != $total) {
                $dest = Rs::where('rs_id', $input['rsId'])->first(['rs_status', 'rs_id_group']);
                // RS tujuan FREE: bebas terima dari mana saja.
                if ($dest && $dest->rs_status === RsStatusEnum::FREE) {
                    return null;
                }
                // Satu group (lihat rs_id_group): tiap RFID wajib punya
                // minimal satu pemilik yang segrup dengan RS tujuan.
                $group = $dest ? $dest->rs_id_group : null;
                if ($group !== null) {
                    $covered = DB::table('config_linen as c')
                        ->join('rs as r', 'r.rs_id', '=', 'c.rs_id')
                        ->whereIn('c.detail_rfid', $input['rfids'])
                        ->where('r.rs_id_group', $group)
                        ->distinct()
                        ->count('c.detail_rfid');
                    if ($covered == $total) {
                        return null;
                    }
                }

                return Notes::validation('Status Kepemilikan RFID Bermasalah!', ['rfid' => ['Status Kepemilikan RFID Bermasalah!']]);
            }
        } catch (\Throwable $e) {
        }

        return null;
    }

    private function assertNotClean(array $input)
    {
        $count = DetailLinen::whereIn('detail_rfid', $input['rfids'])->where('detail_status_linen', TransactionType::BERSIH)->count();
        if ($count > 0) {
            return Notes::validation('Status RFID sudah bersih!', ['rfid' => ['Status RFID sudah bersih!']]);
        }

        return null;
    }

    private function assertBarcodeLimit(array $input)
    {
        $max = (int) env('TRANSACTION_BARCODE_MAXIMAL', 10);
        if (count($input['rfids']) > $max) {
            return Notes::validation('RFID maksimal '.$max, ['rfid' => ['RFID maksimal '.$max]]);
        }

        return null;
    }

    private function executePacking(array $input)
    {
        DB::beginTransaction();
        try {
            $code = generatePackingCode();
            $date = now()->format('Y-m-d H:i:s');
            $userId = auth()->id();
            $userName = auth()->user()->name ?? 'System';

            $this->updateOutstandingToPacking($input, $date, $userId);
            $this->insertBersihPacking($input, $code, $date, $userId);
            $this->insertCetakPacking($input, $code, $userName);
            $this->logPacking($input, $code);

            $report = $this->buildPackingReport($input, $code, $date, $userName);

            DB::commit();
            DashboardCache::flush();

            return Notes::data($report);
        } catch (\Throwable $th) {
            DB::rollBack();

            // Konflik konkurensi (deadlock 1213 / lock timeout 1205 / record
            // changed 1020): batch ini kalah dari device lain yang lebih
            // dulu commit untuk tag yang sama. Digagalkan saja dan langsung
            // di-return — tanpa retry, tanpa report() ERROR. Desktop
            // menampilkan pesan ini apa adanya (grid tidak dikosongkan);
            // operator menekan lagi dan tag yang sudah ter-proses akan
            // ditolak validasi dengan namanya.
            if ($th instanceof QueryException && self::isConcurrencyLoser($th)) {
                Log::warning('Packing konflik konkurensi, batch digagalkan (sudah diproses device lain): '.count($input['rfids']).' RFID, rs='.$input['rsId']);

                return Notes::error('Packing sudah diproses di perangkat lain — coba lagi.');
            }

            report($th);

            return Notes::error(config('app.debug') ? $th->getMessage() : 'Terjadi kesalahan pada server.');
        }
    }

    private function updateOutstandingToPacking(array $input, string $date, $userId): void
    {
        Outstanding::whereIn('outstanding_rfid', $input['rfids'])->update([
            'outstanding_rs_scan' => $input['rsId'],
            'outstanding_id_ruangan' => $input['ruanganId'],
            'outstanding_status_proses' => 'PACKING',
            'outstanding_updated_at' => $date,
            'outstanding_updated_by' => $userId,
            'outstanding_status_hilang' => 'NORMAL',
            'outstanding_hilang_created_at' => null,
            'outstanding_pending_created_at' => null,
        ]);
    }

    private function insertBersihPacking(array $input, string $code, string $date, $userId): void
    {
        foreach ($input['rfids'] as $rfid) {
            DB::table('bersih')->insert([
                'bersih_rfid' => $rfid,
                'bersih_status' => $this->bersihStatus($input['status']),
                'bersih_id_rs' => $input['rsId'],
                'bersih_id_ruangan' => $input['ruanganId'],
                'bersih_barcode' => strtoupper($code),
                'bersih_delivery' => null,
                'bersih_created_at' => $date,
                'bersih_updated_at' => $date,
                'bersih_created_by' => $userId,
                'bersih_updated_by' => $userId,
                'bersih_report' => null,
            ]);
        }
    }

    private function bersihStatus(string $status): string
    {
        return match ($status) {
            TransactionType::REJECT => 'REJECT',
            TransactionType::REWASH => 'REWASH',
            TransactionType::REGISTER => 'REGISTER',
            default => 'BERSIH',
        };
    }

    private function insertCetakPacking(array $input, string $code, string $userName): void
    {
        DB::table('cetak')->insert([
            'cetak_code' => $code,
            'cetak_date' => date('Y-m-d'),
            'cetak_user' => $userName,
            'cetak_id_rs' => $input['rsId'],
            'cetak_id_ruangan' => $input['ruanganId'],
            'cetak_type' => 1,
            'cetak_barcode' => $code,
            'cetak_delivery' => null,
        ]);
    }

    private function logPacking(array $input, string $code): void
    {
        // ponytail: 1 log per RFID (subject = DetailLinen) agar terlacak
        // di filter RFID activity-log, bukan 1 log batch.
        try {
            $subjects = DetailLinen::whereIn('detail_rfid', $input['rfids'])->get()->keyBy('detail_rfid');
            foreach ($input['rfids'] as $rfid) {
                $log = activity(LogType::PACKING)
                    ->causedBy(auth()->user())
                    ->withProperties(['rfid' => $rfid, 'rs_id' => $input['rsId'], 'code' => $code]);
                if ($subjects->has($rfid)) {
                    $log->performedOn($subjects->get($rfid));
                }
                $log->log("Packing RFID {$rfid} ke RS {$input['rsId']} ({$code})");
            }
        } catch (\Throwable $e) {
        }
    }

    private function buildPackingReport(array $input, string $code, string $date, string $userName): array
    {
        $details = DetailLinen::with(['hasJenis', 'hasRs', 'hasRuangan'])->whereIn('detail_rfid', $input['rfids'])->get();
        $grouped = $details->groupBy(fn ($item) => $item->detail_id_jenis.'#'.$item->detail_id_ruangan);

        $report = [];
        $no = 1;
        foreach ($grouped as $items) {
            $first = $items->first();
            $report[] = [
                'id' => $no,
                'code' => $code,
                'tgl' => Carbon::parse($date)->format('d/M/Y'),
                'rs' => $first->hasRs?->rs_nama ?? Rs::find($input['rsId'])?->rs_nama ?? '',
                'nama' => $first->hasJenis?->jenis_nama ?? '',
                'lokasi' => $first->hasRuangan?->ruangan_nama ?? Ruangan::find($input['ruanganId'])?->ruangan_nama ?? '',
                'status' => $input['status'],
                'user' => $userName,
                'total' => $items->count(),
            ];
            $no++;
        }

        if (empty($report)) {
            $report[] = [
                'id' => 1,
                'code' => $code,
                'tgl' => Carbon::parse($date)->format('d/M/Y'),
                'rs' => Rs::find($input['rsId'])?->rs_nama ?? '',
                'nama' => '-',
                'lokasi' => Ruangan::find($input['ruanganId'])?->ruangan_nama ?? '',
                'status' => $input['status'],
                'user' => $userName,
                'total' => count($input['rfids']),
            ];
        }

        return $report;
    }

    // =========================================================================
    // 2) DELIVERY — PACKING → BERSIH (hapus outstanding, update detail, cetak+bersih)
    // =========================================================================

    public function delivery(Request $request)
    {
        if ($err = $this->validateDelivery($request)) {
            return $err;
        }

        $input = $this->normalizeDelivery($request);

        if (! empty($input['rfids'])) {
            if ($err = $this->assertDeliveryRfids($input)) {
                return $err;
            }
        } elseif ($err = $this->assertPackingExists($input)) {
            return $err;
        }

        return $this->executeDelivery($input);
    }

    /**
     * Bila desktop mengirim rfid[] hasil scan, tiap RFID wajib sedang
     * PACKING untuk RS ini (+ status cocok) — cegah kasus "packing Kuningan,
     * delivery Cakung" lolos diam-diam. Tanpa rfid[] = perilaku lama
     * (seluruh packing RS ini) agar desktop lama tetap kompatibel.
     */
    private function assertDeliveryRfids(array $input)
    {
        if (empty($input['rfids'])) {
            return null;
        }
        $rows = Outstanding::whereIn('outstanding_rfid', $input['rfids'])
            ->where('outstanding_status_proses', 'PACKING')
            ->where('outstanding_status_transaksi', $input['status'])
            ->get()->keyBy('outstanding_rfid');
        $bad = [];
        $unknown = [];
        foreach ($input['rfids'] as $rfid) {
            $row = $rows->get($rfid);
            if (! $row) {
                $unknown[] = $rfid;

                continue;
            }
            if ((int) $row->outstanding_rs_scan !== $input['rsId']) {
                $rsName = Rs::find($row->outstanding_rs_scan)?->rs_nama ?? 'rs#'.$row->outstanding_rs_scan;
                $bad[] = $rfid.' (packing untuk '.$rsName.')';
            } elseif ($input['ruanganId'] !== null && $row->outstanding_id_ruangan !== null
                && (int) $row->outstanding_id_ruangan !== $input['ruanganId']) {
                $ruanganName = Ruangan::find($row->outstanding_id_ruangan)?->ruangan_nama ?? 'ruangan#'.$row->outstanding_id_ruangan;
                $bad[] = $rfid.' (packing untuk '.$ruanganName.')';
            }
        }
        // RFID tidak ketemu di PACKING status ini: cari tahu kondisi
        // sebenarnya supaya pesan langsung tunjuk solusinya (mis. packing
        // REGISTER tapi DO pakai Bersih, atau sudah ter-delivery).
        if ($unknown !== []) {
            $actual = Outstanding::whereIn('outstanding_rfid', $unknown)->get()->keyBy('outstanding_rfid');
            foreach ($unknown as $rfid) {
                $row = $actual->get($rfid);
                if (! $row) {
                    $done = DB::table('bersih')->where('bersih_rfid', $rfid)->whereNotNull('bersih_delivery')->orderByDesc('bersih_id')->first();
                    $bad[] = $done
                        ? $rfid.' (sudah delivery '.$done->bersih_delivery.')'
                        : $rfid.' (tidak/belum packing)';
                } else {
                    $bad[] = $rfid.' (packing '.$row->outstanding_status_transaksi.'/'.$row->outstanding_status_proses.' — DO pakai status '.$row->outstanding_status_transaksi.')';
                }
            }
        }
        if ($bad !== []) {
            return Notes::validation('RFID tidak sesuai packing RS ini: '.implode(', ', $bad), ['rfid' => $bad]);
        }

        return null;
    }

    private function validateDelivery(Request $request)
    {
        $v = Validator::make($request->all(), [
            'rs_id' => 'required|integer|exists:rs,rs_id',
            'ruangan_id' => 'nullable|integer|exists:ruangan,ruangan_id',
            'status_transaksi' => 'required|string',
            'rfid' => 'nullable|array',
            'rfid.*' => 'string',
        ], [
            'rs_id.required' => 'RS wajib dipilih.',
            'status_transaksi.required' => 'Status transaksi wajib diisi.',
        ]);
        if ($v->fails()) {
            User::ensureRsAccess((int) $request->input('rs_id'));

            return Notes::validation($v->errors()->first(), $v->errors()->toArray());
        }

        return null;
    }

    private function normalizeDelivery(Request $request): array
    {
        $status = $request->input('status_transaksi');
        if ($status === TransactionType::BERSIH) {
            $status = TransactionType::KOTOR;
        }

        return [
            'rsId' => (int) $request->input('rs_id'),
            'ruanganId' => $request->filled('ruangan_id') ? (int) $request->input('ruangan_id') : null,
            'status' => $status,
            'rfids' => collect($request->input('rfid'))->filter()->unique()->values()->all(),
        ];
    }

    private function assertPackingExists(array $input)
    {
        $count = $this->packingQuery($input)->count();
        if ($count == 0) {
            // Sebutkan status packing yang sebenarnya ada supaya user tahu
            // harus DO pakai status apa (mis. packing REGISTER, DO Bersih).
            $other = Outstanding::where('outstanding_rs_scan', $input['rsId'])
                ->where('outstanding_status_proses', 'PACKING')
                ->distinct()->pluck('outstanding_status_transaksi')->all();
            $hint = $other !== []
                ? ' (ada packing status: '.implode(', ', $other).' — DO pakai status itu)'
                : '';
            $msg = 'RFID belum ada yang di packing untuk status '.$input['status'].'!'.$hint;

            return Notes::validation($msg, ['rfid' => [$msg]]);
        }

        return null;
    }

    private function executeDelivery(array $input)
    {
        DB::beginTransaction();
        try {
            $code = $this->generateDeliveryCode($input);
            [$date, $reportDate] = $this->calculateReportDate();
            $rfids = $this->collectPackingRfids($input);

            $this->updateDetailRuangan($input, $rfids);
            $this->updateDetailsToBersih($input, $rfids, $date, $reportDate);
            $this->insertCetakDelivery($input, $code, $rfids);
            $this->updateBersihRows($input, $code, $rfids, $date, $reportDate);
            $this->deleteOutstanding($rfids);
            $this->updatePending($input, $rfids, $code, $reportDate);
            $this->logDelivery($input, $code, $rfids);

            $report = $this->buildDeliveryReport($input, $code, $rfids, $reportDate);

            DB::commit();
            DashboardCache::flush();

            return Notes::data($report);
        } catch (\Throwable $th) {
            DB::rollBack();

            // Sama seperti packing: konflik konkurensi (deadlock 1213 / lock
            // timeout 1205 / record changed 1020 di outstanding/detail_linen/
            // bersih) berarti batch delivery ini kalah dari device lain yang
            // men-DO tag yang sama lebih dulu. Digagalkan saja, langsung
            // di-return — tanpa retry, tanpa report() ERROR, tanpa lock yang
            // membuat request menunggu (terasa hang di desktop).
            if ($th instanceof QueryException && self::isConcurrencyLoser($th)) {
                Log::warning('Delivery konflik konkurensi, batch digagalkan (sudah diproses device lain): '.count($input['rfids']).' RFID diminta, rs='.$input['rsId']);

                return Notes::error('Delivery sudah diproses di perangkat lain — coba lagi.');
            }

            report($th);

            return Notes::error(config('app.debug') ? $th->getMessage() : 'Terjadi kesalahan pada server.');
        }
    }

    private function generateDeliveryCode(array $input): string
    {
        $codeRs = Rs::find($input['rsId'])?->rs_code ?? 'RS';
        $prefix = match ($input['status']) {
            TransactionType::REJECT, TransactionType::RETUR => env('CODE_DELIVERY_RETUR', 'RJK'),
            TransactionType::REWASH => env('CODE_DELIVERY_REWASH', 'RWS'),
            default => env('CODE_DELIVERY_BERSIH', 'BSH'),
        };

        return generateDeliveryCode($codeRs, $prefix);
    }

    private function calculateReportDate(): array
    {
        $date = now();
        $start = Carbon::createFromFormat('Y-m-d H:i', date('Y-m-d').' 08:00');
        $end = Carbon::createFromFormat('Y-m-d H:i:s', date('Y-m-d').' 23:59:59');
        $reportDate = Carbon::now()->between($start, $end) ? Carbon::now()->addDay(1) : Carbon::now();

        return [$date, $reportDate];
    }

    // allow CarbonImmutable (now() di Laravel 13 bisa CarbonImmutable)

    /**
     * Query packing milik RS+status ini. Bila ruangan dikirim (desktop free
     * wajib kirim) dan tanpa rfid[] eksplisit, DO hanya mencakup packing
     * ruangan tersebut. Tanpa ruangan = perilaku lama (seluruh RS+status)
     * agar desktop dedicated lama tetap kompatibel.
     */
    private function packingQuery(array $input)
    {
        $query = Outstanding::where('outstanding_rs_scan', $input['rsId'])
            ->where('outstanding_status_proses', 'PACKING')
            ->where('outstanding_status_transaksi', $input['status']);
        if (! empty($input['rfids'])) {
            $query->whereIn('outstanding_rfid', $input['rfids']);
        } elseif ($input['ruanganId'] !== null) {
            $query->where('outstanding_id_ruangan', $input['ruanganId']);
        }

        return $query;
    }

    private function collectPackingRfids(array $input): array
    {
        return $this->packingQuery($input)->pluck('outstanding_rfid')->all();
    }

    private function updateDetailRuangan(array $input, array $rfids): void
    {
        $query = $this->packingQuery($input);
        $grouped = $query->get()->groupBy('outstanding_id_ruangan');
        foreach ($grouped as $locId => $items) {
            DetailLinen::whereIn('detail_rfid', $items->pluck('outstanding_rfid')->all())->update(['detail_id_ruangan' => $locId]);
        }
    }

    private function updateDetailsToBersih(array $input, array $rfids, $date, $reportDate): void
    {
        $update = [
            'detail_id_rs' => $input['rsId'],
            'detail_status_linen' => TransactionType::BERSIH,
            'detail_updated_at' => $date->format('Y-m-d H:i:s'),
            'detail_report' => $reportDate->format('Y-m-d'),
            'detail_updated_by' => auth()->id(),
        ];
        $norm = strtoupper((string) $input['status']);
        if ($norm === TransactionType::REWASH) {
            $update['detail_total_rewash'] = DB::raw('COALESCE(detail_total_rewash, 0) + 1');
        } elseif ($norm === TransactionType::REJECT || $norm === 'RETUR') {
            $update['detail_total_reject'] = DB::raw('COALESCE(detail_total_reject, 0) + 1');
        } else {
            $update['detail_total_bersih'] = DB::raw('COALESCE(detail_total_bersih, 0) + 1');
        }
        DetailLinen::whereIn('detail_rfid', $rfids)->update($update);
    }

    private function insertCetakDelivery(array $input, string $code, array $rfids): void
    {
        DB::table('cetak')->insert([
            'cetak_code' => $code,
            'cetak_date' => date('Y-m-d'),
            'cetak_user' => auth()->user()->name ?? null,
            'cetak_id_rs' => $input['rsId'],
            'cetak_id_ruangan' => null,
            'cetak_type' => 2,
            'cetak_barcode' => null,
            'cetak_delivery' => $code,
        ]);
    }

    private function updateBersihRows(array $input, string $code, array $rfids, $date, $reportDate): void
    {
        DB::table('bersih')
            ->where('bersih_id_rs', $input['rsId'])
            ->where('bersih_status', $this->bersihStatus($input['status']))
            ->whereNull('bersih_delivery')
            ->whereIn('bersih_rfid', $rfids)
            ->update([
                'bersih_delivery' => strtoupper($code),
                'bersih_report' => $reportDate->format('Y-m-d'),
                'bersih_updated_at' => $date->format('Y-m-d H:i:s'),
                'bersih_updated_by' => auth()->id(),
            ]);
    }

    private function deleteOutstanding(array $rfids): void
    {
        Outstanding::whereIn('outstanding_rfid', $rfids)->delete();
    }

    private function updatePending(array $input, array $rfids, string $code, $reportDate): void
    {
        try {
            if (Schema::hasTable('pending')) {
                DB::table('pending')->where('pending_transaksi', '!=', TransactionType::BERSIH)->whereIn('pending_rfid', $rfids)->update([
                    'pending_bersih_by' => auth()->id(),
                    'pending_bersih_at' => $reportDate->format('Y-m-d H:i:s'),
                    'pending_updated_at' => $reportDate->format('Y-m-d H:i:s'),
                    'pending_delivery' => $code,
                ]);
            }
        } catch (\Throwable $e) {
        }
    }

    private function logDelivery(array $input, string $code, array $rfids): void
    {
        // ponytail: 1 log per RFID (subject = DetailLinen) agar terlacak
        // di filter RFID activity-log, bukan 1 log batch.
        try {
            $subjects = DetailLinen::whereIn('detail_rfid', $rfids)->get()->keyBy('detail_rfid');
            foreach ($rfids as $rfid) {
                $log = activity(LogType::DELIVERY)
                    ->causedBy(auth()->user())
                    ->withProperties(['rfid' => $rfid, 'rs_id' => $input['rsId'], 'code' => $code]);
                if ($subjects->has($rfid)) {
                    $log->performedOn($subjects->get($rfid));
                }
                $log->log("Delivery {$code} RFID {$rfid}");
            }
        } catch (\Throwable $e) {
        }
    }

    private function buildDeliveryReport(array $input, string $code, array $rfids, $reportDate): array
    {
        $details = DetailLinen::with(['hasJenis', 'hasRs', 'hasRuangan'])->whereIn('detail_rfid', $rfids)->get();
        $grouped = $details->groupBy(fn ($item) => $item->detail_id_jenis.'#'.$item->detail_id_ruangan);

        $report = [];
        $no = 1;
        foreach ($grouped as $items) {
            $first = $items->first();
            $report[] = [
                'id' => $no,
                'code' => $code,
                'tgl' => $reportDate->format('d/M/Y'),
                'rs' => $first->hasRs?->rs_nama ?? Rs::find($input['rsId'])?->rs_nama ?? '',
                'nama' => $first->hasJenis?->jenis_nama ?? '',
                'lokasi' => $first->hasRuangan?->ruangan_nama ?? '',
                'status' => TransactionType::BERSIH,
                'user' => auth()->user()->name ?? '',
                'total' => $items->count(),
            ];
            $no++;
        }

        if (empty($report)) {
            $report[] = [
                'id' => 1,
                'code' => $code,
                'tgl' => $reportDate->format('d/M/Y'),
                'rs' => Rs::find($input['rsId'])?->rs_nama ?? '',
                'nama' => '-',
                'lokasi' => '',
                'status' => TransactionType::BERSIH,
                'user' => auth()->user()->name ?? '',
                'total' => count($rfids),
            ];
        }

        return $report;
    }

    // =========================================================================
    // 3) LIST & PRINT — riwayat cetak & reprint
    // =========================================================================

    public function listPacking($rsid)
    {
        $data = DB::table('cetak')->select(['cetak_code'])->where('cetak_id_rs', $rsid)->where('cetak_type', 1)->where('cetak_date', '>=', now()->subDays(30)->format('Y-m-d'))->orderBy('cetak_id', 'desc')->get();

        return Notes::data($data);
    }

    public function listDelivery($rsid)
    {
        $q = DB::table('cetak')->select(['cetak_code'])->where('cetak_id_rs', $rsid)->where('cetak_type', 2)->where('cetak_date', '>=', now()->subDays(30)->format('Y-m-d'))->orderBy('cetak_id', 'desc');
        if (request()->get('tgl')) {
            $q->where('cetak_date', '=', request()->get('tgl'));
        }

        return Notes::data($q->get());
    }

    public function printPacking($code)
    {
        return Notes::data($this->printReport($code, 'bersih_barcode'));
    }

    public function printDelivery($code)
    {
        return Notes::data($this->printReport($code, 'bersih_delivery'));
    }

    /**
     * Baris laporan cetak/reprint — kontrak legacy DeliveryController yang dipakai
     * RDLC desktop (PackingDAO/DeliveryDAO): satu baris per grup jenis#ruangan dengan
     * {id, code, tgl, rs, nama, lokasi, status, user, total} — bukan model DetailLinen
     * mentah (form field di report tidak akan terisi).
     */
    private function printReport(string $code, string $column): array
    {
        $rows = DB::table('bersih')
            ->join('detail_linen', 'detail_linen.detail_rfid', '=', 'bersih.bersih_rfid')
            ->leftJoin('jenis_linen', 'jenis_linen.jenis_id', '=', 'detail_linen.detail_id_jenis')
            ->leftJoin('rs', 'rs.rs_id', '=', 'bersih.bersih_id_rs')
            ->leftJoin('ruangan', 'ruangan.ruangan_id', '=', 'bersih.bersih_id_ruangan')
            ->where('bersih.'.$column, $code)
            ->get([
                'bersih.bersih_status',
                'bersih.bersih_id_ruangan',
                'detail_linen.detail_id_jenis',
                'jenis_linen.jenis_nama',
                'rs.rs_nama',
                'ruangan.ruangan_nama',
            ]);

        $cetak = DB::table('cetak')->where('cetak_code', $code)->first();
        $tanggal = $cetak?->cetak_date ? Carbon::parse($cetak->cetak_date)->format('d/M/Y') : null;
        $userName = auth()->user()->name ?? null;

        $report = [];
        $no = 1;
        foreach ($rows->groupBy(fn ($row) => $row->detail_id_jenis.'#'.$row->bersih_id_ruangan) as $items) {
            $first = $items->first();
            $report[] = [
                'id' => $no,
                'code' => $code,
                'tgl' => $tanggal,
                'rs' => $first->rs_nama ?? '',
                'nama' => $first->jenis_nama ?? '',
                'lokasi' => $first->ruangan_nama ?? '',
                'status' => $first->bersih_status,
                'user' => $userName,
                'total' => $items->count(),
            ];
            $no++;
        }

        return $report;
    }

    // =========================================================================
    // 4) TOTALS — dashboard counters
    // =========================================================================

    public function totalDelivery($rsid, $status)
    {
        if ($status === TransactionType::BERSIH) {
            $status = TransactionType::KOTOR;
        }
        $count = Outstanding::where('outstanding_rs_scan', $rsid)->where('outstanding_status_proses', 'PACKING')->where('outstanding_status_transaksi', $status)->count();

        return Notes::data(['total' => $count, 'view_total' => $count]);
    }

    public function totalSisaDelivery($rsid, $ruangan, $status)
    {
        if (strtoupper((string) $status) === TransactionType::BERSIH) {
            $status = TransactionType::KOTOR;
        }
        $q = Outstanding::where('outstanding_rs_scan', $rsid)
            ->where('outstanding_status_proses', 'PACKING')
            ->where('outstanding_status_transaksi', $status);
        if ($ruangan && (int) $ruangan !== 0) {
            $q->where('outstanding_id_ruangan', $ruangan);
        }
        $count = $q->count();

        return Notes::data(['total' => $count, 'view_total' => $count, 'view_rs_id' => (int) $rsid, 'view_ruangan_id' => (int) $ruangan, 'view_status' => $status]);
    }

    /**
     * Total linen yang sudah di-packing untuk RS ini dan siap di-DO,
     * dari baris bersih terbuka: bersih_barcode terisi (sudah packing)
     * DAN bersih_delivery masih kosong (belum di-DO). SEMUA tanggal —
     * tanpa filter bersih_created_at. Filter RS + status (opsional):
     * GET total/packing/{rsid}/{status?} — status boleh juga lewat
     * query ?status=. Tanpa status = semua status (perilaku lama,
     * kompatibel desktop lama). Ruangan tidak berpengaruh.
     *
     * Nilai status mengikuti dropdown desktop (BERSIH/REJECT/REWASH/
     * REGISTER) yang sama dengan bersih_status hasil packing
     * (bersihStatus(): KOTOR→BERSIH, REJECT→REJECT, dst). Alias yang
     * diterima: KOTOR→BERSIH, RETUR→REJECT.
     *
     * Angka ini hanya sama dengan laporan packing (outstanding
     * PACKING) bila tidak ada baris bersih yatim: baris bersih terbuka
     * yang RFID-nya sudah tidak ada di outstanding PACKING RS ini
     * (outstanding balik ke SCAN/GUDANG, mis. RFID ter-scan kotor saat
     * masih packing). Baris yatim seperti itu dibersihkan dari data
     * (backup per RS: bersih_backup_hapus_20261223_rs{81,83,84,85})
     * dan dicegah lewat Hapus Packing (HapusPackingController
     * menghapus baris bersih terbuka + outstanding kembali ke GUDANG).
     */
    public function totalPacking($rsid, $status = null)
    {
        $status = $status ?? request('status');
        $bersihStatus = null;
        if (is_string($status) && trim($status) !== '') {
            $bersihStatus = match (strtoupper(trim($status))) {
                'KOTOR' => 'BERSIH',
                'RETUR' => 'REJECT',
                default => strtoupper(trim($status)),
            };
        }

        $count = DB::table('bersih')
            ->where('bersih_id_rs', $rsid)
            ->whereNotNull('bersih_barcode')
            ->where('bersih_barcode', '!=', '')
            ->where(function ($q) {
                $q->whereNull('bersih_delivery')->orWhere('bersih_delivery', '');
            })
            ->when($bersihStatus !== null, fn ($q) => $q->where('bersih_status', $bersihStatus))
            ->count();

        return Notes::data(['total' => $count, 'view_total' => $count, 'view_rs_id' => (int) $rsid, 'view_status' => $bersihStatus]);
    }

    public function totalOutstanding($rsid, $ruangan, $jenis, $transaksi)
    {
        if ($transaksi === TransactionType::BERSIH) {
            $transaksi = TransactionType::KOTOR;
        }
        $q = Outstanding::query()->where('outstanding_rs_scan', $rsid)->where('outstanding_id_ruangan', $ruangan)->where('outstanding_status_transaksi', $transaksi)->where('outstanding_status_proses', '!=', 'PACKING');
        if ($jenis && $jenis != 0) {
            $rfids = DetailLinen::where('detail_id_jenis', $jenis)->pluck('detail_rfid')->all();
            $q->whereIn('outstanding_rfid', $rfids);
        }
        $count = $q->count();

        return Notes::data(['view_total' => $count, 'view_rs_id' => $rsid, 'view_jenis_id' => $jenis, 'view_ruangan_id' => $ruangan, 'view_status' => $transaksi]);
    }

    public function totalBersih($rsid, $ruangan, $jenis, $transaksi)
    {
        $q = DetailLinen::query()->where('detail_id_rs', $rsid)->where('detail_id_ruangan', $ruangan)->where('detail_status_linen', TransactionType::BERSIH);
        if ($jenis && $jenis != 0) {
            $q->where('detail_id_jenis', $jenis);
        }
        $count = $q->count();

        // Kontrak legacy: 5 key, bukan hanya view_total.
        return Notes::data([
            'view_jenis_id' => (int) $jenis,
            'view_ruangan_id' => (int) $ruangan,
            'view_rs_id' => (int) $rsid,
            'view_total' => $count,
            'view_status' => $transaksi,
        ]);
    }

    /**
     * True bila exception adalah konflik konkurensi yang membuat transaksi
     * ini kalah dari transaksi lain: deadlock (SQLSTATE 40001 / driver 1213),
     * lock wait timeout (1205), atau record changed since last read
     * (SQLSTATE HY000 / 1020 — snapshot REPEATABLE READ basi karena baris
     * outstanding/detail_linen/bersih berubah oleh transaksi lain). Bukan
     * error sistem — perlakuan: gagalkan request ini saja, langsung return,
     * jangan retry, jangan menunggu lock.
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
}
