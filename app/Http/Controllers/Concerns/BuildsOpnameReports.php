<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Opname;
use App\Models\OpnameDetail;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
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

    protected function reportDetails(Opname $opname)
    {
        return OpnameDetail::query()
            ->with([
                'hasView.hasJenis',
                'hasView.hasRuangan',
                'hasView.hasRs',
                'hasView.hasBahan',
            ])
            ->where('opname_detail_id_opname', $opname->opname_id)
            ->orderBy('opname_detail_rfid')
            ->get();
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
     * - SO per tanggal = kumulatif yang ketemu (`opname_detail_ketemu = 1`)
     *   menurut `opname_detail_waktu` sampai tanggal itu. Ketemu tanpa
     *   waktu dihitung sejak tanggal pertama; yang sesudah periode tidak
     *   masuk kolom mana pun.
     * - Selisih per tanggal = Stock Awal - SO kumulatif (di view).
     *
     * @return array{dates: string[], linens: array<int,string>, saParstock: array<int,?int>, so: array<int,array<string,int>>}
     */
    protected function reportRekapMatrix($details, ?Opname $opname = null, ?int $jenisId = null): array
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

        foreach ($details as $row) {
            $view = $row->hasView;
            $rowJenisId = (int) ($view?->detail_id_jenis ?? 0);
            if ($jenisId !== null && $rowJenisId !== $jenisId) {
                continue;
            }
            $linens[$rowJenisId] = $view?->hasJenis?->jenis_nama ?? 'Belum teregister';
            $saParstock[$rowJenisId] ??= null;
            if ((int) $row->opname_detail_ketemu === 1 && ! empty($dates)) {
                $key = ! empty($row->opname_detail_waktu)
                    ? Carbon::parse($row->opname_detail_waktu)->format('Y-m-d')
                    : $dates[0];
                $soPerDay[$rowJenisId][$key] = ($soPerDay[$rowJenisId][$key] ?? 0) + 1;
            }
        }

        asort($linens);

        foreach (array_keys($linens) as $id) {
            $saParstock[$id] ??= null;
        }

        // SO kumulatif per tanggal (termasuk ketemu sebelum opname_mulai).
        $so = [];
        foreach (array_keys($linens) as $jenisId) {
            $perDay = $soPerDay[$jenisId] ?? [];
            $cum = 0;
            foreach ($perDay as $key => $total) {
                if ($key < ($dates[0] ?? '')) {
                    $cum += $total;
                }
            }
            foreach ($dates as $date) {
                $cum += $perDay[$date] ?? 0;
                $so[$jenisId][$date] = $cum;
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
