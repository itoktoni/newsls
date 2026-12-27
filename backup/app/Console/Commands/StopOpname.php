<?php

namespace App\Console\Commands;

use App\Dao\Enums\OpnameType;
use App\Dao\Enums\ProcessType;
use App\Dao\Models\Opname;
use App\Dao\Models\OpnameDetail;
use Illuminate\Console\Command;
use Plugins\History;

class StopOpname extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'opname:stop';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'This Commands To copy web frontend to vendor console';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        // Perbaikan OOM (fatal memory exhausted di server): versi lama
        // memuat SEMUA opname berakhir + SEMUA RFID detail-nya ke memori
        // sekaligus. Sekarang diproses per chunk dan hanya yang belum
        // Selesai, RFID ditulis per chunk — memori tetap datar berapa
        // pun besar backlog-nya.
        $stopped = 0;

        Opname::where(Opname::field_end(), '<', date('Y-m-d'))
            ->where(Opname::field_status(), '!=', OpnameType::Selesai)
            ->chunkById(100, function ($data) use (&$stopped) {
                $pluck = $data->pluck(Opname::field_primary(), Opname::field_primary());

                Opname::whereIn(Opname::field_primary(), $pluck)
                    ->update([
                        Opname::field_status() => OpnameType::Selesai,
                    ]);

                OpnameDetail::whereIn(OpnameDetail::field_opname(), $pluck)
                    ->select(OpnameDetail::field_rfid())
                    ->chunk(5000, function ($rows) {
                        History::bulk(
                            $rows->pluck(OpnameDetail::field_rfid()),
                            ProcessType::OpnameSelesai,
                            'Opname selesai'
                        );
                    });

                $stopped += $pluck->count();
            }, Opname::field_primary());

        $this->info("Opname selesai: {$stopped} opname ditandai selesai.");
        $this->info('The system has been check successfully!');
    }
}
