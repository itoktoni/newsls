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
 * Report Summary Linen — ringkasan jumlah linen per jenis.
 *
 * Satu baris per (RS, jenis) dari pivot `rs_dan_jenis`:
 * - stock_awal     = `rs_dan_jenis.parstock` (NULL bila belum diset)
 * - stock_tersedia = COUNT(*) `detail_linen` per RS+jenis (0 bila tak ada)
 * - selisih        = stock_tersedia - stock_awal (NULL bila stock_awal NULL)
 *
 * Filter: rs_id + jenis_id. Akses role rs/user dijaga via
 * pivot rs_dan_user (allowedRsIds/ensureRsAccess) + allowlist
 * AccessMiddleware & menu-items.
 *
 * Tanpa $this->model sehingga lolos GeneralRequest::authorize.
 */
class ReportSummaryLinenController extends Controller
{
    use ControllerTrait;

    public function getTable(GeneralRequest $request)
    {
        return $this->views($this->template(), $this->share());
    }

    public function getPrint(Request $request)
    {
        set_time_limit(0);

        $validated = $this->validateSummary($request);
        $data = $this->summaryQuery($validated)->get();
        $rs = ! empty($validated['rs_id'])
            ? Rs::where('rs_id', $validated['rs_id'])->first()
            : null;
        $jenis = ! empty($validated['jenis_id'])
            ? JenisLinen::where('jenis_id', $validated['jenis_id'])->first()
            : null;

        return $this->views($this->template(), array_merge($this->share(), [
            'data' => $data,
            'rs' => $rs,
            'jenis' => $jenis,
        ]));
    }

    public function getExportExcel(Request $request)
    {
        set_time_limit(0);

        $validated = $this->validateSummary($request);
        $data = $this->summaryQuery($validated)->get();

        $rs = ! empty($validated['rs_id'])
            ? Rs::where('rs_id', $validated['rs_id'])->first()
            : null;
        $rsNama = $rs->rs_nama ?? 'Semua Rumah Sakit';
        $jenisNama = ! empty($validated['jenis_id'])
            ? (JenisLinen::where('jenis_id', $validated['jenis_id'])->value('jenis_nama') ?? '-')
            : 'Semua Jenis';
        $logoUrl = WebsiteSetting::fileUrl(config('website.logo'));
        $logoAbs = $logoUrl ? url($logoUrl) : null;

        $filename = 'summary-linen-'.now()->format('Ymd-His').'.xls';

        return response()->streamDownload(function () use ($data, $rsNama, $jenisNama, $logoAbs) {
            echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel">';
            echo '<head><meta charset="UTF-8"></head><body>';
            echo '<table><tr><td colspan="5"><b>SUMMARY LINEN PER JENIS</b><br><b>RUMAH SAKIT : '.e($rsNama).'</b><br><b>Jenis : '.e($jenisNama).'</b></td>';
            echo '<td colspan="1" style="text-align:right;">';
            if ($logoAbs) {
                echo '<img src="'.e($logoAbs).'" alt="Logo" height="60" width="90">';
            }
            echo '</td></tr></table><br>';
            echo '<table border="1"><thead><tr>'
                .'<th>No.</th><th>RUMAH SAKIT</th><th>JENIS LINEN</th><th>STOCK AWAL</th><th>STOCK TERSEDIA</th><th>SELISIH STOCK</th>'
                .'</tr></thead><tbody>';

            $no = 0;
            $grandAwal = $grandTersedia = $grandSelisih = 0;
            foreach ($data as $table) {
                $no++;
                $grandAwal += (int) ($table->stock_awal ?? 0);
                $grandTersedia += (int) $table->stock_tersedia;
                $grandSelisih += (int) ($table->selisih ?? 0);
                echo '<tr><td>'.$no.'</td>'
                    .'<td>'.e($table->rs_nama ?? '-').'</td>'
                    .'<td>'.e($table->jenis_nama ?? '-').'</td>'
                    .'<td>'.e($table->stock_awal ?? '-').'</td>'
                    .'<td>'.e($table->stock_tersedia).'</td>'
                    .'<td>'.e($table->selisih ?? '-').'</td></tr>';
            }

            echo '</tbody><tfoot><tr><td colspan="3"><b>TOTAL</b></td><td><b>'.$grandAwal.'</b></td><td><b>'.$grandTersedia.'</b></td><td><b>'.$grandSelisih.'</b></td></tr></tfoot></table></body></html>';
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

    private function validateSummary(Request $request): array
    {
        $validated = $request->validate([
            'rs_id' => 'nullable|integer|exists:rs,rs_id',
            'jenis_id' => 'nullable|integer|exists:jenis_linen,jenis_id',
        ]);

        // Role rs dikunci ke 1 RS mapping-nya (tanpa dropdown).
        $isRsRole = strtolower(trim((string) ($request->user()?->role ?? ''))) === 'rs';
        if ($isRsRole) {
            $ids = User::allowedRsIds();
            $validated['rs_id'] = ($ids !== null) ? ($ids[0] ?? null) : null;
        }

        return $validated;
    }

    private function summaryQuery(array $filter)
    {
        // Stock tersedia = COUNT detail_linen per RS+jenis, sebagai
        // subquery agar baris pivot tetap tampil walau hitungannya 0.
        // Role rs/user hanya boleh melihat stok BERSIH — filter ini
        // hanya menahan hitungan, bukan baris pivot-nya.
        $role = strtolower(trim((string) (auth()->user()?->role ?? '')));
        $counts = DB::table('detail_linen')
            ->select('detail_id_rs as rs_id', 'detail_id_jenis as jenis_id', DB::raw('COUNT(*) as total'))
            ->when(in_array($role, ['rs', 'user'], true), fn ($q) => $q->where('detail_status_linen', \App\Enums\LinenStatusEnum::BERSIH))
            ->groupBy('detail_id_rs', 'detail_id_jenis');

        $query = DB::table('rs_dan_jenis')
            ->leftJoin('rs', 'rs.rs_id', '=', 'rs_dan_jenis.rs_id')
            ->leftJoin('jenis_linen', 'jenis_linen.jenis_id', '=', 'rs_dan_jenis.jenis_id')
            ->leftJoinSub($counts, 'cnt', function ($join) {
                $join->on('cnt.rs_id', '=', 'rs_dan_jenis.rs_id')
                    ->on('cnt.jenis_id', '=', 'rs_dan_jenis.jenis_id');
            });

        if (! empty($filter['rs_id'])) {
            User::ensureRsAccess((int) $filter['rs_id']);
            $query->where('rs_dan_jenis.rs_id', $filter['rs_id']);
        } else {
            $query = User::scopeRs($query, 'rs_dan_jenis.rs_id');
        }

        return $query
            ->when(! empty($filter['jenis_id']), fn ($q) => $q->where('rs_dan_jenis.jenis_id', $filter['jenis_id']))
            ->orderBy('rs.rs_nama')
            ->orderBy('jenis_linen.jenis_nama')
            ->select([
                'rs.rs_nama as rs_nama',
                'jenis_linen.jenis_nama as jenis_nama',
                'rs_dan_jenis.parstock as stock_awal',
                DB::raw('COALESCE(cnt.total, 0) as stock_tersedia'),
                DB::raw('COALESCE(cnt.total, 0) as total'),
                DB::raw('CASE WHEN rs_dan_jenis.parstock IS NULL THEN NULL ELSE COALESCE(cnt.total, 0) - rs_dan_jenis.parstock END as selisih'),
            ]);
    }
}
