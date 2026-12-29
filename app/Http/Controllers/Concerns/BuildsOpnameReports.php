<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Opname;
use App\Models\OpnameDetail;
use App\Models\User;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Data + share standar untuk semua Report Opname.
 *
 * Filter: opname_id (wajib). Export Excel = print view + header attachment.
 */
trait BuildsOpnameReports
{
    protected function reportShare(array $data = []): array
    {
        return array_merge([
            'opnameOptions' => Opname::with('hasRs')
                ->orderByDesc('opname_id')
                ->get()
                ->mapWithKeys(function (Opname $o) {
                    $label = sprintf('#%s %s', $o->opname_id, $o->opname_nama ?: 'Opname');
                    if ($o->hasRs?->rs_nama) {
                        $label .= ' — '.$o->hasRs->rs_nama;
                    }

                    return [$o->opname_id => $label];
                }),
            'rsOptions' => User::rsOptions(),
        ], $data);
    }

    protected function reportOpname(Request $request): Opname
    {
        $request->validate(['opname_id' => 'required|integer|exists:opname,opname_id']);

        return Opname::with('hasRs')->findOrFail((int) $request->input('opname_id'));
    }

    protected function reportDetails(Opname $opname, ?Closure $constraint = null)
    {
        // Eager-load hanya relasi yang benar-benar ditampilkan report
        // per-baris (Detail/Hilang); hasBahan tidak dipakai view mana pun.
        // $constraint mendorong filter (mis. hilang) ke SQL, bukan filter
        // Collection sesudah semua baris terhidrasi.
        $query = OpnameDetail::query()
            ->with([
                'hasView.hasJenis',
                'hasView.hasRuangan',
                'hasView.hasRs',
            ])
            ->where('opname_detail_id_opname', $opname->opname_id)
            ->orderBy('opname_detail_rfid');

        if ($constraint !== null) {
            $query->where($constraint);
        }

        return $query->get();
    }

    /**
     * Agregat Summary per tanggal waktu: satu baris per DATE(waktu)
     * (termasuk grup waktu NULL) — view hanya butuh hitungan ini,
     * bukan seluruh baris opname_detail.
     *
     * @return array{days: Collection, register: int, subTembak: int, subHilangRs: int, subHilangWh: int, grandTotal: int}
     */
    protected function reportSummaryAggregate(Opname $opname): array
    {
        $rows = DB::table('opname_detail')
            ->where('opname_detail_id_opname', (int) $opname->opname_id)
            ->selectRaw(
                "DATE(opname_detail_waktu) as tgl,
                SUM(opname_detail_transaksi IS NOT NULL) as register,
                SUM(opname_detail_ketemu = 1 AND opname_detail_transaksi IS NOT NULL AND opname_detail_transaksi <> '' AND opname_detail_transaksi <> '0') as tembak,
                SUM(opname_detail_ketemu = 0 AND opname_detail_transaksi = 'BERSIH') as hilang_rs,
                SUM(opname_detail_ketemu = 0 AND (opname_detail_transaksi IS NULL OR opname_detail_transaksi <> 'BERSIH')) as hilang_wh"
            )
            ->groupByRaw('DATE(opname_detail_waktu)')
            ->orderByRaw('DATE(opname_detail_waktu) asc')
            ->get()
            ->map(function ($r) {
                return (object) [
                    'label' => $r->tgl ? Carbon::parse($r->tgl)->format('d/m/Y') : null,
                    'tembak' => (int) $r->tembak,
                    'register' => (int) $r->register,
                    'hilangRs' => (int) $r->hilang_rs,
                    'hilangWh' => (int) $r->hilang_wh,
                ];
            });

        return [
            'days' => $rows,
            'register' => (int) $rows->sum('register'),
            'subTembak' => (int) $rows->sum('tembak'),
            'subHilangRs' => (int) $rows->sum('hilangRs'),
            'subHilangWh' => (int) $rows->sum('hilangWh'),
            'grandTotal' => (int) $rows->sum(fn ($r) => $r->tembak + $r->hilangRs + $r->hilangWh),
        ];
    }

