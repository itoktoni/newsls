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
 * Report Dropstock Bersih — stock awal vs stock bersih per tanggal.
 *
 * Satu baris per jenis dari pivot `rs_dan_jenis` RS terpilih:
 * - stock_awal  = `rs_dan_jenis.parstock` (NULL bila belum diset)
 * - stock_bersih = COUNT baris bersih per jenis pada periode
 *   start_rekap..end_rekap (bersih_report), metode sama dengan
 *   Report Rekap Bersih: tabel `bersih` status BERSIH (jenis via
 *   detail_linen) + ekor detail BERSIH di luar jangkauan legacy
 *   (detail_report > max bersih_report), disjoint.
 * - selisih     = stock_bersih - stock_awal (NULL bila stock_awal NULL)
 *
 * Isi start = end untuk satu hari (mis. stock bersih tanggal 27);
 * kosongkan start untuk kumulatif sampai end_rekap.
 * Filter: rs_id (wajib) + jenis_id + start_rekap/end_rekap.
 *
 * Tanpa $this->model sehingga lolos GeneralRequest::authorize.
 */
class ReportDropstockBersihController extends Controller
{
    use ControllerTrait;

    public function getTable(GeneralRequest $request)
    {
        return $this->views($this->template(), $this->share());
    }

    public function getPrint(Request $request)
    {
        set_time_limit(0);

        $validated = $this->validateDropstock($request);
        $data = $this->dropstockQuery($validated)->get();
        $rs = Rs::where('rs_id', $validated['rs_id'])->first();
        $jenis = ! empty($validated['jenis_id'])
            ? JenisLinen::where('jenis_id', $validated['jenis_id'])->first()
            : null;

        return $this->views($this->template(), array_merge($this->share(), [
            'data' => $data,
            'rs' => $rs,
            'jenis' => $jenis,
            'start' => $validated['start_rekap'] ?? null,
            'end' => $validated['end_rekap'] ?? null,
        ]));
    }

