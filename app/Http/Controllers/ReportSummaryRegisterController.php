<?php

namespace App\Http\Controllers;

use App\Concerns\ControllerTrait;
use App\Http\Requests\GeneralRequest;
use App\Models\User;
use App\Models\WebsiteSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Report Summary Register — total register per jenis (semua RS).
 *
 * Satu baris per jenis dari master `jenis_linen`:
 * - total_register = COUNT detail_linen per jenis pada periode
 *   start_date..end_date (detail_created_at; kosong = semua).
 *   Baris yatim (jenis_id kosong/tidak ada di master) ditampung di
 *   baris "(Tanpa Jenis)" supaya TOTAL selalu sama dengan Data Linen.
 *
 * Tanpa filter/kolom RS. User terbatas (allowedRsIds bukan null)
 * hanya menghitung register RS miliknya — pemegang
 * (detail_id_rs) ATAU pemilik (config_linen), sama dengan
 * ReportRegisterLinen.
 *
 * Tanpa $this->model sehingga lolos GeneralRequest::authorize.
 */
class ReportSummaryRegisterController extends Controller
{
    use ControllerTrait;

    public function getTable(GeneralRequest $request)
    {
        return $this->views($this->template(), $this->share());
    }

    public function getPrint(Request $request)
    {
        set_time_limit(0);

        $validated = $this->validateSummaryRegister($request);
        $data = $this->summaryQuery($validated)->get();

        return $this->views($this->template(), [
            'data' => $data,
            'start' => $validated['start_date'] ?? null,
            'end' => $validated['end_date'] ?? null,
        ]);
    }

    public function getExportExcel(Request $request)
    {
        set_time_limit(0);

        $validated = $this->validateSummaryRegister($request);
        $data = $this->summaryQuery($validated)->get();

        $periode = (formatDate($validated['start_date'] ?? null) ?? '-')
            .' - '.(formatDate($validated['end_date'] ?? null) ?? '-');
        $logoUrl = WebsiteSetting::fileUrl(config('website.logo'));
        $logoAbs = $logoUrl ? url($logoUrl) : null;

        $filename = 'summary-register-'.now()->format('Ymd-His').'.xls';

        return response()->streamDownload(function () use ($data, $periode, $logoAbs) {
            echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel">';
            echo '<head><meta charset="UTF-8"></head><body>';
            echo '<table><tr><td colspan="2"><b>SUMMARY REGISTER</b><br><b>Periode Register : '.e($periode).'</b></td>';
            echo '<td colspan="1" style="text-align:right;">';
            if ($logoAbs) {
                echo '<img src="'.e($logoAbs).'" alt="Logo" height="60" width="90">';
            }
            echo '</td></tr></table><br>';
            echo '<table border="1"><thead><tr>'
                .'<th>No.</th><th>JENIS LINEN</th><th>TOTAL REGISTER</th>'
                .'</tr></thead><tbody>';

            $no = 0;
            $grandTotal = 0;
            foreach ($data as $table) {
                $no++;
                $grandTotal += (int) $table->total_register;
                echo '<tr><td>'.$no.'</td>'
                    .'<td>'.e($table->jenis_nama ?? '-').'</td>'
                    .'<td>'.e($table->total_register).'</td></tr>';
            }

            echo '</tbody><tfoot><tr><td colspan="2"><b>TOTAL</b></td><td><b>'.$grandTotal.'</b></td></tr></tfoot></table></body></html>';
        }, $filename, [
            'Content-Type' => 'application/vnd.ms-excel; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    protected function share($data = [])
    {
        return array_merge([], $data);
    }

    private function validateSummaryRegister(Request $request): array
    {
        return $request->validate([
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
        ]);
    }

    private function summaryQuery(array $filter)
    {
        $ids = User::allowedRsIds();

        $filtered = function () use ($ids, $filter) {
            return DB::table('detail_linen')
                ->when($ids !== null, function ($q) use ($ids) {
                    $q->where(function ($qq) use ($ids) {
                        $qq->whereIn('detail_linen.detail_id_rs', $ids)
                            ->orWhereExists(function ($e) use ($ids) {
                                $e->select(DB::raw(1))->from('config_linen')
                                    ->whereColumn('config_linen.detail_rfid', 'detail_linen.detail_rfid')
                                    ->whereIn('config_linen.rs_id', $ids);
                            });
                    });
                })
                ->when(! empty($filter['start_date']), fn ($q) => $q->whereDate('detail_linen.detail_created_at', '>=', $filter['start_date']))
                ->when(! empty($filter['end_date']), fn ($q) => $q->whereDate('detail_linen.detail_created_at', '<=', $filter['end_date']));
        };

        $counts = $filtered()
            ->groupBy('detail_linen.detail_id_jenis')
            ->select('detail_linen.detail_id_jenis as jenis_id', DB::raw('COUNT(*) as total'));

        // Baris yatim (jenis_id kosong / tidak ada di master jenis_linen):
        // Data Linen tetap menampilkannya (jenis '-'), jadi summary wajib
        // menampungnya di satu baris "(Tanpa Jenis)" supaya TOTAL sama.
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
            ->select(DB::raw("'(Tanpa Jenis)' as jenis_nama"), DB::raw('o.total as total_register'));

        return DB::table('jenis_linen')
            ->leftJoinSub($counts, 'cnt', function ($join) {
                $join->on('cnt.jenis_id', '=', 'jenis_linen.jenis_id');
            })
            ->select([
                'jenis_linen.jenis_nama as jenis_nama',
                DB::raw('COALESCE(cnt.total, 0) as total_register'),
            ])
            ->unionAll($orphan)
            ->orderBy('jenis_nama');
    }
}