    /**
     * Summary per jenis tanpa kolom tanggal: baris & Stock Awal sama
     * seperti Rekap Opname (`reportRekapMatrix` — snapshot parstock saat
     * capture, fallback parstock live), tetapi SO-nya dijumlahkan semua
     * tanggal menjadi Total Ketemu (`opname_detail_ketemu = 1`, termasuk
     * yang tanpa waktu). Total Ketemu menghitung RFID unik
     * (`COUNT(DISTINCT rfid)`): RFID yang terscan di tanggal 1 lalu
     * terscan lagi di tanggal 2 tetap terhitung 1, tidak terhitung dua
     * kali seperti menjumlahkan kolom SO harian Rekap. Selisih per jenis
     * = Total Ketemu - Stock Awal; '-' bila Stock Awal belum diset.
     *
     * @return array{linens: array<int,string>, saParstock: array<int,?int>, ketemu: array<int,int>, hasSa: bool, totalSa: int, totalKetemu: int, totalSelisih: ?int}
     */
    protected function reportSummaryByJenis(Opname $opname): array
    {
        $matrix = $this->reportRekapMatrix($opname);
        $linens = $matrix['linens'];
        $saParstock = $matrix['saParstock'];

        $ketemu = DB::table('opname_detail')
            ->leftJoin('detail_linen', 'detail_linen.detail_rfid', '=', 'opname_detail.opname_detail_rfid')
            ->where('opname_detail.opname_detail_id_opname', (int) $opname->opname_id)
            ->where('opname_detail_ketemu', 1)
            ->select(
                DB::raw('COALESCE(detail_linen.detail_id_jenis, 0) as jenis_id'),
                DB::raw('COUNT(DISTINCT opname_detail.opname_detail_rfid) as total'),
            )
            ->groupBy(DB::raw('COALESCE(detail_linen.detail_id_jenis, 0)'))
            ->get()
            ->mapWithKeys(fn ($p) => [(int) $p->jenis_id => (int) $p->total])
            ->all();

        // Jenis dari hasil ketemu yang belum ada di matriks (RFID yatim
        // dsb.) tetap tampil sebagai barisnya sendiri.
        foreach (array_keys($ketemu) as $jenisId) {
            if (! isset($linens[$jenisId])) {
                $linens[$jenisId] = $jenisId === 0
                    ? 'Belum teregister'
                    : (DB::table('jenis_linen')->where('jenis_id', $jenisId)->value('jenis_nama') ?? 'Belum teregister');
                $saParstock[$jenisId] ??= null;
            }
        }
        asort($linens);

        $totalSa = 0;
        $hasSa = false;
        $totalKetemu = 0;
        $totalSelisih = 0;
        $hasSelisih = false;
        foreach (array_keys($linens) as $jenisId) {
            $ketemu[$jenisId] ??= 0;
            $saParstock[$jenisId] ??= null;
            $totalKetemu += $ketemu[$jenisId];
            if ($saParstock[$jenisId] !== null) {
                $hasSa = true;
                $totalSa += $saParstock[$jenisId];
                $totalSelisih += $ketemu[$jenisId] - $saParstock[$jenisId];
                $hasSelisih = true;
            }
        }

        return [
            'linens' => $linens,
            'saParstock' => $saParstock,
            'ketemu' => $ketemu,
            'hasSa' => $hasSa,
            'totalSa' => $totalSa,
            'totalKetemu' => $totalKetemu,
            'totalSelisih' => $hasSelisih ? $totalSelisih : null,
        ];
    }

