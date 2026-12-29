<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\BuildsOpnameReports;
use Illuminate\Http\Request;

/**
 * Report Opname Summary — adopsi andalan:
 * 1) tabel per jenis seperti Rekap Opname tapi tanpa kolom tanggal:
 *    Stock Awal | Total Ketemu (RFID unik) | Selisih (Ketemu - Stock Awal)
 * 2) tabel KPI: Register / Scan / belum terbaca RS / Laundry / Total Summary
 *
 * View hanya menampilkan hitungan agregasi DB
 * (reportSummaryByJenis + reportSummaryAggregate) — bukan seluruh
 * baris opname_detail.
 */
class ReportOpnameSummaryController extends Controller
{
    use BuildsOpnameReports;

    public function getTable(Request $request)
    {
        $share = $this->reportShare();

        if ($request->filled('opname_id')) {
            $share = array_merge($share, $this->summaryData($request));
        }

        return view('pages.report-opname-summary.table', $share);
    }

    public function getPrint(Request $request)
    {
        set_time_limit(0);

        return view('pages.report-opname-summary.print', $this->summaryData($request));
    }

    public function getExportExcel(Request $request)
    {
        set_time_limit(0);

        return $this->reportExport('pages.report-opname-summary.print', $this->summaryData($request), 'opname-summary-'.now()->format('Ymd-His').'.xls');
    }

    protected function summaryData(Request $request): array
    {
        $opname = $this->reportOpname($request);

        return $this->reportShare(array_merge([
            'opname' => $opname,
        ], $this->reportSummaryByJenis($opname), $this->reportSummaryAggregate($opname)));
    }
}
