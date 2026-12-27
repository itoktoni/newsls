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
    $this->rs = Rs::create(['rs_nama' => 'RS SUM '.$uniq, 'rs_code' => 'SUM'.$uniq, 'rs_status' => RsStatusEnum::DEDICATED, 'rs_aktif' => 1]);
    $this->bahan = JenisBahan::create(['bahan_nama' => 'Katun SUM '.$uniq]);
    $this->supplier = Supplier::create(['supplier_nama' => 'Supplier SUM '.$uniq]);
    $this->admin = User::create(['name' => 'Admin SUM', 'email' => 'sum-'.$uniq.'@bka.test', 'password' => Hash::make('password'), 'role' => 'admin', 'verified_at' => now(), 'email_verified_at' => now()]);

    $this->jenisA = JenisLinen::create(['jenis_nama' => 'Seprai SUM A '.$uniq]);
    $this->jenisB = JenisLinen::create(['jenis_nama' => 'Handuk SUM B '.$uniq]);
    $this->jenisC = JenisLinen::create(['jenis_nama' => 'Sprei SUM C '.$uniq]);

    // Stock awal dari pivot rs_dan_jenis: A diset, B belum (NULL), C nol.
    DB::table('rs_dan_jenis')->insert([
        ['rs_id' => $this->rs->rs_id, 'jenis_id' => $this->jenisA->jenis_id, 'parstock' => 31],
        ['rs_id' => $this->rs->rs_id, 'jenis_id' => $this->jenisB->jenis_id, 'parstock' => null],
        ['rs_id' => $this->rs->rs_id, 'jenis_id' => $this->jenisC->jenis_id, 'parstock' => 0],
    ]);

    $base = [
        'detail_id_rs' => $this->rs->rs_id, 'detail_id_bahan' => $this->bahan->bahan_id,
        'detail_id_supplier' => $this->supplier->supplier_id, 'detail_status_cuci' => CuciEnum::CUCI,
        'detail_status_register' => RegisterEnum::REGISTER, 'detail_status_linen' => LinenStatusEnum::REGISTER,
        'detail_status_kepemilikan' => RsStatusEnum::DEDICATED,
        'detail_created_by' => $this->admin->id,
    ];

    // A: 7 detail (stock tersedia), B: 0 detail, C: 5 detail.
    for ($i = 1; $i <= 7; $i++) {
        DetailLinen::create($base + ['detail_rfid' => 'SUMA'.$i.'-'.$uniq, 'detail_id_jenis' => $this->jenisA->jenis_id]);
    }
    for ($i = 1; $i <= 5; $i++) {
        DetailLinen::create($base + ['detail_rfid' => 'SUMC'.$i.'-'.$uniq, 'detail_id_jenis' => $this->jenisC->jenis_id]);
    }

    DB::table('config_linen')->insert(
        collect(range(1, 7))->map(fn ($i) => ['detail_rfid' => 'SUMA'.$i.'-'.$uniq, 'rs_id' => $this->rs->rs_id])->all()
    );
});

function sumPrintHtml($test, array $params = []): string
{
    $res = $test->actingAs($test->admin)->get('report-summary-linen/print?'.http_build_query($params));
    $res->assertOk();

    return $res->getContent();
}

/**
 * Baris dari pivot rs_dan_jenis: B tampil walau 0 detail.
 * A: awal 31, tersedia 7, selisih -24. C: awal 0, tersedia 5, selisih 5.
 * Footer: awal 31, tersedia 12, selisih -19 (B tidak dihitung).
 */
it('summary linen menampilkan stock awal tersedia dan selisih dari pivot', function () {
    $html = sumPrintHtml($this, ['rs_id' => $this->rs->rs_id]);

    expect($html)->toContain('STOCK AWAL')->toContain('STOCK TERSEDIA')->toContain('SELISIH STOCK')
        ->not->toContain('<th>TOTAL</th>');

    expect(substr_count($html, $this->jenisA->jenis_nama))->toBe(1);
    expect(substr_count($html, $this->jenisB->jenis_nama))->toBe(1);
    expect(substr_count($html, $this->jenisC->jenis_nama))->toBe(1);

    expect($html)->toContain('<td class="num">31</td>')
        ->toContain('<td class="num">7</td>')
        ->toContain('<td class="num">-24</td>')
        ->toContain('<td class="num">5</td>')
        ->toContain('<td class="num">12</td>')
        ->toContain('<td class="num">-19</td>');
});

it('summary linen filter jenis hanya menampilkan jenis tersebut', function () {
    $html = sumPrintHtml($this, ['rs_id' => $this->rs->rs_id, 'jenis_id' => $this->jenisB->jenis_id]);

    // 2x: header print ("Jenis : ...") + satu baris tabel.
    expect(substr_count($html, $this->jenisB->jenis_nama))->toBe(2);
    expect($html)->not->toContain($this->jenisA->jenis_nama);
    expect($html)->not->toContain($this->jenisC->jenis_nama);
});
