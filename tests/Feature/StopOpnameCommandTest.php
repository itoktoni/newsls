<?php

use App\Enums\OpnameStatusEnum;
use App\Models\Opname;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toBe('test_bka');

    $uniq = strtoupper(uniqid());
    $make = function (string $nama, mixed $selesai, mixed $status) use ($uniq) {
        return Opname::create([
            'opname_nama' => $nama.' '.$uniq,
            'opname_mulai' => now()->subDays(3)->format('Y-m-d'),
            'opname_selesai' => $selesai,
            'opname_status' => $status,
        ]);
    };

    $this->endedProses = $make('Berakhir Proses', now()->subDay()->format('Y-m-d'), OpnameStatusEnum::Proses);
    $this->endedDraft = $make('Berakhir Draft', now()->subDays(2)->format('Y-m-d'), 0);
    $this->endsToday = $make('Berakhir Hari Ini', now()->format('Y-m-d'), OpnameStatusEnum::Proses);
    $this->endsTomorrow = $make('Berakhir Besok', now()->addDay()->format('Y-m-d'), OpnameStatusEnum::Proses);
    $this->alreadyDone = $make('Sudah Selesai', now()->subDay()->format('Y-m-d'), OpnameStatusEnum::Selesai);

    foreach (['STOPA', 'STOPB'] as $rfid) {
        DB::table('opname_detail')->insert([
            'opname_detail_id_opname' => $this->endedProses->opname_id,
            'opname_detail_rfid' => $rfid.'-'.$uniq,
            'opname_detail_ketemu' => 1,
        ]);
    }
});

// Adopsi andalan opname:stop — opname yang opname_selesai-nya sudah
// lewat ditandai Selesai; yang periodenya belum lewat tidak disentuh.
// Idempoten: jalan kedua tidak menambah log / tidak mengubah apa pun.
it('opname:stop menandai opname berakhir selesai dan idempoten', function () {
    $logCount = fn (Opname $opname) => DB::table('activity_log')
        ->where('subject_type', Opname::class)
        ->where('subject_id', $opname->opname_id)
        ->where('log_name', 'OPNAME')
        ->count();

    Artisan::call('opname:stop');

    expect($this->endedProses->refresh()->opname_status)->toBe(OpnameStatusEnum::Selesai)
        ->and($this->endedDraft->refresh()->opname_status)->toBe(OpnameStatusEnum::Selesai)
        ->and($this->endsToday->refresh()->opname_status)->toBe(OpnameStatusEnum::Proses)
        ->and($this->endsTomorrow->refresh()->opname_status)->toBe(OpnameStatusEnum::Proses)
        ->and($this->alreadyDone->refresh()->opname_status)->toBe(OpnameStatusEnum::Selesai);

    expect($logCount($this->endedProses))->toBe(1)
        ->and($logCount($this->alreadyDone))->toBe(0);

    $log = DB::table('activity_log')
        ->where('subject_type', Opname::class)
        ->where('subject_id', $this->endedProses->opname_id)
        ->where('log_name', 'OPNAME')
        ->first();
    expect(json_decode($log->properties, true)['rfid_count'])->toBe(2);

    Artisan::call('opname:stop');

    expect($logCount($this->endedProses))->toBe(1)
        ->and($logCount($this->endedDraft))->toBe(1);
});
