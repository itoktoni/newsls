<?php

use App\Actions\CaptureOpnameAction;
use App\Enums\CuciEnum;
use App\Enums\LinenStatusEnum;
use App\Enums\RegisterEnum;
use App\Enums\RsStatusEnum;
use App\Models\DetailLinen;
use App\Models\JenisBahan;
use App\Models\JenisLinen;
use App\Models\Opname;
use App\Models\Rs;
use App\Models\Ruangan;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toBe('test_bka');

    $uniq = strtoupper(uniqid());
    $this->uniq = $uniq;
    $this->rs = Rs::create(['rs_nama' => 'RS REKAP '.$uniq, 'rs_code' => 'RK'.$uniq, 'rs_status' => RsStatusEnum::DEDICATED, 'rs_aktif' => 1]);
    $this->ruangan = Ruangan::create(['ruangan_nama' => 'Ruang REKAP '.$uniq, 'ruangan_code' => 'RK'.$uniq]);
    $this->bahan = JenisBahan::create(['bahan_nama' => 'Katun REKAP '.$uniq]);
    $this->supplier = Supplier::create(['supplier_nama' => 'Supplier REKAP '.$uniq]);
    $this->admin = User::create(['name' => 'Admin REKAP', 'email' => 'rekap-'.$uniq.'@bka.test', 'password' => Hash::make('password'), 'role' => 'admin', 'verified_at' => now(), 'email_verified_at' => now()]);
    DB::table('rs_dan_ruangan')->insert(['rs_id' => $this->rs->rs_id, 'ruangan_id' => $this->ruangan->ruangan_id]);
    DB::table('rs_dan_user')->insert(['user_id' => $this->admin->id, 'rs_id' => $this->rs->rs_id]);

    $this->jenisA = JenisLinen::create(['jenis_nama' => 'Seprai REKAP A '.$uniq]);
    $this->jenisB = JenisLinen::create(['jenis_nama' => 'Handuk REKAP B '.$uniq]);
    $this->jenisC = JenisLinen::create(['jenis_nama' => 'Sprei REKAP C '.$uniq]);
    $this->jenisD = JenisLinen::create(['jenis_nama' => 'Kelambu REKAP D '.$uniq]);

    // Stock Awal dari pivot: A diset 31, B belum (NULL), C nol, D tak ada di pivot.
    DB::table('rs_dan_jenis')->insert([
        ['rs_id' => $this->rs->rs_id, 'jenis_id' => $this->jenisA->jenis_id, 'parstock' => 31],
        ['rs_id' => $this->rs->rs_id, 'jenis_id' => $this->jenisB->jenis_id, 'parstock' => null],
        ['rs_id' => $this->rs->rs_id, 'jenis_id' => $this->jenisC->jenis_id, 'parstock' => 0],
    ]);

    // Periode opname 3 hari: 26–28 Desember 2026.
    $this->opname = Opname::create([
        'opname_nama' => 'Opname REKAP '.$uniq,
        'opname_mulai' => '2026-12-26',
        'opname_selesai' => '2026-12-28',
        'opname_id_rs' => $this->rs->rs_id,
        'opname_status' => 1,
        'opname_created_by' => $this->admin->id,
    ]);
});

function rekapDetail($test, string $rfid, JenisLinen $jenis, ?string $waktu, int $ketemu): void
{
    DetailLinen::create([
        'detail_rfid' => $rfid,
        'detail_id_rs' => $test->rs->rs_id,
        'detail_id_ruangan' => $test->ruangan->ruangan_id,
        'detail_id_jenis' => $jenis->jenis_id,
        'detail_id_bahan' => $test->bahan->bahan_id,
        'detail_id_supplier' => $test->supplier->supplier_id,
        'detail_status_cuci' => CuciEnum::CUCI,
        'detail_status_register' => RegisterEnum::REGISTER,
        'detail_status_linen' => LinenStatusEnum::REGISTER,
        'detail_status_kepemilikan' => RsStatusEnum::DEDICATED,
        'detail_created_by' => $test->admin->id,
    ]);
    DB::table('opname_detail')->insert([
        'opname_detail_id_opname' => $test->opname->opname_id,
        'opname_detail_rfid' => $rfid,
        'opname_detail_waktu' => $waktu,
        'opname_detail_ketemu' => $ketemu,
    ]);
}