    /**
     * Matriks rekap harian: baris = jenis, kolom = tanggal dalam periode
     * opname (`opname_mulai`..`opname_selesai`, pola Report Opname Mutasi).
     *
     * - Stock Awal = snapshot parstock saat capture (`opname_stock_awal`),
     *   tampil sekali per jenis — perubahan `rs_dan_jenis` sesudah capture
     *   tidak mengubah report ini. Opname lama tanpa snapshot jatuh ke
     *   parstock live `rs_dan_jenis`. NULL bila belum diset; baris tetap
     *   tampil walau tak ada detail capture (pola Report Summary/Dropstock).
     * - SO per tanggal = yang ketemu (`opname_detail_ketemu = 1`) pada
     *   tanggal itu saja (`opname_detail_waktu` bertanggal kolom tsb) —
     *   per hari, TIDAK kumulatif: ketemu di tanggal 28 tidak terbawa ke
     *   kolom 29/30. Ketemu tanpa waktu / di luar periode tidak masuk
     *   kolom mana pun, jadi tanggal tanpa ketemu bernilai 0 (view
     *   menampilkannya kosong).
     * - Selisih per tanggal = SO - Stock Awal tanggal itu (di view);
     *   kosong bila tidak ada ketemu pada tanggal itu.
     *
     * @return array{dates: string[], linens: array<int,string>, saParstock: array<int,?int>, so: array<int,array<string,int>>}
     */
    protected function reportRekapMatrix(?Opname $opname = null, ?int $jenisId = null): array
    {
        $linens = [];
        $saParstock = [];
        $soPerDay = [];
        $dates = [];

        if ($opname !== null && ! empty($opname->opname_mulai)) {
            $mulai = Carbon::parse($opname->opname_mulai)->startOfDay();
            $selesai = ! empty($opname->opname_selesai)
                ? Carbon::parse($opname->opname_selesai)->startOfDay()
                : $mulai->copy();
            if ($selesai->lt($mulai)) {
                $selesai = $mulai->copy();
            }
            for ($hari = $mulai->copy(); $hari->lte($selesai); $hari->addDay()) {
                $dates[] = $hari->format('Y-m-d');
            }
        }

        $hasSnapshot = false;
        // DB yang belum migrate (belum ada tabel snapshot) -> fallback
        // parstock live di bawah, bukan error 500.
        if ($opname !== null && Schema::hasTable('opname_stock_awal')) {
            $snapshot = DB::table('opname_stock_awal')
                ->join('jenis_linen', 'jenis_linen.jenis_id', '=', 'opname_stock_awal.opname_stock_awal_id_jenis')
                ->where('opname_stock_awal.opname_stock_awal_id_opname', (int) $opname->opname_id)
                ->select('opname_stock_awal.opname_stock_awal_id_jenis as jenis_id', 'opname_stock_awal.opname_stock_awal_parstock as parstock', 'jenis_linen.jenis_nama')
                ->get();

            $hasSnapshot = $snapshot->isNotEmpty();
            if ($hasSnapshot) {
                $snapshot->each(function ($p) use (&$linens, &$saParstock, $jenisId) {
                    $id = (int) $p->jenis_id;
                    if ($jenisId !== null && $id !== $jenisId) {
                        return;
                    }
                    $linens[$id] = $p->jenis_nama;
                    $saParstock[$id] = $p->parstock === null ? null : (int) $p->parstock;
                });
            }
        }

        if (! $hasSnapshot && $opname !== null && ! empty($opname->opname_id_rs)) {
            DB::table('rs_dan_jenis')
                ->join('jenis_linen', 'jenis_linen.jenis_id', '=', 'rs_dan_jenis.jenis_id')
                ->where('rs_dan_jenis.rs_id', (int) $opname->opname_id_rs)
                ->when($jenisId !== null, fn ($q) => $q->where('rs_dan_jenis.jenis_id', $jenisId))
                ->select('rs_dan_jenis.jenis_id', 'rs_dan_jenis.parstock', 'jenis_linen.jenis_nama')
                ->orderBy('jenis_linen.jenis_nama')
                ->get()
                ->each(function ($p) use (&$linens, &$saParstock) {
                    $id = (int) $p->jenis_id;
                    $linens[$id] = $p->jenis_nama;
                    $saParstock[$id] = $p->parstock === null ? null : (int) $p->parstock;
                });
        }

        // Agregasi di DB, bukan ->get() semua baris opname_detail: opname
        // besar = puluhan ribu RFID x relasi -> memory_limit jebol (fatal
        // 128M di produksi). Hasil agregasi hanya per jenis x tanggal.
        if ($opname !== null) {
            $base = fn () => DB::table('opname_detail')
                ->leftJoin('detail_linen', 'detail_linen.detail_rfid', '=', 'opname_detail.opname_detail_rfid')
                ->where('opname_detail.opname_detail_id_opname', (int) $opname->opname_id)
                ->when($jenisId !== null, fn ($q) => $q->where('detail_linen.detail_id_jenis', $jenisId));

            // Jenis yang muncul di capture (termasuk tidak ketemu) agar
            // barisnya tampil walau tak ada di snapshot/pivot.
            // RFID yatim (tanpa detail_linen) -> jenis 0 'Belum teregister'.
            $base()
                ->leftJoin('jenis_linen', 'jenis_linen.jenis_id', '=', 'detail_linen.detail_id_jenis')
                ->select('detail_linen.detail_id_jenis as jenis_id', 'jenis_linen.jenis_nama')
                ->groupBy('detail_linen.detail_id_jenis', 'jenis_linen.jenis_nama')
                ->get()
                ->each(function ($p) use (&$linens, &$saParstock) {
                    $id = (int) ($p->jenis_id ?? 0);
                    $linens[$id] = $p->jenis_nama ?? 'Belum teregister';
                    $saParstock[$id] ??= null;
                });

            // SO per tanggal: ketemu=1 saja, dikelompokkan DATE(waktu).
            $base()
                ->where('opname_detail_ketemu', 1)
                ->whereNotNull('opname_detail.opname_detail_waktu')
                ->select(
                    DB::raw('COALESCE(detail_linen.detail_id_jenis, 0) as jenis_id'),
                    DB::raw('DATE(opname_detail.opname_detail_waktu) as tgl'),
                    DB::raw('COUNT(*) as total'),
                )
                ->groupBy(DB::raw('COALESCE(detail_linen.detail_id_jenis, 0)'), DB::raw('DATE(opname_detail.opname_detail_waktu)'))
                ->get()
                ->each(function ($p) use (&$soPerDay) {
                    $soPerDay[(int) $p->jenis_id][(string) $p->tgl] = (int) $p->total;
                });
        }

        asort($linens);

        foreach (array_keys($linens) as $id) {
            $saParstock[$id] ??= null;
        }

        // SO per tanggal saja (non-kumulatif): hanya ketemu yang
        // bertanggal tepat pada kolom itu; tanggal lain 0.
        $so = [];
        foreach (array_keys($linens) as $jenisId) {
            $perDay = $soPerDay[$jenisId] ?? [];
            foreach ($dates as $date) {
                $so[$jenisId][$date] = $perDay[$date] ?? 0;
            }
        }

        return [
            'dates' => $dates,
            'linens' => $linens,
            'saParstock' => $saParstock,
            'so' => $so,
        ];
    }

    protected function reportExport(string $view, array $data, string $filename)
    {
        return response()->view($view, $this->reportShare($data), 200, [
            'Content-Type' => 'application/vnd.ms-excel; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }
}
