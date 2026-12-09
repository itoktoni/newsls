<?php

namespace App\Http\Controllers;

use App\Concerns\ControllerTrait;
use App\Enums\TransactionType;
use App\Http\Requests\GeneralRequest;
use App\Models\Rs;
use App\Models\WebsiteSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Report Workshop LP Detail — per RFID di outstanding.
 *
 * Sumber: `outstanding` (stok di laundry). RS dari outstanding_rs_scan.
 * Filter: status_transaksi, status_proses (proses), rs, range tanggal
 * (outstanding_updated_at). Proteksi data besar: > REPORT_CHUNK
 * otomatis streaming Excel.
 *
 * Tanpa $this->model sehingga lolos authorize.
 */
class ReportWorkshopLpDetailController extends Controller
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
        $query = $this->baseQuery($validated);

        $threshold = (int) env('REPORT_CHUNK', 10000);
        if ($threshold > 0 && (clone $query)->count() > $threshold) {
            return $this->getExportExcel($request);
        }

        $data = (clone $query)->orderBy('rs.rs_nama')->orderBy('jenis_linen.jenis_nama')->orderBy('outstanding.outstanding_updated_at')->get();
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

        $rs = ! empty($validated['rs_id'])
            ? Rs::where('rs_id', $validated['rs_id'])->first()
            : null;
        $rsNama = $rs->rs_nama ?? 'Semua Rumah Sakit';
        $logoUrl = WebsiteSetting::fileUrl(config('website.logo'));
        $logoAbs = $logoUrl ? url($logoUrl) : null;
        $periode = (formatDate($validated['start_date'] ?? null) ?? '-')
            .' - '.(formatDate($validated['end_date'] ?? null) ?? '-');

        $filename = 'detail-workshop-lp-'.now()->format('Ymd-His').'.xls';

        return response()->streamDownload(function () use ($validated, $rsNama, $logoAbs, $periode) {
            echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel">';
            echo '<head><meta charset="UTF-8"></head><body>';
            echo '<table><tr><td colspan="7"><b>DETAIL WORKSHOP</b></td>';
            echo '<td colspan="2" style="text-align:right;">';
            if ($logoAbs) {
                echo '<img src="'.e($logoAbs).'" alt="Logo" height="60" width="90">';
            }
            echo '</td></tr></table><br>';
            echo '<table border="1"><thead><tr>'
                .'<th>No.</th><th>NO. RFID</th><th>LINEN</th><th>RUMAH SAKIT (SCAN)</th>'
                .'<th>RUANGAN</th><th>TANGGAL MASUK</th><th>TANGGAL UPDATE</th>'
                .'<th>LAMA PROSES</th><th>STATUS TRANSAKSI</th>'
                // REMARK 2026-12-08: kolom PROSES disembunyikan, semua data sudah GUDANG.
                // .'<th>STATUS PROSES</th>'
                .'</tr></thead><tbody>';

            $no = 0;
            $this->baseQuery($validated)
                ->orderBy('rs.rs_nama')
                ->orderBy('jenis_linen.jenis_nama')
                ->orderBy('outstanding.outstanding_updated_at')
                ->chunk(1000, function ($rows) use (&$no) {
                    foreach ($rows as $table) {
                        $no++;
                        echo '<tr><td>'.$no.'</td>'
                            .'<td>'.e($table->outstanding_rfid).'</td>'
                            .'<td>'.e($table->jenis_nama ?? '-').'</td>'
                            .'<td>'.e($table->rs_nama ?? '-').'</td>'
                            .'<td>'.e($table->ruangan_nama ?? '-').'</td>'
                            .'<td>'.e(formatDate($table->outstanding_created_at) ?? '-').'</td>'
                            .'<td>'.e(formatDate($table->outstanding_updated_at) ?? '-').'</td>'
                            .'<td>'.e($this->lamaProses($table->outstanding_updated_at)).'</td>'
                            .'<td>'.e(TransactionType::getDescription($table->outstanding_status_transaksi ?? '') ?: ($table->outstanding_status_transaksi ?? '-')).'</td></tr>';
                            // REMARK 2026-12-08: kolom PROSES disembunyikan, semua data sudah GUDANG.
                            // .'<td>'.e($table->outstanding_status_proses ?? '-').'</td></tr>';
                    }
                    flush();
                });

            echo '</tbody></table></body></html>';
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
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            // 'status_transaksi' => 'nullable|string',
            // 'status_proses' => 'nullable|string',
        ]);
    }

    private function baseQuery(array $filter)
    {
        // RS dari outstanding_rs_scan (posisi linen saat ini di laundry).
        // Catatan: tidak ada kolom outstanding_status_gudang di tabel outstanding,
        // dipakai outstanding_status_proses = 'GUDANG' sebagai filter gudang.
        return DB::table('outstanding')
            ->leftJoin('detail_linen', 'detail_linen.detail_rfid', '=', 'outstanding.outstanding_rfid')
            ->leftJoin('jenis_linen', 'jenis_linen.jenis_id', '=', 'detail_linen.detail_id_jenis')
            ->leftJoin('ruangan', 'ruangan.ruangan_id', '=', 'outstanding.outstanding_id_ruangan')
            ->leftJoin('rs', 'rs.rs_id', '=', 'outstanding.outstanding_rs_scan')
            ->where('outstanding.outstanding_status_proses', 'GUDANG')
            ->when(! empty($filter['rs_id']), fn ($q) => $q->where('outstanding.outstanding_rs_scan', $filter['rs_id']))
            ->when(! empty($filter['start_date']), fn ($q) => $q->whereDate('outstanding.outstanding_updated_at', '>=', $filter['start_date']))
            ->when(! empty($filter['end_date']), fn ($q) => $q->whereDate('outstanding.outstanding_updated_at', '<=', $filter['end_date']))
            // REMARK SEMENTARA (2026-12-08): filter status nonaktif.
            ->select([
                'outstanding.outstanding_rfid',
                'outstanding.outstanding_created_at',
                'outstanding.outstanding_updated_at',
                'outstanding.outstanding_status_transaksi',
                'outstanding.outstanding_status_proses',
                'jenis_linen.jenis_nama as jenis_nama',
                'rs.rs_nama as rs_nama',
                'ruangan.ruangan_nama as ruangan_nama',
            ]);
    }

    private function lamaProses($updatedAt = null): string
    {
        if (empty($updatedAt)) {
            return '0 Hari';
        }

        try {
            return (int) floor(Carbon::parse($updatedAt)->diffInDays(now())).' Hari';
        } catch (\Throwable $e) {
            return '0 Hari';
        }
    }
}