function rekapPrintHtml($test, array $params = []): string
{
    $params += ['opname_id' => $test->opname->opname_id];
    $res = $test->actingAs($test->admin)->get('report-rekap-opname/print?'.http_build_query($params));
    $res->assertOk();

    return $res->getContent();
}

/**
 * Layout: Jenis | STOCK AWAL (sekali) | per tanggal SO + Selisih
 * (SO - Stock Awal tanggal itu). SO per tanggal saja (non-kumulatif):
 * hanya ketemu yang bertanggal tepat pada kolom itu; tanggal tanpa
 * ketemu dikosongkan (bukan 0, bukan terbawa dari hari sebelumnya).
 * Periode 26–28/12/2026.
 * A: awal 31, ketemu h1=2 h2=2 h3=1 → SO 2/2/1, selisih -29/-29/-30.
 * B: awal NULL → '-', ketemu h2=1 → SO -/1/-, selisih -/'-'/-.
 * C: awal 0 tanpa detail → SO & selisih kosong semua tanggal.
 * D: tanpa pivot → awal '-', ketemu h1=2 → SO 2/-/- , selisih '-'.
 * Footer: awal 31; SO 4/3/1; selisih -29/-29/-30.
 */
it('rekap opname menampilkan stock awal sekali dan SO selisih per tanggal', function () {
    $u = $this->uniq;
    foreach (['2026-12-26 08:00:00', '2026-12-26 09:00:00'] as $i => $w) {
        rekapDetail($this, "REKAPA{$i}-{$u}", $this->jenisA, $w, 1);
    }
    foreach (['2026-12-27 08:00:00', '2026-12-27 09:00:00'] as $i => $w) {
        rekapDetail($this, "REKAPAA{$i}-{$u}", $this->jenisA, $w, 1);
    }
    rekapDetail($this, "REKAPAB-{$u}", $this->jenisA, '2026-12-28 08:00:00', 1);
    rekapDetail($this, "REKAPAC-{$u}", $this->jenisA, '2026-12-26 08:00:00', 0);
    rekapDetail($this, "REKAPAD-{$u}", $this->jenisA, null, 0);

    rekapDetail($this, "REKAPB-{$u}", $this->jenisB, '2026-12-27 08:00:00', 1);
    rekapDetail($this, "REKAPBB-{$u}", $this->jenisB, '2026-12-26 08:00:00', 0);

    rekapDetail($this, "REKAPDA-{$u}", $this->jenisD, '2026-12-26 08:00:00', 1);
    rekapDetail($this, "REKPDB-{$u}", $this->jenisD, '2026-12-26 09:00:00', 1);
    rekapDetail($this, "REKPDC-{$u}", $this->jenisD, '2026-12-27 08:00:00', 0);

    $html = rekapPrintHtml($this);

    expect($html)->toContain('REKAP OPNAME')->toContain('Stock Awal : Parstock')
        ->toContain('26/12/2026')->toContain('27/12/2026')->toContain('28/12/2026');

    // Stock Awal tampil sekali; header SO/Selisih per tanggal (3x).
    expect(substr_count($html, 'STOCK AWAL'))->toBe(1)
        ->and(substr_count($html, '<th class="num">SO</th>'))->toBe(3)
        ->and(substr_count($html, '<th class="num">Selisih</th>'))->toBe(3);

    expect(substr_count($html, $this->jenisA->jenis_nama))->toBe(1);
    expect(substr_count($html, $this->jenisB->jenis_nama))->toBe(1);
    expect(substr_count($html, $this->jenisC->jenis_nama))->toBe(1);
    expect(substr_count($html, $this->jenisD->jenis_nama))->toBe(1);

    // A: stock awal 31, SO per hari 2/2/1, selisih -29/-29/-30
    // (SO hari itu - 31; tidak kumulatif).
    expect($html)->toContain('<td class="num">31</td>')
        ->toContain('<td class="num">-29</td>')
        ->toContain('<td class="num">-30</td>')
        ->not->toContain('<td class="num">-27</td>')
        ->not->toContain('<td class="num">-26</td>');

    // '-' hanya: stock awal B & D (2) + selisih B h2 & D h1 (2) = 4.
    // Hari tanpa ketemu untuk jenis itu kosong, bukan '-'/0/terbawa.
    expect(substr_count($html, '<td class="num">-</td>'))->toBe(4);

    // Sel kosong: B 4 (SO h1/h3 + selisih h1/h3), C 6, D 4 = 14.
    expect(substr_count($html, '<td class="num"></td>'))->toBe(14);

    // C: stock awal 0 tampil sekali (satu-satunya sel 0 di tbody).
    expect(substr_count($html, '<td class="num">0</td>'))->toBe(1);

    // Footer: awal 31; SO per tanggal 4/3/1; selisih -29/-29/-30.
    expect(substr_count($html, '<th class="num">31</th>'))->toBe(1)
        ->and($html)->toContain('<th class="num">4</th>')
        ->toContain('<th class="num">3</th>')
        ->toContain('<th class="num">1</th>')
        ->toContain('<th class="num">-29</th>')
        ->toContain('<th class="num">-30</th>');
});

