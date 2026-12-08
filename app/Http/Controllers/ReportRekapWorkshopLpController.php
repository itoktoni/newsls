<?php

namespace App\Http\Controllers;

use App\Concerns\ControllerTrait;
use App\Enums\TransactionType;
use App\Http\Requests\GeneralRequest;
use App\Models\Rs;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Report Rekap Workshop LP — matriks jenis linen × ruangan dari `outstanding`.
 *
 * Baris = jenis linen, kolom = ruangan, sel = jumlah pcs di laundry.
 * RS dari outstanding_rs_scan. Filter: rs (wajib 1 RS seperti rekap lain),
 * status_transaksi, status_proses, range tanggal (outstanding_updated_at).
 * Agregasi GROUP BY di SQL sehingga ringan.
 *
 * Tanpa $this->model sehingga lolos authorize.
 */
class ReportRekapWorkshopLpController extends Controller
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
        // REMARK SEMENTARA (2026-12-08): RS opsional, kosong = semua RS.
        // $rs = Rs::where('rs_id', $validated['rs_id'])->firstOrFail();
        $rs = ! empty($validated['rs_id'])
            ? Rs::where('rs_id', $validated['rs_id'])->first()
            : null;

        return $this->views($this->template(), array_merge($this->share(), [
            'rs' => $rs,
            'start' => $validated['start'] ?? null,
            'end' => $validated['end'] ?? null,
            'filter' => $validated,
        ], $this->buildMatrix($validated)));
    }

    public function getExportExcel(Request $request)
    {
        set_time_limit(0);

        $validated = $this->validateFilter($request);
        // REMARK SEMENTARA (2026-12-08): RS opsional, kosong = semua RS.
        // $rs = Rs::where('rs_id', $validated['rs_id'])->firstOrFail();
        $rs = ! empty($validated['rs_id'])
            ? Rs::where('rs_id', $validated['rs_id'])->first()
            : null;

        $filename = 'rekap-workshop-lp-'.now()->format('Ymd-His').'.xls';

        return response()
            ->view($this->template('excel'), array_merge($this->share(), [
                'rs' => $rs,
                'start' => $validated['start'] ?? null,
                'end' => $validated['end'] ?? null,
                'filter' => $validated,
            ], $this->buildMatrix($validated)), 200, [
                'Content-Type' => 'application/vnd.ms-excel; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            ]);
    }

    protected function share($data = [])
    {
        $default = [
            'rsOptions' => User::rsOptions(),
            'statusOptions' => TransactionType::getOptions(),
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

    private function buildMatrix(array $filter): array
    {
        $rows = DB::table('outstanding')
            ->leftJoin('detail_linen', 'detail_linen.detail_rfid', '=', 'outstanding.outstanding_rfid')
            ->leftJoin('jenis_linen', 'jenis_linen.jenis_id', '=', 'detail_linen.detail_id_jenis')
            ->leftJoin('ruangan', 'ruangan.ruangan_id', '=', 'outstanding.outstanding_id_ruangan')
            // Catatan: tidak ada kolom outstanding_status_gudang di tabel outstanding,
            // dipakai outstanding_status_proses = 'GUDANG' sebagai filter gudang.
            ->where('outstanding.outstanding_status_proses', 'GUDANG')
            ->when(! empty($filter['rs_id']), fn ($q) => $q->where('outstanding.outstanding_rs_scan', (int) $filter['rs_id']))
            // REMARK SEMENTARA (2026-12-08): filter status/tanggal nonaktif.
            ->groupBy('detail_linen.detail_id_jenis', 'jenis_linen.jenis_nama', 'jenis_linen.jenis_berat', 'outstanding.outstanding_id_ruangan', 'ruangan.ruangan_nama')
            ->select([
                'detail_linen.detail_id_jenis as jenis_id',
                'jenis_linen.jenis_nama as jenis_nama',
                'jenis_linen.jenis_berat as jenis_berat',
                'outstanding.outstanding_id_ruangan as ruangan_id',
                'ruangan.ruangan_nama as ruangan_nama',
                DB::raw('COUNT(*) as qty'),
            ])
            ->get();

        $locations = [];
        $linens = [];
        $matrix = [];

        foreach ($rows as $row) {
            $locKey = $row->ruangan_id ?? 'null';
            $jenisKey = (string) ($row->jenis_id ?? 'null');

            $locations[$locKey] = $row->ruangan_nama ?? 'Belum Register';

            if (! isset($linens[$jenisKey])) {
                $linens[$jenisKey] = [
                    'nama' => $row->jenis_nama ?? 'Tanpa Jenis',
                    'berat' => (float) ($row->jenis_berat ?? 0),
                ];
            }

            $matrix[$jenisKey][$locKey] = ($matrix[$jenisKey][$locKey] ?? 0) + (int) $row->qty;
        }

        asort($locations);
        uasort($linens, fn ($a, $b) => strcmp($a['nama'], $b['nama']));

        $rowTotal = [];
        $rowKg = [];
        $colTotal = array_fill_keys(array_keys($locations), 0);
        $grandQty = 0;
        $grandKg = 0.0;

        foreach ($linens as $jenisKey => $linen) {
            $qty = array_sum($matrix[$jenisKey] ?? []);
            $kg = $qty * $linen['berat'];
            $rowTotal[$jenisKey] = $qty;
            $rowKg[$jenisKey] = $kg;
            $grandQty += $qty;
            $grandKg += $kg;

            foreach ($matrix[$jenisKey] ?? [] as $locKey => $cell) {
                $colTotal[$locKey] += $cell;
            }
        }

        return compact('locations', 'linens', 'matrix', 'rowTotal', 'rowKg', 'colTotal', 'grandQty', 'grandKg');
    }
}
