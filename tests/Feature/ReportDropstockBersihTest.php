<?php

use App\Enums\CuciEnum;
use App\Enums\LinenStatusEnum;
use App\Enums\RegisterEnum;
use App\Enums\RsStatusEnum;
use App\Models\DetailLinen;
use App\Models\JenisBahan;
use App\Models\JenisLinen;
use App\Models\Rs;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toBe('test_bka');

    $uniq = strtoupper(uniqid());
    $this->uniq = $uniq;
    $this->rs = Rs::create(['rs_nama' => 'RS DROP '.$uniq, 'rs_code' => 'DROP'.$uniq, 'rs_status' => RsStatusEnum::DEDICATED, 'rs_aktif' => 1]);
    $bahan = JenisBahan::create(['bahan_nama' => 'Katun DROP '.$uniq]);
    $supplier = Supplier::create(['supplier_nama' => 'Supplier DROP '.$uniq]);
    $this->admin = User::create(['name' => 'Admin DROP', 'email' => 'drop-'.$uniq.'@bka.test', 'password' => Hash::make('password'), 'role' => 'admin', 'verified_at' => now(), 'email_verified_at' => now()]);

    $this->jenisA = JenisLinen::create(['jenis_nama' => 'Seprai DROP A '.$uniq]);
    $this->jenisB = JenisLinen::create(['jenis_nama' => 'Handuk DROP B '.$uniq]);

    // Jenis report diambil dari pivot: A parstock 31, B belum diset (NULL).
    DB::table('rs_dan_jenis')->insert([
        ['rs_id' => $this->rs->rs_id, 'jenis_id' => $this->jenisA->jenis_id, 'parstock' => 31],
        ['rs_id' => $this->rs->rs_id, 'jenis_id' => $this->jenisB->jenis_id, 'parstock' => null],
    ]);

    // Detail untuk 10 RFID jenis A (status REGISTER: hanya jembatan
    // bersih.rfid -> jenis, hitungan bersih datang dari tabel bersih).
    $base = [
        'detail_id_rs' => $this->rs->rs_id, 'detail_id_jenis' => $this->jenisA->jenis_id,
        'detail_id_bahan' => $bahan->bahan_id, 'detail_id_supplier' => $supplier->supplier_id,
        'detail_status_cuci' => CuciEnum::CUCI, 'detail_status_register' => RegisterEnum::REGISTER,
        'detail_status_linen' => LinenStatusEnum::REGISTER, 'detail_status_kepemilikan' => RsStatusEnum::DEDICATED,
        'detail_created_by' => $this->admin->id,
    ];
    for ($i = 1; $i <= 10; $i++) {
        DetailLinen::create($base + ['detail_rfid' => 'DROP'.$i.'-'.$uniq]);
    }

    // Bersih jenis A: 7 di 2026-12-27, 3 di 2026-12-26, +1 REGISTER di 27 (tidak terhitung).
    $rows = [];
    for ($i = 1; $i <= 7; $i++) {
        $rows[] = ['bersih_rfid' => 'DROP'.$i.'-'.$uniq, 'bersih_status' => 'BERSIH', 'bersih_id_rs' => $this->rs->rs_id, 'bersih_report' => '2026-12-27', 'bersih_created_at' => now(), 'bersih_updated_at' => now()];
    }
    for ($i = 8; $i <= 10; $i++) {
        $rows[] = ['bersih_rfid' => 'DROP'.$i.'-'.$uniq, 'bersih_status' => 'BERSIH', 'bersih_id_rs' => $this->rs->rs_id, 'bersih_report' => '2026-12-26', 'bersih_created_at' => now(), 'bersih_updated_at' => now()];
    }
    $rows[] = ['bersih_rfid' => 'DROP1-'.$uniq, 'bersih_status' => 'REGISTER', 'bersih_id_rs' => $this->rs->rs_id, 'bersih_report' => '2026-12-27', 'bersih_created_at' => now(), 'bersih_updated_at' => now()];
    DB::table('bersih')->insert($rows);
});

function dropPrintHtml($test, array $params = []): string
{
    $res = $test->actingAs($test->admin)->get('report-dropstock-bersih/print?'.http_build_query($params));
    $res->assertOk();

    return $res->getContent();
}

/**
 * Satu hari (27): A awal 31, bersih 7, selisih -24.
 * B tampil dari pivot walau bersih 0 dan awal NULL.
 */
it('dropstock bersih satu hari menghitung bersih dari tabel bersih', function () {
    $html = dropPrintHtml($this, ['rs_id' => $this->rs->rs_id, 'start_rekap' => '2026-12-27', 'end_rekap' => '2026-12-27']);

    expect($html)->toContain('DROPSTOCK BERSIH')->toContain('STOCK AWAL')->toContain('STOCK BERSIH')->toContain('SELISIH STOCK');
    expect(substr_count($html, $this->jenisA->jenis_nama))->toBe(1);
    expect(substr_count($html, $this->jenisB->jenis_nama))->toBe(1);
    expect($html)->toContain('<td class="num">31</td>')
        ->toContain('<td class="num">7</td>')
        ->toContain('<td class="num">-24</td>');
});

/**
 * Rentang 26-27: A bersih 10, selisih 10-31 = -21.
 */
it('dropstock bersih rentang tanggal menjumlahkan bersih dalam periode', function () {
    $html = dropPrintHtml($this, ['rs_id' => $this->rs->rs_id, 'start_rekap' => '2026-12-26', 'end_rekap' => '2026-12-27']);

    expect($html)->toContain('<td class="num">10</td>')
        ->toContain('<td class="num">-21</td>');
});

it('dropstock bersih filter jenis hanya menampilkan jenis tersebut', function () {
    $html = dropPrintHtml($this, ['rs_id' => $this->rs->rs_id, 'jenis_id' => $this->jenisB->jenis_id, 'start_rekap' => '2026-12-27', 'end_rekap' => '2026-12-27']);

    // 2x: header print ("Jenis : ...") + satu baris tabel.
    expect(substr_count($html, $this->jenisB->jenis_nama))->toBe(2);
    expect($html)->not->toContain($this->jenisA->jenis_nama);
});