/**
 * Regresi opname #30: ketemu hanya di tanggal pertama periode, kolom
 * tanggal berikutnya harus kosong — tidak terbawa kumulatif dan tidak
 * menampilkan Selisih = Stock Awal walau belum ada scan di hari itu.
 */
it('rekap opname tidak membawa SO ke tanggal berikutnya', function () {
    rekapDetail($this, 'REKAPNEXT-'.$this->uniq, $this->jenisA, '2026-12-26 08:00:00', 1);

    $html = rekapPrintHtml($this, ['jenis_id' => $this->jenisA->jenis_id]);

    expect($html)->toContain('<td class="num">1</td>') // SO 26/12 saja
        ->toContain('<td class="num">-30</td>'); // selisih 26/12: 1-31

    // Baris A saja: SO 27/28 kosong + selisih 27/28 kosong = 4 sel td kosong.
    expect(substr_count($html, '<td class="num"></td>'))->toBe(4)
        // Footer: SO & selisih 27/28 kosong = 4 sel th kosong.
        ->and(substr_count($html, '<th class="num"></th>'))->toBe(4);
});

it('rekap opname filter jenis hanya menampilkan jenis tersebut', function () {
    rekapDetail($this, 'REKAPFA-'.$this->uniq, $this->jenisA, '2026-12-26 08:00:00', 1);

    $html = rekapPrintHtml($this, ['jenis_id' => $this->jenisB->jenis_id]);

    expect($html)->toContain($this->jenisB->jenis_nama)
        ->not->toContain($this->jenisA->jenis_nama)
        ->not->toContain($this->jenisC->jenis_nama)
        ->not->toContain($this->jenisD->jenis_nama);
});

it('rekap opname export excel memakai layout harian yang sama', function () {
    rekapDetail($this, 'REKAPXA-'.$this->uniq, $this->jenisA, '2026-12-27 08:00:00', 1);

    $this->actingAs($this->admin)
        ->get('report-rekap-opname/export-excel?opname_id='.$this->opname->opname_id)
        ->assertOk()
        ->assertHeader('Content-Disposition')
        ->assertSee('STOCK AWAL', false)
        ->assertSee('27/12/2026', false);
});

/**
 * Capture membekukan parstock: yang masih NULL diisi jumlah capture,
 * yang sudah terisi tidak ditimpa, jenis tanpa baris pivot dibuat baru.
 */
