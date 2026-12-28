<?php

namespace App\Http\Controllers;

use App\Enums\TransactionType;
use App\Http\Controllers\Concerns\BuildsOpnameReports;
use Illuminate\Http\Request;

/**
 * Hilang Warehouse — ketemu=0 dan bukan BERSIH (masih di laundry/warehouse).
 * Adopsi andalan ReportOpnameHilangWarehouseController.
 */
class ReportOpnameHilangWarehouseController extends Controller
{
    use BuildsOpnameReports;

    public function getTable(Request $request)
    {
        return view('pages.report-opname-hilang-warehouse.table', $this->reportShare());
    }

    public function getPrint(Request $request)
    {
        set_time_limit(0);
        $opname = $this->reportOpname($request);
        $details = $this->reportDetails($opname, fn ($q) => $q
            ->where('opname_detail_ketemu', 0)
            ->where(fn ($q) => $q
                ->whereNull('opname_detail_transaksi')
                ->orWhere('opname_detail_transaksi', '!=', TransactionType::BERSIH)));

        return view('pages.report-opname-hilang-warehouse.print', $this->reportShare([
            'opname' => $opname,
            'details' => $details,
            'data' => $details,
        ]));
    }

    public function getExportExcel(Request $request)
    {
        set_time_limit(0);
        $opname = $this->reportOpname($request);
        $details = $this->reportDetails($opname, fn ($q) => $q
            ->where('opname_detail_ketemu', 0)
            ->where(fn ($q) => $q
                ->whereNull('opname_detail_transaksi')
                ->orWhere('opname_detail_transaksi', '!=', TransactionType::BERSIH)));

        return $this->reportExport('pages.report-opname-hilang-warehouse.print', [
            'opname' => $opname,
            'details' => $details,
            'data' => $details,
        ], 'opname-hilang-warehouse-'.now()->format('Ymd-His').'.xls');
    }
}
