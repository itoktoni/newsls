<?php

namespace App\Http\Controllers;

use App\Concerns\ControllerTrait;
use App\Enums\CuciEnum;
use App\Enums\RegisterEnum;
use App\Http\Requests\GeneralRequest;
use App\Models\JenisLinen;
use App\Models\Rs;
use App\Models\Ruangan;
use App\Models\User;
use App\Models\WebsiteSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PDO;

/**
 * Report Register Linen — adopsi andalan ReportRegisterLinenController.
 *
 * List linen yang diregister (detail_created_at) + filter RS/jenis/
 * ruangan/cuci/status register. getPrint selalu HTML (streamed
 * cursor unbuffered), export via getExportExcel streaming chunk 1000.
 *
 * Tanpa $this->model sehingga lolos authorize.
 */
class ReportRegisterLinenController extends Controller
{
    use ControllerTrait;

    public function getTable(GeneralRequest $request)
    {
        // Hanya form filter — hasil dibuka di getPrint (tab baru).
        return $this->views($this->template(), $this->share());
    }

    public function getPrint(Request $request)
    {
        set_time_limit(0);

        $validated = $this->validateRegister($request);
        $query = $this->registerBaseQuery($validated);

        $rs = ! empty($validated['rs_id'])
            ? Rs::where('rs_id', $validated['rs_id'])->first()
            : null;
        $rsNama = $rs->rs_nama ?? 'Semua Rumah Sakit';
        $logoUrl = WebsiteSetting::fileUrl(config('website.logo'));
        $periode = (formatDate($validated['start_date'] ?? null) ?? '-')
            .' - '.(formatDate($validated['end_date'] ?? null) ?? '-');
        $exportUrl = route('report-register-linen.getExportExcel', $request->query());
        $lokasi = config('app.location');
        $operator = auth()->user()->name ?? '';

        // Tampilkan selalu HTML — jangan alihkan otomatis ke download.
        // ponytail: tanpa filter tanggal satu RS bisa 100k+ baris
        // (rs_id=85 = 116k baris) — ->get() tembus memory_limit 128MB
        // prod. Stream per baris via cursor unbuffered: sekali jalan,
        // memori tetap. Offset chunk (gaya export) scan ulang tiap
        // 1000 baris hingga 25x lebih lambat pada data sebesar ini.
        return response()->stream(function () use ($query, $rsNama, $logoUrl, $periode, $exportUrl, $lokasi, $operator) {
            echo '<!DOCTYPE html><html lang="id"><head><meta charset="UTF-8">'
                .'<title>DETAIL REGISTER LINEN - '.e($rsNama).'</title><style>'
                .'body { font-family: Arial, Helvetica, sans-serif; font-size: 11px; color: #000; margin: 20px; }'
                .'.header { width: 100%; border: 0; margin-bottom: 10px; }'
                .'.header h3 { margin: 2px 0; white-space: nowrap; }'
                .'.header td { white-space: nowrap; }'
                .'table.data { width: 100%; border-collapse: collapse; border-spacing: 0; }'
                .'table.data th, table.data td { border: 1px solid #000; padding: 4px 6px; white-space: nowrap; }'
                .'table.data thead th { background: #eee; text-align: left; }'
                .'.footer { width: 100%; margin-top: 20px; border: 0; }'
                .'.print-date, .print-person { text-align: right; }'
                .'.no-print { margin-bottom: 12px; }'
                .'@media print { .no-print { display: none !important; } }'
                .'</style></head><body>';
            echo '<div class="no-print" style="position:fixed;bottom:16px;right:16px;z-index:9999;display:flex;gap:8px;">'
                .'<button onclick="window.print()" style="padding:8px 20px;font-size:14px;cursor:pointer;box-shadow:0 2px 8px rgba(0,0,0,.2);">Cetak / Simpan PDF</button>'
                .'<a href="'.e($exportUrl).'" style="padding:8px 20px;font-size:14px;cursor:pointer;box-shadow:0 2px 8px rgba(0,0,0,.2);background:#16a34a;color:#fff;text-decoration:none;font-family:Arial,Helvetica,sans-serif;">Export Excel</a>'
                .'</div>';
            echo '<table class="header"><tr><td style="vertical-align:middle;">'
                .'<h3><b>DETAIL REGISTER LINEN</b></h3>'
                .'<h3>RUMAH SAKIT : '.e($rsNama).'</h3>'
                .'<h3>Periode : '.e($periode).'</h3></td>'
                .'<td style="width:100px;min-width:100px;text-align:right;vertical-align:middle;">';
            if ($logoUrl) {
                echo '<img src="'.e($logoUrl).'" alt="Logo" style="display:block;margin-left:auto;width:90px;max-width:90px;height:auto;max-height:60px;object-fit:contain;">';
            }
            echo '</td></tr></table><br>';
            echo '<div class="table-responsive" id="table_data"><table class="data"><thead><tr>'
                .'<th width="1">No.</th><th>NO. RFID</th><th>NO. REGISTER</th><th>LINEN</th><th>RUMAH SAKIT</th>'
                .'<th>RUANGAN</th><th>CUCI/RENTAL</th><th>STATUS REGISTRASI</th>'
                .'<th>TANGGAL REGISTER</th><th>OPERATOR</th><th>NOTES</th>'
                .'</tr></thead><tbody>';

            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                DB::connection()->getPdo()->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
            }

            $no = 0;
            foreach ($query->orderBy('detail_linen.detail_created_at')->orderBy('detail_linen.detail_rfid')->cursor() as $table) {
                $no++;
                echo '<tr><td>'.$no.'</td>'
                    .'<td>'.e($table->detail_rfid).'</td>'
                    .'<td>'.e($table->detail_no_register ?? '-').'</td>'
                    .'<td>'.e($table->jenis_nama ?? '-').'</td>'
                    .'<td>'.e($table->pemilik_filter_nama ?? $table->pemilik_nama ?? $table->rs_holder_nama ?? '-').'</td>'
                    .'<td>'.e($table->ruangan_nama ?? '-').'</td>'
                    .'<td>'.e($table->detail_status_cuci ?? '-').'</td>'
                    .'<td>'.e($table->detail_status_register ?? '-').'</td>'
                    .'<td>'.e(formatDate($table->detail_created_at) ?? '-').'</td>'
                    .'<td>'.e($table->operator_nama ?? '-').'</td>'
                    .'<td>'.e($table->detail_deskripsi ?? '-').'</td></tr>';
                if ($no % 1000 === 0) {
                    flush();
                }
            }

            if ($no === 0) {
                echo '<tr><td colspan="11" style="text-align:center;">Tidak ada data.</td></tr>';
            }

            echo '</tbody></table></div>';
            echo '<table class="footer"><tr><td colspan="2" class="print-date">'.e($lokasi).', '.date('d F Y').'</td></tr>'
                .'<tr><td colspan="2" class="print-person">'.e($operator).'</td></tr></table>';
            echo '</body></html>';
        }, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    public function getExportExcel(Request $request)
    {
        set_time_limit(0);

        $validated = $this->validateRegister($request);

        $rs = ! empty($validated['rs_id'])
            ? Rs::where('rs_id', $validated['rs_id'])->first()
            : null;
        $rsNama = $rs->rs_nama ?? 'Semua Rumah Sakit';
        $logoUrl = WebsiteSetting::fileUrl(config('website.logo'));
        $logoAbs = $logoUrl ? url($logoUrl) : null;
        $periode = (formatDate($validated['start_date'] ?? null) ?? '-')
            .' - '.(formatDate($validated['end_date'] ?? null) ?? '-');

        $filename = 'register-linen-'.now()->format('Ymd-His').'.xls';

        return response()->streamDownload(function () use ($validated, $rsNama, $logoAbs, $periode) {
            echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel">';
            echo '<head><meta charset="UTF-8"></head><body>';
            echo '<table><tr><td colspan="9"><b>DETAIL REGISTER LINEN</b><br><b>RUMAH SAKIT : '.e($rsNama).'</b><br><b>Periode : '.e($periode).'</b></td>';
            echo '<td colspan="2" style="text-align:right;">';
            if ($logoAbs) {
                echo '<img src="'.e($logoAbs).'" alt="Logo" height="60" width="90">';
            }
            echo '</td></tr></table><br>';
            echo '<table border="1"><thead><tr>'
                .'<th>No.</th><th>NO. RFID</th><th>NO. REGISTER</th><th>LINEN</th><th>RUMAH SAKIT</th>'
                .'<th>RUANGAN</th><th>CUCI/RENTAL</th><th>STATUS REGISTRASI</th>'
                .'<th>TANGGAL REGISTER</th><th>OPERATOR</th><th>NOTES</th>'
                .'</tr></thead><tbody>';

            $no = 0;
            $this->registerBaseQuery($validated)
                ->orderBy('detail_linen.detail_created_at')
                ->chunk(1000, function ($rows) use (&$no) {
                    foreach ($rows as $table) {
                        $no++;
                        echo '<tr><td>'.$no.'</td>'
                            .'<td>'.e($table->detail_rfid).'</td>'
                            .'<td>'.e($table->detail_no_register ?? '-').'</td>'
                            .'<td>'.e($table->jenis_nama ?? '-').'</td>'
                            .'<td>'.e($table->pemilik_filter_nama ?? $table->pemilik_nama ?? $table->rs_holder_nama ?? '-').'</td>'
                            .'<td>'.e($table->ruangan_nama ?? '-').'</td>'
                            .'<td>'.e($table->detail_status_cuci ?? '-').'</td>'
                            .'<td>'.e($table->detail_status_register ?? '-').'</td>'
                            .'<td>'.e(formatDate($table->detail_created_at) ?? '-').'</td>'
                            .'<td>'.e($table->operator_nama ?? '-').'</td>'
                            .'<td>'.e($table->detail_deskripsi ?? '-').'</td></tr>';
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
            'rsOptions' => User::rsOptions(),
            'ruanganOptions' => Ruangan::orderBy('ruangan_nama')->pluck('ruangan_nama', 'ruangan_id')->all(),
            'jenisOptions' => JenisLinen::orderBy('jenis_nama')->pluck('jenis_nama', 'jenis_id')->all(),
            'cuciOptions' => CuciEnum::getOptions(),
            'registerOptions' => RegisterEnum::getOptions(),
            'ruanganByRs' => DB::table('rs_dan_ruangan')->select('rs_id', 'ruangan_id')->get()
                ->groupBy('rs_id')->map(fn ($g) => $g->pluck('ruangan_id')->all())->all(),
            'jenisByRs' => DB::table('rs_dan_jenis')->select('rs_id', 'jenis_id')->get()
                ->groupBy('rs_id')->map(fn ($g) => $g->pluck('jenis_id')->all())->all(),
        ];

        return array_merge($default, $data);
    }

    private function validateRegister(Request $request): array
    {
        return $request->validate([
            'rs_id' => 'nullable|integer|exists:rs,rs_id',
            'jenis_id' => 'nullable|integer|exists:jenis_linen,jenis_id',
            'ruangan_id' => 'nullable|integer|exists:ruangan,ruangan_id',
            'status_cuci' => 'nullable|string',
            'status_register' => 'nullable|string',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
        ]);
    }

    /**
     * Satu baris per RFID: pemilik (MASTER config_linen, bisa banyak RS)
     * digabung via subquery GROUP_CONCAT — tanpa join yang menggandakan
     * baris untuk linen GROUP. Filter RS cocok bila RS = pemegang
     * (detail_id_rs) ATAU salah satu pemilik (EXISTS config_linen).
     * Bila ada filter RS, `pemilik_filter_nama` = nama RS terfilter bila
     * ia pemilik di config — tampilan memprioritaskannya agar kolom RS
     * hanya menulis RS yang difilter, bukan semua pemilik.
     */
    private function registerBaseQuery(array $filter)
    {
        // ponytail: pola yang sama dipakai DetailLinenController::getData —
        // subquery korelasi supaya tetap satu baris per RFID.
        $isSqlite = DB::connection()->getDriverName() === 'sqlite';
        $concat = $isSqlite
            ? "group_concat(rs.rs_nama, ', ')"
            : 'GROUP_CONCAT(rs.rs_nama ORDER BY rs.rs_nama SEPARATOR ", ")';
        $pemilik = DB::table('config_linen')
            ->selectRaw($concat)
            ->join('rs', 'rs.rs_id', '=', 'config_linen.rs_id')
            ->whereColumn('config_linen.detail_rfid', 'detail_linen.detail_rfid');

        $query = DB::table('detail_linen')
            ->leftJoin('jenis_linen', 'jenis_linen.jenis_id', '=', 'detail_linen.detail_id_jenis')
            ->leftJoin('ruangan', 'ruangan.ruangan_id', '=', 'detail_linen.detail_id_ruangan')
            ->leftJoin('rs as rs_holder', 'rs_holder.rs_id', '=', 'detail_linen.detail_id_rs')
            ->leftJoin('users', 'users.id', '=', 'detail_linen.detail_created_by');

        $this->applyRegisterRsFilter($query, $filter['rs_id'] ?? null);

        $select = [
            'detail_linen.detail_rfid',
            'detail_linen.detail_no_register',
            'detail_linen.detail_deskripsi',
            'detail_linen.detail_status_cuci',
            'detail_linen.detail_status_register',
            'detail_linen.detail_created_at',
            'jenis_linen.jenis_nama as jenis_nama',
            'pemilik_nama' => $pemilik,
            'rs_holder.rs_nama as rs_holder_nama',
            'ruangan.ruangan_nama as ruangan_nama',
            'users.name as operator_nama',
        ];

        if (! empty($filter['rs_id'])) {
            $select['pemilik_filter_nama'] = DB::table('config_linen')
                ->select('rs.rs_nama')
                ->join('rs', 'rs.rs_id', '=', 'config_linen.rs_id')
                ->whereColumn('config_linen.detail_rfid', 'detail_linen.detail_rfid')
                ->where('config_linen.rs_id', (int) $filter['rs_id'])
                ->limit(1);
        }

        return $query
            ->when(! empty($filter['jenis_id']), fn ($q) => $q->where('detail_linen.detail_id_jenis', $filter['jenis_id']))
            ->when(! empty($filter['ruangan_id']), fn ($q) => $q->where('detail_linen.detail_id_ruangan', $filter['ruangan_id']))
            ->when(! empty($filter['status_cuci']), fn ($q) => $q->where('detail_linen.detail_status_cuci', $filter['status_cuci']))
            ->when(! empty($filter['status_register']), fn ($q) => $q->where('detail_linen.detail_status_register', $filter['status_register']))
            ->when(! empty($filter['start_date']), fn ($q) => $q->whereDate('detail_linen.detail_created_at', '>=', $filter['start_date']))
            ->when(! empty($filter['end_date']), fn ($q) => $q->whereDate('detail_linen.detail_created_at', '<=', $filter['end_date']))
            ->select($select);
    }

    /**
     * Filter RS: RS = pemegang (detail_id_rs) ATAU salah satu pemilik
     * (EXISTS config_linen) — tanpa join supaya RFID tidak ganda.
     * Tanpa rs_id: batasi ke RS milik user (admin/developer = semua).
     */
    private function applyRegisterRsFilter($query, mixed $rsId): void
    {
        $ownerExists = function ($q) use ($rsId) {
            $q->select(DB::raw(1))->from('config_linen')
                ->whereColumn('config_linen.detail_rfid', 'detail_linen.detail_rfid')
                ->where('config_linen.rs_id', (int) $rsId);
        };

        if ($rsId !== null && $rsId !== '') {
            User::ensureRsAccess((int) $rsId);
            $query->where(function ($q) use ($rsId, $ownerExists) {
                $q->where('detail_linen.detail_id_rs', (int) $rsId)
                    ->orWhereExists($ownerExists);
            });

            return;
        }

        $ids = User::allowedRsIds();
        if ($ids === null) {
            return;
        }
        $query->where(function ($q) use ($ids) {
            $q->whereIn('detail_linen.detail_id_rs', $ids)
                ->orWhereExists(function ($e) use ($ids) {
                    $e->select(DB::raw(1))->from('config_linen')
                        ->whereColumn('config_linen.detail_rfid', 'detail_linen.detail_rfid')
                        ->whereIn('config_linen.rs_id', $ids);
                });
        });
    }
}
