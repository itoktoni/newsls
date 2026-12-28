<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\BuildsOpnameReports;
use Illuminate\Http\Request;

/**
 * Report Rekap Opname — per jenis: Stock Awal (parstock `rs_dan_jenis`
 * RS opname, tampil sekali) lalu per tanggal dalam periode opname:
 * SO per tanggal itu saja (ketemu saat scan pada hari tsb, tidak
 * kumulatif) dan selisih Stock Awal - SO tanggal itu. Tanggal tanpa
 * ketemu dikosongkan.
 * Adopsi andalan ReportRekapOpnameController + ViewOpname.
 */
class ReportRekapOpnameController extends Controller
{
    use BuildsOpnameReports;

    public function getTable(Request $request)
    {
        return view('pages.report-rekap-opname.table', $this->reportShare());
    }

    public function getPrint(Request $request)
    {
        set_time_limit(0);

        return view('pages.report-rekap-opname.print', $this->reportShare($this->rekapData($request)));
    }

    public function getExportExcel(Request $request)
    {
        set_time_limit(0);

        return $this->reportExport('pages.report-rekap-opname.print', $this->rekapData($request), 'rekap-opname-'.now()->format('Ymd-His').'.xls');
    }

    private function rekapData(Request $request): array
    {
        $opname = $this->reportOpname($request);
        $jenisId = $request->input('jenis_id');
        // Matriks dihitung agregasi DB per jenis x tanggal — print tidak
        // lagi memuat seluruh baris opname_detail ke memori.
        $matrix = $this->reportRekapMatrix($opname, ! empty($jenisId) ? (int) $jenisId : null);

        return [
            'opname' => $opname,
            'dates' => $matrix['dates'],
            'linens' => $matrix['linens'],
            'saParstock' => $matrix['saParstock'],
            'so' => $matrix['so'],
        ];
    }
}