it('capture mengisi parstock yang kosong dan tidak menimpa yang sudah terisi', function () {
    $u = strtoupper(uniqid());
    $rs = Rs::create(['rs_nama' => 'RS CAP '.$u, 'rs_code' => 'CAP'.$u, 'rs_status' => RsStatusEnum::DEDICATED, 'rs_aktif' => 1]);
    $jenisF = JenisLinen::create(['jenis_nama' => 'Seprai CAP F '.$u]);
    $jenisG = JenisLinen::create(['jenis_nama' => 'Handuk CAP G '.$u]);
    $jenisH = JenisLinen::create(['jenis_nama' => 'Sprei CAP H '.$u]);

    DB::table('rs_dan_jenis')->insert([
        ['rs_id' => $rs->rs_id, 'jenis_id' => $jenisF->jenis_id, 'parstock' => null],
        ['rs_id' => $rs->rs_id, 'jenis_id' => $jenisG->jenis_id, 'parstock' => 7],
    ]);

    $base = [
        'detail_id_rs' => $rs->rs_id, 'detail_id_ruangan' => $this->ruangan->ruangan_id,
        'detail_id_bahan' => $this->bahan->bahan_id, 'detail_id_supplier' => $this->supplier->supplier_id,
        'detail_status_cuci' => CuciEnum::CUCI, 'detail_status_register' => RegisterEnum::REGISTER,
        'detail_status_linen' => LinenStatusEnum::REGISTER, 'detail_status_kepemilikan' => RsStatusEnum::DEDICATED,
        'detail_created_by' => $this->admin->id,
    ];
    $seed = function (string $prefix, JenisLinen $jenis, int $total) use ($base, $rs) {
        for ($i = 1; $i <= $total; $i++) {
            DetailLinen::create($base + ['detail_rfid' => $prefix.$i, 'detail_id_jenis' => $jenis->jenis_id]);
            DB::table('config_linen')->insert(['detail_rfid' => $prefix.$i, 'rs_id' => $rs->rs_id]);
        }
    };
    $seed('CAPF'.$u.'_', $jenisF, 4);
    $seed('CAPG'.$u.'_', $jenisG, 2);
    $seed('CAPH'.$u.'_', $jenisH, 3);

    $opname = Opname::create([
        'opname_nama' => 'Opname CAP '.$u,
        'opname_mulai' => '2026-12-26',
        'opname_selesai' => '2026-12-28',
        'opname_id_rs' => $rs->rs_id,
        'opname_status' => 1,
        'opname_created_by' => $this->admin->id,
    ]);

    $this->actingAs($this->admin);
    $result = CaptureOpnameAction::run($opname);

    expect($result['captured'])->toBe(9);

    $parstockOf = fn (JenisLinen $jenis) => DB::table('rs_dan_jenis')
        ->where('rs_id', $rs->rs_id)->where('jenis_id', $jenis->jenis_id)->value('parstock');

    // F: NULL -> diisi 4 (jumlah capture). G: tetap 7 walau capture 2.
    // H: belum ada baris -> dibuat dengan 3.
    expect($parstockOf($jenisF))->toBe(4)
        ->and($parstockOf($jenisG))->toBe(7)
        ->and($parstockOf($jenisH))->toBe(3);

    // Snapshot per opname ikut terbeku saat capture.
    $snapshotOf = fn (JenisLinen $jenis) => DB::table('opname_stock_awal')
        ->where('opname_stock_awal_id_opname', $opname->opname_id)
        ->where('opname_stock_awal_id_jenis', $jenis->jenis_id)
        ->value('opname_stock_awal_parstock');

    expect($snapshotOf($jenisF))->toBe(4)
        ->and($snapshotOf($jenisG))->toBe(7)
        ->and($snapshotOf($jenisH))->toBe(3);

    // Parstock pivot diubah sesudah capture -> snapshot & report tidak berubah.
    DB::table('rs_dan_jenis')->where('rs_id', $rs->rs_id)->where('jenis_id', $jenisF->jenis_id)
        ->update(['parstock' => 999]);

    expect($parstockOf($jenisF))->toBe(999)
        ->and($snapshotOf($jenisF))->toBe(4);

    $html = $this->actingAs($this->admin)
        ->get('report-rekap-opname/print?opname_id='.$opname->opname_id)
        ->assertOk()
        ->getContent();

    expect($html)->toContain('<td class="num">4</td>')
        ->not->toContain('<td class="num">999</td>');
});