    public function getExportExcel(Request $request)
    {
        set_time_limit(0);

        $validated = $this->validateDropstock($request);
        $data = $this->dropstockQuery($validated)->get();

        $rs = Rs::where('rs_id', $validated['rs_id'])->first();
        $rsNama = $rs->rs_nama ?? '-';
        $jenisNama = ! empty($validated['jenis_id'])
            ? (JenisLinen::where('jenis_id', $validated['jenis_id'])->value('jenis_nama') ?? '-')
            : 'Semua Jenis';
        $periode = (formatDate($validated['start_rekap'] ?? null) ?? '...')
            .' - '.(formatDate($validated['end_rekap'] ?? null) ?? '...');
        $logoUrl = WebsiteSetting::fileUrl(config('website.logo'));
        $logoAbs = $logoUrl ? url($logoUrl) : null;

        $filename = 'dropstock-bersih-'.now()->format('Ymd-His').'.xls';

        return response()->streamDownload(function () use ($data, $rsNama, $jenisNama, $periode, $logoAbs) {
            echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel">';
            echo '<head><meta charset="UTF-8"></head><body>';
            echo '<table><tr><td colspan="5"><b>DROPSTOCK BERSIH</b><br><b>RUMAH SAKIT : '.e($rsNama).'</b><br><b>Jenis : '.e($jenisNama).'</b><br><b>Periode Bersih : '.e($periode).'</b></td>';
            echo '<td colspan="1" style="text-align:right;">';
            if ($logoAbs) {
                echo '<img src="'.e($logoAbs).'" alt="Logo" height="60" width="90">';
            }
            echo '</td></tr></table><br>';
            echo '<table border="1"><thead><tr>'
                .'<th>No.</th><th>RUMAH SAKIT</th><th>JENIS LINEN</th><th>STOCK AWAL</th><th>STOCK BERSIH</th><th>SELISIH STOCK</th>'
                .'</tr></thead><tbody>';

            $no = 0;
            $grandAwal = $grandBersih = $grandSelisih = 0;
            foreach ($data as $table) {
                $no++;
                $grandAwal += (int) ($table->stock_awal ?? 0);
                $grandBersih += (int) $table->stock_bersih;
                $grandSelisih += (int) ($table->selisih ?? 0);
                echo '<tr><td>'.$no.'</td>'
                    .'<td>'.e($table->rs_nama ?? '-').'</td>'
                    .'<td>'.e($table->jenis_nama ?? '-').'</td>'
                    .'<td>'.e($table->stock_awal ?? '-').'</td>'
                    .'<td>'.e($table->stock_bersih).'</td>'
                    .'<td>'.e($table->selisih ?? '-').'</td></tr>';
            }

            echo '</tbody><tfoot><tr><td colspan="3"><b>TOTAL</b></td><td><b>'.$grandAwal.'</b></td><td><b>'.$grandBersih.'</b></td><td><b>'.$grandSelisih.'</b></td></tr></tfoot></table></body></html>';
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

    private function validateDropstock(Request $request): array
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

    private function dropstockQuery(array $filter)
    {
        $rsId = (int) $filter['rs_id'];
        $start = $filter['start_rekap'] ?? null;
        $end = $filter['end_rekap'] ?? null;

        // Stock bersih per jenis — metode Report Rekap Bersih
        // (BuildsRekapMatrix::matrixFromDetailBersih): tabel `bersih`
        // status BERSIH pada bersih_report + ekor detail BERSIH
        // (detail_report) di luar jangkauan legacy, disjoint.
        $legacy = DB::table('bersih')
            ->join('detail_linen', 'detail_linen.detail_rfid', '=', 'bersih.bersih_rfid')
            ->where('bersih.bersih_status', 'BERSIH')
            ->where('bersih.bersih_id_rs', $rsId)
            ->when(! empty($start), fn ($q) => $q->whereDate('bersih.bersih_report', '>=', $start))
            ->when(! empty($end), fn ($q) => $q->whereDate('bersih.bersih_report', '<=', $end))
            ->groupBy('bersih.bersih_id_rs', 'detail_linen.detail_id_jenis')
            ->select('bersih.bersih_id_rs as rs_id', 'detail_linen.detail_id_jenis as jenis_id', DB::raw('COUNT(*) as total'));

        $counts = $legacy;
        $legacyMax = DB::table('bersih')->max('bersih_report');
        if ($legacyMax && (empty($end) || $end > $legacyMax)) {
            $from = ! empty($start) ? max($start, date('Y-m-d', strtotime($legacyMax.' +1 day'))) : date('Y-m-d', strtotime($legacyMax.' +1 day'));
            $fresh = DB::table('detail_linen')
                ->where('detail_linen.detail_id_rs', $rsId)
                ->where('detail_linen.detail_status_linen', 'BERSIH')
                ->whereDate('detail_linen.detail_report', '>=', $from)
                ->when(! empty($end), fn ($q) => $q->whereDate('detail_linen.detail_report', '<=', $end))
                ->groupBy('detail_linen.detail_id_rs', 'detail_linen.detail_id_jenis')
                ->select('detail_linen.detail_id_rs as rs_id', 'detail_linen.detail_id_jenis as jenis_id', DB::raw('COUNT(*) as total'));

            $counts = DB::query()
                ->fromSub($legacy->unionAll($fresh), 'u')
                ->select('u.rs_id as rs_id', 'u.jenis_id as jenis_id', DB::raw('SUM(u.total) as total'))
                ->groupBy('u.rs_id', 'u.jenis_id');
        }

        $query = DB::table('rs_dan_jenis')
            ->leftJoin('rs', 'rs.rs_id', '=', 'rs_dan_jenis.rs_id')
            ->leftJoin('jenis_linen', 'jenis_linen.jenis_id', '=', 'rs_dan_jenis.jenis_id')
            ->leftJoinSub($counts, 'cnt', function ($join) {
                $join->on('cnt.rs_id', '=', 'rs_dan_jenis.rs_id')
                    ->on('cnt.jenis_id', '=', 'rs_dan_jenis.jenis_id');
            })
            ->where('rs_dan_jenis.rs_id', $rsId);

        return $query
            ->when(! empty($filter['jenis_id']), fn ($q) => $q->where('rs_dan_jenis.jenis_id', $filter['jenis_id']))
            ->orderBy('jenis_linen.jenis_nama')
            ->select([
                'rs.rs_nama as rs_nama',
                'jenis_linen.jenis_nama as jenis_nama',
                'rs_dan_jenis.parstock as stock_awal',
                DB::raw('COALESCE(cnt.total, 0) as stock_bersih'),
                DB::raw('CASE WHEN rs_dan_jenis.parstock IS NULL THEN NULL ELSE COALESCE(cnt.total, 0) - rs_dan_jenis.parstock END as selisih'),
            ]);
    }
}
