<?php

namespace App\Http\Controllers;

use App\Concerns\ControllerTrait;
use App\Http\Requests\GeneralRequest;
use App\Models\JenisLinen;
use App\Models\Rs;
use App\Models\User;
use App\Models\WebsiteSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Report Rekap Register — parstock vs jumlah register per jenis.
 *
 * Satu baris per jenis dari master `jenis_linen` (parstock dari
 * pivot `rs_dan_jenis` RS terpilih bila ada — sama seperti
 * Summary Register, supaya tidak ada register yang hilang):
 * - stock_awal = `rs_dan_jenis.parstock` (NULL bila belum diset)
 * - register   = COUNT detail_linen teregister pada periode
 *   start_rekap..end_rekap (detail_created_at), milik RS terpilih
 *   sebagai pemegang (detail_id_rs) ATAU pemilik (config_linen)
 *   — sama dengan filter ReportRegisterLinen.
 * - selisih    = register - stock_awal (NULL bila stock_awal NULL)
 *
 * Filter: rs_id (wajib) + jenis_id + start_rekap/end_rekap.
 *
 * Tanpa $this->model sehingga lolos GeneralRequest::authorize.
 */
class ReportRekapRegisterController extends Controller
{
    use ControllerTrait;

    public function getTable(GeneralRequest $request)
    {
        return $this->views($this->template(), $this->share());
    }

    public function getPrint(Request $request)
    {
        set_time_limit(0);

        $validated = $this->validateRekapRegister($request);
        $data = $this->rekapQuery($validated)->get();
        $rs = Rs::where('rs_id', $validated['rs_id'])->first();
        $jenis = ! empty($validated['jenis_id'])
            ? JenisLinen::where('jenis_id', $validated['jenis_id'])->first()
            : null;

        return $this->views($this->template(), [
            'data' => $data,
            'rs' => $rs,
            'jenis' => $jenis,
            'start' => $validated['start_rekap'] ?? null,
            'end' => $validated['end_rekap'] ?? null,
        ]);
    }

