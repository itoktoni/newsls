<?php

use App\Enums\RsStatusEnum;
use App\Models\JenisLinen;
use App\Models\Rs;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toBe('test_bka');

    $uniq = strtoupper(uniqid());
    $this->rs = Rs::create(['rs_nama' => 'RS PST '.$uniq, 'rs_code' => 'PST'.$uniq, 'rs_status' => RsStatusEnum::DEDICATED, 'rs_aktif' => 1]);
    $this->admin = User::create(['name' => 'Admin PST', 'email' => 'pst-'.$uniq.'@bka.test', 'password' => Hash::make('password'), 'role' => 'admin', 'verified_at' => now(), 'email_verified_at' => now()]);
    DB::table('rs_dan_user')->insert(['user_id' => $this->admin->id, 'rs_id' => $this->rs->rs_id]);

    $this->jenisA = JenisLinen::create(['jenis_nama' => 'Seprai PST A '.$uniq]);
    $this->jenisB = JenisLinen::create(['jenis_nama' => 'Handuk PST B '.$uniq]);
    DB::table('rs_dan_jenis')->insert([
        ['rs_id' => $this->rs->rs_id, 'jenis_id' => $this->jenisA->jenis_id, 'parstock' => 10],
        ['rs_id' => $this->rs->rs_id, 'jenis_id' => $this->jenisB->jenis_id, 'parstock' => 9],
    ]);
});

// Regresi: input parstock dirender dua kali (desktop + mobile) dengan
// nama sama; yang terakhir menang saat submit. Halaman wajib membawa
// script sinkronisasi nilai antar input kembar, dan POST menyimpan nilai.
it('halaman parstock punya sinkronisasi input kembar dan POST menyimpan', function () {
    $page = $this->actingAs($this->admin)->get('/rs/parstock/'.$this->rs->rs_id);
    $page->assertOk()->assertSee('parstockSync', false);

    $parstockOf = fn (JenisLinen $jenis) => DB::table('rs_dan_jenis')
        ->where('rs_id', $this->rs->rs_id)->where('jenis_id', $jenis->jenis_id)->value('parstock');

    // Submit seperti browser setelah sinkron: A diedit 10 -> 123, B dikosongkan.
    $this->actingAs($this->admin)->post('/rs/parstock/'.$this->rs->rs_id, [
        'parstock' => [
            $this->jenisA->jenis_id => '123',
            $this->jenisB->jenis_id => '',
        ],
    ])->assertRedirect();

    expect($parstockOf($this->jenisA))->toBe(123)
        ->and($parstockOf($this->jenisB))->toBeNull();
});
