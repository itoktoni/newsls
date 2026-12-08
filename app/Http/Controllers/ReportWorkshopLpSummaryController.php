<?php

namespace App\Http\Controllers;

use App\Concerns\ControllerTrait;
use App\Http\Requests\GeneralRequest;
use App\Models\Rs;
use App\Models\WebsiteSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Report Workshop LP Summary — rekap outstanding per RS (rs_scan) + jenis linen.
 *
 * Sumber: `outstanding` (stok di laundry). RS dari outstanding_rs_scan.
 * Filter: status_transaksi, status_proses (proses), rs, range tanggal
 * (outstanding_updated_at).
 *
 * Tanpa $this->model sehingga lolos authorize.
 */
class ReportWorkshopLpSummaryController extends Controller
{
    use ControllerTrait;

    public function getTable(GeneralRequest $request)
    {
        return $this->views($this->template(), $this->share());
    }

    public function getPrint(Request $request)
    {
        set_time_limit(0);

        $validated = $this->validateFilter($request);
        $data = $this->summaryQuery($validated)->get();
        $rs = ! empty($validated['rs_id'])
            ? Rs::where('rs_id', $validated['rs_id'])->first()
            : null;

        return $this->views($this->template(), array_merge($this->share(), [
            'data' => $data,
            'rs' => $rs,
            'filter' => $validated,
        ]));
    }

    public function getExportExcel(Request $request)
    {
        set_time_limit(0);

        $validated = $this->validateFilter($request);
        $data = $this->summaryQuery($validated)->get();

        $rs = ! empty($validated['rs_id'])
            ? Rs::where('rs_id', $validated['rs_id'])->first()
            : null;
        $rsNama = $rs->rs_nama ?? 'Semua Rumah Sakit';
        $logoUrl = WebsiteSetting::fileUrl(config('website.logo'));
        $logoAbs = $logoUrl ? url($logoUrl) : null;
        $periode = (formatDate($validated['start'] ?? null) ?? '-')
            .' - '.(formatDate($validated['end'] ?? null) ?? '-');

        $filename = 'summary-workshop-lp-'.now()->format('Ymd-His').'.xls';

        return response()->streamDownload(function () use ($data, $rsNama, $logoAbs, $periode, $validated) {
            echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel">';
            echo '<head><meta charset="UTF-8"></head><body>';
            echo '<table><tr><td colspan="4"><b>SUMMARY WORKSHOP LP</b><br><b>RUMAH SAKIT : '.e($rsNama).'</b><br><b>Periode : '.e($periode).'</b><br><b>Status : '.e($validated['status_transaksi'] ?? 'Semua').' | Proses : '.e($validated['status_proses'] ?? 'Semua').'</b></td>';
            echo '<td colspan="2" style="text-align:right;">';
            if ($logoAbs) {
                echo '<img src="'.e($logoAbs).'" alt="Logo" height="60" width="90">';
            }
            echo '</td></tr></table><br>';
            echo '<table border="1"><thead><tr>'
                .'<th>No.</th><th>RUMAH SAKIT</th><th>JENIS LINEN</th><th>STATUS TRANSAKSI</th><th>TOTAL</th>'
                // REMARK 2026-12-08: kolom STATUS PROSES disembunyikan, semua data sudah GUDANG.
                // .'<th>No.</th><th>RUMAH SAKIT</th><th>JENIS LINEN</th><th>STATUS TRANSAKSI</th><th>STATUS PROSES</th><th>TOTAL</th>'
                .'</tr></thead><tbody>';

            $no = 0;
            $grand = 0;
            foreach ($data as $table) {
                $no++;
                $grand += (int) $table->total;
                echo '<tr><td>'.$no.'</td>'
                    .'<td>'.e($table->rs_nama ?? '-').'</td>'
                    .'<td>'.e($table->jenis_nama ?? '-').'</td>'
                    .'<td>'.e($table->outstanding_status_transaksi ?? '-').'</td>'
                    // REMARK 2026-12-08: kolom STATUS PROSES disembunyikan, semua data sudah GUDANG.
                    // .'<td>'.e($table->outstanding_status_proses ?? '-').'</td>'
                    .'<td>'.e($table->total).'</td></tr>';
            }

            echo '</tbody><tfoot><tr><td colspan="4"><b>TOTAL</b></td><td><b>'.$grand.'</b></td></tr></tfoot></table></body></html>';
        }, $filename, [
            'Content-Type' => 'application/vnd.ms-excel; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    protected function share($data = [])
    {
        $default = [
            'rsOptions' => \App\Models\User::rsOptions(),
            'statusOptions' => \App\Enums\TransactionType::getOptions(),
            'prosesOptions' => ['SCAN' => 'SCAN', 'QC' => 'QC', 'GUDANG' => 'GUDANG', 'PACKING' => 'PACKING', 'REGISTER' => 'REGISTER'],
        ];

        return array_merge($default, $data);
    }

    private function validateFilter(Request $request): array
    {
        // REMARK SEMENTARA (2026-12-08): hanya filter RS yang aktif, sisanya nonaktif.
        return $request->validate([
            'rs_id' => 'nullable|integer|exists:rs,rs_id',
            // 'status_transaksi' => 'nullable|string',
            // 'status_proses' => 'nullable|string',
            // 'start' => 'nullable|date',
            // 'end' => 'nullable|date|after_or_equal:start',
        ]);
    }

    private function summaryQuery(array $filter)
    {
        // RS dari outstanding_rs_scan (posisi linen saat ini di laundry).
        // Catatan: tidak ada kolom outstanding_status_gudang di tabel outstanding,
        // dipakai outstanding_status_proses = 'GUDANG' sebagai filter gudang.
        return DB::table('outstanding')
            ->leftJoin('detail_linen', 'detail_linen.detail_rfid', '=', 'outstanding.outstanding_rfid')
            ->leftJoin('jenis_linen', 'jenis_linen.jenis_id', '=', 'detail_linen.detail_id_jenis')
            ->leftJoin('rs', 'rs.rs_id', '=', 'outstanding.outstanding_rs_scan')
            ->where('outstanding.outstanding_status_proses', 'GUDANG')
            ->when(! empty($filter['rs_id']), fn ($q) => $q->where('outstanding.outstanding_rs_scan', $filter['rs_id']))
            // REMARK SEMENTARA (2026-12-08): filter status/tanggal nonaktif.
            ->groupBy('outstanding.outstanding_rs_scan', 'rs.rs_nama', 'detail_linen.detail_id_jenis', 'jenis_linen.jenis_nama', 'outstanding.outstanding_status_transaksi', 'outstanding.outstanding_status_proses')
            ->orderBy('rs.rs_nama')
            ->orderBy('jenis_linen.jenis_nama')
            ->select([
                'rs.rs_nama as rs_nama',
                'jenis_linen.jenis_nama as jenis_nama',
                'outstanding.outstanding_status_transaksi',
                'outstanding.outstanding_status_proses',
                DB::raw('COUNT(*) as total'),
            ]);
    }
}