    public function getExportExcel(Request $request)
    {
        set_time_limit(0);

        $validated = $this->validateRekapRegister($request);
        $data = $this->rekapQuery($validated)->get();

        $rs = Rs::where('rs_id', $validated['rs_id'])->first();
        $rsNama = $rs->rs_nama ?? '-';
        $jenisNama = ! empty($validated['jenis_id'])
            ? (JenisLinen::where('jenis_id', $validated['jenis_id'])->value('jenis_nama') ?? '-')
            : 'Semua Jenis';
        $periode = (formatDate($validated['start_rekap'] ?? null) ?? '...')
            .' - '.(formatDate($validated['end_rekap'] ?? null) ?? '...');
        $logoUrl = WebsiteSetting::fileUrl(config('website.logo'));
        $logoAbs = $logoUrl ? url($logoUrl) : null;

        $filename = 'rekap-register-'.now()->format('Ymd-His').'.xls';

        return response()->streamDownload(function () use ($data, $rsNama, $jenisNama, $periode, $logoAbs) {
            echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel">';
            echo '<head><meta charset="UTF-8"></head><body>';
            echo '<table><tr><td colspan="4"><b>REKAP REGISTER</b><br><b>RUMAH SAKIT : '.e($rsNama).'</b><br><b>Jenis : '.e($jenisNama).'</b><br><b>Periode Register : '.e($periode).'</b></td>';
            echo '<td colspan="1" style="text-align:right;">';
            if ($logoAbs) {
                echo '<img src="'.e($logoAbs).'" alt="Logo" height="60" width="90">';
            }
            echo '</td></tr></table><br>';
            echo '<table border="1"><thead><tr>'
                .'<th>No.</th><th>JENIS LINEN</th><th>STOCK AWAL</th><th>REGISTER</th><th>SELISIH</th>'
                .'</tr></thead><tbody>';

            $no = 0;
            $grandAwal = $grandRegister = $grandSelisih = 0;
            foreach ($data as $table) {
                $no++;
                $grandAwal += (int) ($table->stock_awal ?? 0);
                $grandRegister += (int) $table->register;
                $grandSelisih += (int) ($table->selisih ?? 0);
                echo '<tr><td>'.$no.'</td>'
                    .'<td>'.e($table->jenis_nama ?? '-').'</td>'
                    .'<td>'.e($table->stock_awal ?? '-').'</td>'
                    .'<td>'.e($table->register).'</td>'
                    .'<td>'.e($table->selisih ?? '-').'</td></tr>';
            }

            echo '</tbody><tfoot><tr><td colspan="2"><b>TOTAL</b></td><td><b>'.$grandAwal.'</b></td><td><b>'.$grandRegister.'</b></td><td><b>'.$grandSelisih.'</b></td></tr></tfoot></table></body></html>';
        }, $filename, [
            'Content-Type' => 'application/vnd.ms-excel; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    protected function share($data = [])
    {
        $isRsRole = strtolower(trim((string) (auth()->user()?->role ?? ''))) === 'rs';
        $allowed = User::allowedRsIds();
        $lockedRsId = ($isRsRole && $allowed !== null) ? ($allowed[0] ?? null) : null;

        return array_merge([
            'rsOptions' => User::rsOptions(),
            'jenisOptions' => JenisLinen::orderBy('jenis_nama')->pluck('jenis_nama', 'jenis_id')->all(),
            'jenisByRs' => DB::table('rs_dan_jenis')->select('rs_id', 'jenis_id')->get()
                ->groupBy('rs_id')->map(fn ($g) => $g->pluck('jenis_id')->all())->all(),
            'hideRsFilter' => $isRsRole,
            'lockedRsId' => $lockedRsId,
        ], $data);
    }

    private function validateRekapRegister(Request $request): array
    {
        $validated = $request->validate([
            'rs_id' => 'required|integer|exists:rs,rs_id',
            'jenis_id' => 'nullable|integer|exists:jenis_linen,jenis_id',
            'start_rekap' => 'nullable|date',
            'end_rekap' => 'nullable|date|after_or_equal:start_rekap',
        ]);

        User::ensureRsAccess((int) $validated['rs_id']);

        return $validated;
    }

    private function rekapQuery(array $filter)
    {
        $rsId = (int) $filter['rs_id'];
        $start = $filter['start_rekap'] ?? null;
        $end = $filter['end_rekap'] ?? null;

        // Register per jenis pada periode — kepemilikan sama dengan
        // ReportRegisterLinen: pemegang (detail_id_rs) ATAU pemilik
        // (EXISTS config_linen), tanpa join agar RFID tidak ganda.
        $filtered = function () use ($rsId, $start, $end) {
            return DB::table('detail_linen')
                ->where(function ($q) use ($rsId) {
                    $q->where('detail_linen.detail_id_rs', $rsId)
                        ->orWhereExists(function ($e) use ($rsId) {
                            $e->select(DB::raw(1))->from('config_linen')
                                ->whereColumn('config_linen.detail_rfid', 'detail_linen.detail_rfid')
                                ->where('config_linen.rs_id', $rsId);
                        });
                })
                ->when(! empty($start), fn ($q) => $q->whereDate('detail_linen.detail_created_at', '>=', $start))
                ->when(! empty($end), fn ($q) => $q->whereDate('detail_linen.detail_created_at', '<=', $end));
        };

        $counts = $filtered()
            ->groupBy('detail_linen.detail_id_jenis')
            ->select('detail_linen.detail_id_jenis as jenis_id', DB::raw('COUNT(*) as total'));

        $query = DB::table('jenis_linen')
            ->leftJoin('rs_dan_jenis', function ($join) use ($rsId) {
                $join->on('rs_dan_jenis.jenis_id', '=', 'jenis_linen.jenis_id')
                    ->where('rs_dan_jenis.rs_id', '=', $rsId);
            })
            ->leftJoinSub($counts, 'cnt', function ($join) {
                $join->on('cnt.jenis_id', '=', 'jenis_linen.jenis_id');
            })
            ->when(! empty($filter['jenis_id']), fn ($q) => $q->where('jenis_linen.jenis_id', $filter['jenis_id']))
            ->select([
                'jenis_linen.jenis_nama as jenis_nama',
                'rs_dan_jenis.parstock as stock_awal',
                DB::raw('COALESCE(cnt.total, 0) as register'),
                DB::raw('CASE WHEN rs_dan_jenis.parstock IS NULL THEN NULL ELSE COALESCE(cnt.total, 0) - rs_dan_jenis.parstock END as selisih'),
            ]);

        // Baris yatim (jenis_id kosong / tidak ada di master jenis_linen):
        // ditampung di "(Tanpa Jenis)" supaya TOTAL register sama dengan
        // Data Linen untuk RS ini — sama dengan Summary Register.
        if (empty($filter['jenis_id'])) {
            $orphan = DB::query()
                ->fromSub(
                    $filtered()
                        ->where(function ($q) {
                            $q->whereNull('detail_linen.detail_id_jenis')
                                ->orWhereNotExists(fn ($e) => $e->select(DB::raw(1))->from('jenis_linen')->whereColumn('jenis_linen.jenis_id', 'detail_linen.detail_id_jenis'));
                        })
                        ->select(DB::raw('COUNT(*) as total')),
                    'o'
                )
                ->where('o.total', '>', 0)
                ->select(DB::raw("'(Tanpa Jenis)' as jenis_nama"), DB::raw('NULL as stock_awal'), DB::raw('o.total as register'), DB::raw('NULL as selisih'));

            $query->unionAll($orphan);
        }

        return $query->orderBy('jenis_nama');
    }
}