/**
 * Report membaca snapshot `opname_stock_awal`, bukan parstock live:
 * pivot diubah/dihapus/ditambah sesudahnya tidak mengubah report.
 */
it('report memakai snapshot stock awal bukan parstock live', function () {
    $u = $this->uniq;
    $jenisE = JenisLinen::create(['jenis_nama' => 'Jenis Baru REKAP E '.$u]);

    // Snapshot capture opname ini: A 31, B NULL, C 0 (sama dgn pivot awal).
    DB::table('opname_stock_awal')->insert([
        ['opname_stock_awal_id_opname' => $this->opname->opname_id, 'opname_stock_awal_id_jenis' => $this->jenisA->jenis_id, 'opname_stock_awal_parstock' => 31],
        ['opname_stock_awal_id_opname' => $this->opname->opname_id, 'opname_stock_awal_id_jenis' => $this->jenisB->jenis_id, 'opname_stock_awal_parstock' => null],
        ['opname_stock_awal_id_opname' => $this->opname->opname_id, 'opname_stock_awal_id_jenis' => $this->jenisC->jenis_id, 'opname_stock_awal_parstock' => 0],
    ]);

    rekapDetail($this, 'REKAPSA-'.$u, $this->jenisA, '2026-12-26 08:00:00', 1);

    // Besoknya rs_dan_jenis berubah: A diedit, C dihapus, E ditambah.
    DB::table('rs_dan_jenis')->where('rs_id', $this->rs->rs_id)->where('jenis_id', $this->jenisA->jenis_id)
        ->update(['parstock' => 555]);
    DB::table('rs_dan_jenis')->where('rs_id', $this->rs->rs_id)->where('jenis_id', $this->jenisC->jenis_id)->delete();
    DB::table('rs_dan_jenis')->insert(['rs_id' => $this->rs->rs_id, 'jenis_id' => $jenisE->jenis_id, 'parstock' => 42]);

    $html = rekapPrintHtml($this);

    // A tetap 31 dari snapshot; C tetap tampil walau pivotnya dihapus;
    // E tidak ikut masuk report opname ini.
    expect($html)->toContain('<td class="num">31</td>')
        ->toContain($this->jenisC->jenis_nama)
        ->not->toContain('<td class="num">555</td>')
        ->not->toContain($jenisE->jenis_nama);
});

/**
 * DB produksi yang belum migrate: tabel snapshot tidak ada -> report
 * tidak 500, Stock Awal jatuh ke parstock live rs_dan_jenis.
 */
it('report tetap jalan dari parstock live bila tabel snapshot belum ada', function () {
    rekapDetail($this, 'REKAPNS-'.$this->uniq, $this->jenisA, '2026-12-26 08:00:00', 1);

    expect(Schema::hasTable('opname_stock_awal'))->toBeTrue();

    try {
        Schema::dropIfExists('opname_stock_awal');

        // Persis URL produksi bermasalah: opname_id + jenis_id kosong.
        $html = rekapPrintHtml($this, ['jenis_id' => '']);

        expect($html)->toContain('<td class="num">31</td>');
    } finally {
        // migrate tidak menolong (sudah tercatat) — jalankan up() langsung.
        if (! Schema::hasTable('opname_stock_awal')) {
            $migration = require database_path('migrations/2026_12_27_000001_create_opname_stock_awal_table.php');
            $migration->up();
        }
    }

    expect(Schema::hasTable('opname_stock_awal'))->toBeTrue();
});

// Dropdown Opname di filter report harus bisa dicari (TomSelect):
// select.opname_id dirender dengan class search ala komponen x-select.
it('dropdown opname di filter rekap bisa dicari', function () {
    $this->actingAs($this->admin)
        ->get('/report-rekap-opname/table')
        ->assertOk()
        ->assertSee('id="select-opname_id"', false)
        ->assertSee('bg-transparent font-body-sm search', false);
});
