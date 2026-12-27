<?php

namespace App\Console\Commands;

use App\Enums\LogType;
use App\Enums\OpnameStatusEnum;
use App\Models\Opname;
use App\Models\OpnameDetail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Stop Opname — tandai opname selesai otomatis berdasarkan periode.
 *
 * Adopsi andalan (backup/app/Console/Commands/StopOpname, `opname:stop`):
 * tiap jalan, opname yang `opname_selesai`-nya sudah lewat (sebelum hari
 * ini) dan statusnya belum Selesai diubah ke Selesai, lalu dicatat ke
 * activity_log. Versi legacy menulis History per RFID
 * (ProcessType::OpnameSelesai) — aplikasi sekarang tidak punya plugin
 * History, jadi dicatat sebagai satu entri OPNAME per opname.
 *
 * Idempoten: yang sudah berstatus Selesai dilewati, jadi aman dijalankan
 * berkali-kali (mis. terjadwal harian).
 *
 * Diproses per chunk (500 opname) dan detail hanya di-COUNT, tidak pernah
 * dimuat ke memori — versi legacy memuat semua opname + RFID berakhir
 * sekaligus dan kehabisan memori di server andalanrs.
 */
class StopOpname extends Command
{
    protected $signature = 'opname:stop';

    protected $description = 'Tandai opname selesai berdasarkan opname_selesai yang sudah lewat';

    public function handle(): int
    {
        $today = now()->toDateString();
        $now = now()->format('Y-m-d H:i:s');

        $stopped = 0;
        $rows = [];

        $flushLogs = function () use (&$rows) {
            if ($rows !== []) {
                DB::table('activity_log')->insert($rows);
                $rows = [];
            }
        };

        Opname::query()
            ->whereNotNull('opname_selesai')
            ->whereDate('opname_selesai', '<', $today)
            ->where(fn ($q) => $q->whereNull('opname_status')
                ->orWhere('opname_status', '!=', OpnameStatusEnum::Selesai))
            ->chunkById(500, function ($opnames) use (&$stopped, &$rows, $flushLogs, $now) {
                foreach ($opnames as $opname) {
                    $rfidCount = OpnameDetail::where('opname_detail_id_opname', $opname->opname_id)->count();

                    $opname->update(['opname_status' => OpnameStatusEnum::Selesai]);

                    $rows[] = [
                        'log_name' => LogType::OPNAME,
                        'description' => 'Opname selesai',
                        'event' => null,
                        'subject_type' => Opname::class,
                        'subject_id' => $opname->opname_id,
                        'causer_type' => null,
                        'causer_id' => null,
                        'attribute_changes' => '[]',
                        'properties' => json_encode(['rfid_count' => $rfidCount, 'by' => 'opname:stop']),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                    $stopped++;
                }

                $flushLogs();
            }, 'opname_id');

        $this->info('Opname selesai: '.$stopped.' opname ditandai selesai.');

        return self::SUCCESS;
    }
}
