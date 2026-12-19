<?php

use App\Concerns\ResolvesDashboardRole;
use App\Enums\RoleEnum;
use App\Models\DetailLinen;
use App\Models\JenisLinen;
use App\Models\Opname;
use App\Models\OpnameDetail;
use App\Models\Outstanding;
use App\Models\Rs;
use App\Models\Ruangan;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    $this->admin = User::create([
        'name' => 'A', 'email' => 'a@example.com',
        'password' => Hash::make('password123'), 'role' => 'admin',
        'verified_at' => now(), 'email_verified_at' => now(),
    ]);
    $this->rsUser = User::create([
        'name' => 'R', 'email' => 'r@example.com',
        'password' => Hash::make('password123'), 'role' => 'rs',
        'verified_at' => now(), 'email_verified_at' => now(),
    ]);
    $this->laundry = User::create([
        'name' => 'L', 'email' => 'l@example.com',
        'password' => Hash::make('password123'), 'role' => 'laundry',
        'verified_at' => now(), 'email_verified_at' => now(),
    ]);
    $this->legacy = User::create([
        'name' => 'U', 'email' => 'u@example.com',
        'password' => Hash::make('password123'), 'role' => 'user',
        'verified_at' => now(), 'email_verified_at' => now(),
    ]);
});

it('maps roles to default dashboard route names', function () {
    $r = new class
    {
        use ResolvesDashboardRole;
    };

    expect($r->defaultDashboardRoute(RoleEnum::ADMIN))->toBe('dashboard.admin')
        ->and($r->defaultDashboardRoute(RoleEnum::DEVELOPER))->toBe('dashboard.admin')
        ->and($r->defaultDashboardRoute(RoleEnum::RS))->toBe('dashboard.rs')
        ->and($r->defaultDashboardRoute(RoleEnum::LAUNDRY))->toBe('dashboard.laundry')
        ->and($r->defaultDashboardRoute(RoleEnum::USER))->toBe('report-rekap-kotor.getTable')
        ->and($r->defaultDashboardRoute(RoleEnum::EDITOR))->toBe('dashboard.laundry')
        ->and($r->defaultDashboardRoute(null))->toBe('dashboard.laundry')
        ->and($r->defaultDashboardRoute('gak-ada'))->toBe('dashboard.laundry');
});

it('exposes rs and laundry in RoleEnum options', function () {
    expect(RoleEnum::RS)->toBe('rs')
        ->and(RoleEnum::LAUNDRY)->toBe('laundry')
        ->and(RoleEnum::getOptions())->toHaveKey('rs')
        ->and(RoleEnum::getOptions())->toHaveKey('laundry');
});

it('keeps dashboard config thresholds', function () {
    expect(config('dashboard.understock_threshold'))->toBe(0.6)
        ->and(config('dashboard.top_ruangan'))->toBe(12)
        ->and(config('dashboard.chart_days'))->toBe(7)
        ->and(config('dashboard.cache_ttl'))->toBe(60);
});

it('routes each role default dashboard to matching content', function () {
    $this->actingAs($this->admin)->get('/dashboard')
        ->assertRedirect(route('dashboard.admin'));
    $this->actingAs($this->admin)->get(route('dashboard.admin'))
        ->assertOk()->assertSee('Dashboard Admin', false);

    $this->actingAs($this->rsUser)->get('/dashboard')
        ->assertRedirect(route('dashboard.rs'));
    $this->actingAs($this->rsUser)->get(route('dashboard.rs'))
        ->assertOk()->assertSee('Dashboard Rumah Sakit', false);

    $this->actingAs($this->laundry)->get('/dashboard')
        ->assertRedirect(route('dashboard.laundry'));
    $this->actingAs($this->laundry)->get(route('dashboard.laundry'))
        ->assertOk()->assertSee('Dashboard Petugas Laundry', false);
});

it('falls back legacy and unknown roles to laundry dashboard', function () {
    $this->actingAs($this->legacy)->get('/dashboard')
        ->assertRedirect(route('report-rekap-kotor.getTable'));

    $user = User::create([
        'name' => 'X', 'email' => 'x@example.com',
        'password' => Hash::make('password123'), 'role' => 'gak-ada',
        'verified_at' => now(), 'email_verified_at' => now(),
    ]);
    $this->actingAs($user)->get('/dashboard')
        ->assertRedirect(route('dashboard.laundry'));
});

it('redirects wrong-role dashboard paths to default router', function () {
    $this->actingAs($this->laundry)->get('/dashboard/admin')
        ->assertRedirect(route('dashboard'));
    $this->actingAs($this->laundry)->get('/dashboard/rs')
        ->assertRedirect(route('dashboard'));
    $this->actingAs($this->admin)->get('/dashboard/rs')
        ->assertRedirect(route('dashboard'));
    $this->actingAs($this->rsUser)->get('/dashboard/laundry')
        ->assertRedirect(route('dashboard'));
    $this->actingAs($this->admin)->get('/dashboard/laundry')
        ->assertRedirect(route('dashboard'));
    // Flash toast info ter-set di session untuk redirect.
    expect(session('toasts'))->not->toBeNull();
});

it('allows direct path for matching role', function () {
    $this->actingAs($this->admin)->get('/dashboard/admin')
        ->assertOk()->assertSee('Dashboard Admin', false);
    $this->actingAs($this->rsUser)->get('/dashboard/rs')
        ->assertOk()->assertSee('Dashboard Rumah Sakit', false);
    $this->actingAs($this->laundry)->get('/dashboard/laundry')
        ->assertOk()->assertSee('Dashboard Petugas Laundry', false);
});

it('does not redirect-loop editor role on laundry dashboard', function () {
    $editor = User::create([
        'name' => 'E', 'email' => 'e@example.com',
        'password' => Hash::make('password123'), 'role' => 'editor',
        'verified_at' => now(), 'email_verified_at' => now(),
    ]);
    $this->actingAs($editor)->get('/dashboard')
        ->assertRedirect(route('dashboard.laundry'));
    $this->actingAs($editor)->get('/dashboard/laundry')
        ->assertOk()->assertSee('Dashboard Petugas Laundry', false);
});

it('requires auth for dashboard', function () {
    $this->get('/dashboard')->assertRedirect(route('login'));
});

it('shows ruangan sebaran and pending on rs dashboard', function () {
    $rs = Rs::create(['rs_nama' => 'RS Dash', 'rs_status' => 'DEDICATED', 'rs_aktif' => 1]);
    $ruangan = Ruangan::create(['ruangan_nama' => 'Ruang Mawar']);
    User::syncRs($this->rsUser->id, [$rs->rs_id]);

    DetailLinen::create([
        'detail_rfid' => 'DASH_1',
        'detail_id_rs' => $rs->rs_id,
        'detail_id_ruangan' => $ruangan->ruangan_id,
        'detail_status_linen' => 'BERSIH',
    ]);
    Outstanding::create([
        'outstanding_rfid' => 'DASH_OUT_1',
        'outstanding_rs_scan' => $rs->rs_id,
        'outstanding_pending_created_at' => now(),
    ]);

    $this->actingAs($this->rsUser)->get('/dashboard/rs')
        ->assertOk()
        ->assertSee('Sebaran', false)
        ->assertSee('Pending', false)
        ->assertSee('Ruang Mawar', false)
        ->assertSee('Dashboard Rumah Sakit', false)
        ->assertDontSee('Attempt to read property', false);
});

it('renders admin sebaran rows from cached arrays without 500', function () {
    $rs = Rs::create(['rs_nama' => 'RS Cache', 'rs_status' => 'DEDICATED', 'rs_aktif' => 1]);
    $ruangan = Ruangan::create(['ruangan_nama' => 'Ruang Melati']);
    DetailLinen::create([
        'detail_rfid' => 'CACHE_1',
        'detail_id_rs' => $rs->rs_id,
        'detail_id_ruangan' => $ruangan->ruangan_id,
        'detail_status_linen' => 'BERSIH',
    ]);

    // Hit pertama (miss) + hit kedua (cache → array) — keduanya wajib 200.
    $this->actingAs($this->admin)->get('/dashboard/admin')
        ->assertOk()
        ->assertSee('Ruang Melati', false);
    $this->actingAs($this->admin)->get('/dashboard/admin')
        ->assertOk()
        ->assertSee('Ruang Melati', false)
        ->assertSee('Sebaran Global', false);
});

it('renders laundry gudang rows from cached arrays without 500', function () {
    $this->actingAs($this->laundry)->get('/dashboard/laundry')
        ->assertOk()
        ->assertSee('Warehouse', false);
    $this->actingAs($this->laundry)->get('/dashboard/laundry')
        ->assertOk();
});

it('shows pipeline antrean and warehouse on laundry dashboard', function () {
    $this->actingAs($this->laundry)->get('/dashboard/laundry')
        ->assertOk()
        ->assertSee('Pipeline', false)
        ->assertSee('Warehouse', false)
        ->assertSee('Antrean Packing', false)
        ->assertSee('Kotor Kemarin vs Bersih vs Kotor', false)
        ->assertSee('Dashboard Petugas Laundry', false);
});

it('shows kpi health opname and system overview on admin dashboard', function () {
    $this->actingAs($this->admin)->get('/dashboard/admin')
        ->assertOk()
        ->assertSee('KPI Global', false)
        ->assertSee('Detail Linen', false)
        ->assertSee('Rumah Sakit', false)
        ->assertSee('Ruangan', false)
        ->assertSee('Opname', false)
        ->assertSee('Dashboard Overview', false)
        ->assertSee('Kotor Kemarin vs Bersih vs Kotor', false)
        ->assertSee('Status Linen', false)
        ->assertDontSee('User Registrations', false)
        ->assertDontSee('Total Users', false)
        ->assertDontSee('System Overview', false)
        ->assertDontSee('Data Kesehatan', false)
        ->assertSee('Dashboard Admin', false);
});

it('filters admin dashboard charts by rs_id', function () {
    $rsA = Rs::create(['rs_nama' => 'RS Chart A', 'rs_status' => 'DEDICATED', 'rs_aktif' => 1]);
    $rsB = Rs::create(['rs_nama' => 'RS Chart B', 'rs_status' => 'DEDICATED', 'rs_aktif' => 1]);
    $ruangan = Ruangan::create(['ruangan_nama' => 'Ruang Chart']);

    // Donut Status Linen (definisi baru): slice mengikuti KPI dashboard —
    // A = [21 register stok, 2 kotor hari ini, 4 gudang, 3 bersih hari ini],
    // B = [31, 5, 6, 4]. Stok detail KOTOR/GUDANG/BERSIH di bawah sengaja
    // besar sebagai jebakan: tidak boleh lagi dipakai donut. Angka khas
    // agar urutan JSON-nya mudah dikenali di halaman.
    $details = [];
    foreach ([[$rsA, 'CHARTA', 21, 11, 11, 23], [$rsB, 'CHARTB', 31, 16, 16, 33]] as [$rs, $prefix, $reg, $kotor, $gudang, $bersih]) {
        foreach ([['REGISTER', $reg], ['KOTOR', $kotor], ['GUDANG', $gudang], ['BERSIH', $bersih]] as [$status, $n]) {
            for ($i = 1; $i <= $n; $i++) {
                $details[] = [
                    'detail_rfid' => "{$prefix}-{$status}-{$i}",
                    'detail_id_rs' => $rs->rs_id,
                    'detail_id_ruangan' => $ruangan->ruangan_id,
                    'detail_status_linen' => $status,
                    'detail_created_at' => now(),
                    'detail_updated_at' => now(),
                ];
            }
        }
    }
    DB::table('detail_linen')->insert($details);

    // Chart Kotor Kemarin vs Bersih vs Kotor (7 hari):
    // A hari ini kotor 2 / bersih 3, kemarin kotor 1. B hari ini kotor 5 /
    // bersih 4, kemarin kotor 6.
    $transaksi = [];
    foreach ([1, 2] as $i) {
        $transaksi[] = ['key' => "KTR-A-TODAY-{$i}", 'rfid' => "CHARTA-KOTOR-{$i}", 'rs' => $rsA->rs_id, 'at' => now()];
    }
    $transaksi[] = ['key' => 'KTR-A-YDAY-1', 'rfid' => 'CHARTA-KOTOR-3', 'rs' => $rsA->rs_id, 'at' => now()->subDay()];
    for ($i = 1; $i <= 5; $i++) {
        $transaksi[] = ['key' => "KTR-B-TODAY-{$i}", 'rfid' => "CHARTB-KOTOR-{$i}", 'rs' => $rsB->rs_id, 'at' => now()];
    }
    for ($i = 6; $i <= 11; $i++) {
        $transaksi[] = ['key' => "KTR-B-YDAY-{$i}", 'rfid' => "CHARTB-KOTOR-{$i}", 'rs' => $rsB->rs_id, 'at' => now()->subDay()];
    }
    foreach ($transaksi as $t) {
        DB::table('transaksi')->insert([
            'transaksi_key' => $t['key'], 'transaksi_rfid' => $t['rfid'],
            'transaksi_rs_ori' => $t['rs'], 'transaksi_rs_scan' => $t['rs'],
            'transaksi_beda_rs' => 'TIDAK', 'transaksi_id_ruangan' => $ruangan->ruangan_id,
            'transaksi_status' => 'KOTOR',
            'transaksi_created_at' => $t['at'], 'transaksi_created_by' => 1,
            'transaksi_updated_at' => $t['at'], 'transaksi_updated_by' => 1,
        ]);
    }
    foreach ([[$rsA, 'CHARTA', 3], [$rsB, 'CHARTB', 4]] as [$rs, $prefix, $n]) {
        for ($i = 1; $i <= $n; $i++) {
            DB::table('bersih')->insert([
                'bersih_rfid' => "{$prefix}-BERSIH-{$i}", 'bersih_status' => 'BERSIH',
                'bersih_id_rs' => $rs->rs_id, 'bersih_id_ruangan' => $ruangan->ruangan_id,
                'bersih_barcode' => "BC-{$prefix}-{$i}", 'bersih_delivery' => "BSH-{$prefix}-{$i}",
                'bersih_created_at' => now(), 'bersih_updated_at' => now(),
                'bersih_created_by' => 1, 'bersih_updated_by' => 1,
                'bersih_report' => today()->toDateString(),
            ]);
        }
    }

    // Slice Gudang donut = KPI Gudang (outstanding GUDANG gudang utama).
    foreach ([[$rsA, 'CHARTA', 4], [$rsB, 'CHARTB', 6]] as [$rs, $prefix, $n]) {
        for ($i = 1; $i <= $n; $i++) {
            Outstanding::create([
                'outstanding_rfid' => "{$prefix}-GUDANG-OUT-{$i}",
                'outstanding_rs_scan' => $rs->rs_id,
                'outstanding_status_proses' => 'GUDANG',
                'outstanding_id_warehouse' => Warehouse::utamaId(),
            ]);
        }
    }

    // Terfilter RS A: hanya data A yang masuk kedua chart.
    $this->actingAs($this->admin)->get('/dashboard/admin?rs_id='.$rsA->rs_id)
        ->assertOk()
        ->assertSee('[0,0,0,0,0,0,1]', false)   // Kotor Kemarin A (kemarin = 1)
        ->assertSee('[0,0,0,0,0,1,2]', false)   // Kotor A (kemarin 1, hari ini 2)
        ->assertSee('[0,0,0,0,0,0,3]', false)   // Bersih A (hari ini 3)
        ->assertSee('[21,2,4,3]', false)        // Status Linen A: register stok, kotor hari ini, gudang KPI, bersih hari ini
        ->assertDontSee('[0,0,0,0,0,7,7]', false) // Kotor global (A+B) tidak boleh bocor
        ->assertDontSee('[52,7,10,7]', false);      // Status Linen global tidak boleh bocor

    // Tanpa filter: kedua chart menampilkan total semua RS.
    $this->actingAs($this->admin)->get('/dashboard/admin')
        ->assertOk()
        ->assertSee('[0,0,0,0,0,7,7]', false)
        ->assertSee('[52,7,10,7]', false);
});

it('filters admin health and opname cards by rs_id', function () {
    $rsA = Rs::create(['rs_nama' => 'RS Health A', 'rs_status' => 'DEDICATED', 'rs_aktif' => 1]);
    $rsB = Rs::create(['rs_nama' => 'RS Health B', 'rs_status' => 'DEDICATED', 'rs_aktif' => 1]);

    $jenisA1 = JenisLinen::create(['jenis_nama' => 'Jenis Health A1']);
    $jenisA2 = JenisLinen::create(['jenis_nama' => 'Jenis Health A2']);
    $jenisB = JenisLinen::create(['jenis_nama' => 'Jenis Health B']);

    $ruangA1 = Ruangan::create(['ruangan_nama' => 'Ruang Health A1']);
    $ruangA2 = Ruangan::create(['ruangan_nama' => 'Ruang Health A2']);
    $ruangB = Ruangan::create(['ruangan_nama' => 'Ruang Health B']);

    // A memakai 2 jenis + 2 ruangan (1 baris duplikat), B memakai 1 + 1.
    foreach ([
        ['HEALTH-A1', $rsA, $jenisA1, $ruangA1],
        ['HEALTH-A2', $rsA, $jenisA1, $ruangA1],
        ['HEALTH-A3', $rsA, $jenisA2, $ruangA2],
        ['HEALTH-B1', $rsB, $jenisB, $ruangB],
    ] as [$rfid, $rs, $jenis, $ruangan]) {
        DetailLinen::create([
            'detail_rfid' => $rfid,
            'detail_id_rs' => $rs->rs_id,
            'detail_id_jenis' => $jenis->jenis_id,
            'detail_id_ruangan' => $ruangan->ruangan_id,
            'detail_status_linen' => 'BERSIH',
        ]);
    }

    $opnameASelesai = Opname::create(['opname_nama' => 'Opname A Selesai', 'opname_id_rs' => $rsA->rs_id, 'opname_capture' => now()]);
    $opnameAProses = Opname::create(['opname_nama' => 'Opname A Proses', 'opname_id_rs' => $rsA->rs_id]);
    $opnameBSelesai = Opname::create(['opname_nama' => 'Opname B Selesai', 'opname_id_rs' => $rsB->rs_id, 'opname_capture' => now()]);
    OpnameDetail::create(['opname_detail_id_opname' => $opnameAProses->opname_id, 'opname_detail_rfid' => 'HEALTH-A3', 'opname_detail_ketemu' => 0]);
    OpnameDetail::create(['opname_detail_id_opname' => $opnameBSelesai->opname_id, 'opname_detail_rfid' => 'HEALTH-B1', 'opname_detail_ketemu' => 0]);

    // Terfilter RS A: RS jadi 1, jenis/ruangan distinct milik A, opname hanya A.
    $filtered = $this->actingAs($this->admin)->get('/dashboard/admin?rs_id='.$rsA->rs_id)->assertOk();
    expect($filtered->viewData('health'))->toBe(['rs' => 1, 'jenis_linen' => 2, 'ruangan' => 2])
        ->and($filtered->viewData('opname'))->toBe(['total' => 2, 'selesai' => 1, 'proses' => 1, 'hilang_warehouse' => 1]);

    // Tanpa filter: tetap total master/global seperti sebelumnya.
    $global = $this->actingAs($this->admin)->get('/dashboard/admin')->assertOk();
    expect($global->viewData('health'))->toBe(['rs' => 2, 'jenis_linen' => 3, 'ruangan' => 3])
        ->and($global->viewData('opname'))->toBe(['total' => 3, 'selesai' => 2, 'proses' => 1, 'hilang_warehouse' => 2]);
});

it('breaks down admin sebaran from today bersih per jenis largest first', function () {
    $rs = Rs::create(['rs_nama' => 'RS Sebaran', 'rs_status' => 'DEDICATED', 'rs_aktif' => 1]);
    $jenisBesar = JenisLinen::create(['jenis_nama' => 'Jenis Sebaran Besar']);
    $jenisSedang = JenisLinen::create(['jenis_nama' => 'Jenis Sebaran Sedang']);
    $jenisKecil = JenisLinen::create(['jenis_nama' => 'Jenis Sebaran Kecil']);

    // Detail hanya target join jenis (statusnya tidak dipakai sebaran),
    // ditambah jebakan stok: 100 detail BERSIH Kecil tanpa baris bersih
    // hari ini — tidak boleh ikut terhitung.
    $details = [];
    $bersih = [];
    foreach ([[$jenisBesar, 'BIG', 30], [$jenisSedang, 'MED', 20], [$jenisKecil, 'SMALL', 10]] as [$jenis, $code, $n]) {
        for ($i = 1; $i <= $n; $i++) {
            $details[] = [
                'detail_rfid' => "SEBARAN-{$code}-{$i}",
                'detail_id_jenis' => $jenis->jenis_id,
                'detail_status_linen' => 'KOTOR',
                'detail_created_at' => now(),
                'detail_updated_at' => now(),
            ];
            $bersih[] = [
                'bersih_rfid' => "SEBARAN-{$code}-{$i}",
                'bersih_status' => 'BERSIH',
                'bersih_id_rs' => $rs->rs_id,
                'bersih_barcode' => "BC-SEBARAN-{$code}-{$i}",
                'bersih_delivery' => "BSH-SEBARAN-{$code}-{$i}",
                'bersih_created_at' => now(),
                'bersih_updated_at' => now(),
                'bersih_report' => today()->toDateString(),
            ];
        }
    }
    for ($i = 1; $i <= 100; $i++) {
        $details[] = [
            'detail_rfid' => "SEBARAN-STOCK-{$i}",
            'detail_id_jenis' => $jenisKecil->jenis_id,
            'detail_status_linen' => 'BERSIH',
            'detail_created_at' => now(),
            'detail_updated_at' => now(),
        ];
    }
    // RFID bersih tanpa detail terdaftar tetap terhitung sebagai Tanpa Jenis.
    $bersih[] = [
        'bersih_rfid' => 'SEBARAN-UNKNOWN-1',
        'bersih_status' => 'BERSIH',
        'bersih_id_rs' => $rs->rs_id,
        'bersih_barcode' => 'BC-SEBARAN-UNKNOWN-1',
        'bersih_delivery' => 'BSH-SEBARAN-UNKNOWN-1',
        'bersih_created_at' => now(),
        'bersih_updated_at' => now(),
        'bersih_report' => today()->toDateString(),
    ];
    DB::table('detail_linen')->insert($details);
    DB::table('bersih')->insert($bersih);

    $response = $this->actingAs($this->admin)->get('/dashboard/admin')->assertOk()->assertDontSee('Aman');
    $sebaran = collect($response->viewData('sebaran'));

    // Breakdown Bersih hari ini, terbesar dulu — bukan stok sepanjang
    // waktu dan bukan 12 stok terkecil (1–3).
    expect($sebaran->pluck('jenis_nama')->all())
        ->toBe(['Jenis Sebaran Besar', 'Jenis Sebaran Sedang', 'Jenis Sebaran Kecil', 'Tanpa Jenis'])
        ->and($sebaran->pluck('stok')->all())
        ->toBe([30, 20, 10, 1])
        ->and($sebaran->first()['level'])->toBe('ok')
        ->and($sebaran->sum('stok'))->toBe($response->viewData('kpi')['bersih']);
});

it('aligns bersih page stats with dashboard bersih definition', function () {
    $rs = Rs::create(['rs_nama' => 'RS Bersih Stat', 'rs_status' => 'DEDICATED', 'rs_aktif' => 1]);
    $row = fn (string $rfid, string $status, $created, $report) => [
        'bersih_rfid' => $rfid,
        'bersih_status' => $status,
        'bersih_id_rs' => $rs->rs_id,
        'bersih_barcode' => "BC-{$rfid}",
        'bersih_created_at' => $created,
        'bersih_report' => $report,
    ];
    DB::table('bersih')->insert([
        // Terhitung: laporan/delivery hari ini berstatus BERSIH.
        $row('STAT-REPORT-TODAY', 'BERSIH', now()->subDay(), today()->toDateString()),
        // Baru di-packing hari ini (report masih null) — tab Packing saja.
        $row('STAT-PACKED-TODAY', 'BERSIH', now(), null),
        // Report hari ini tapi status bukan BERSIH — tidak terhitung.
        $row('STAT-REPORT-REGISTER', 'REGISTER', now()->subDay(), today()->toDateString()),
        // Delivery hari ini lapor besok (aturan jam 08:00–23:59) — tidak terhitung hari ini.
        $row('STAT-REPORT-TOMORROW', 'BERSIH', now(), today()->addDay()->toDateString()),
    ]);
    Outstanding::create(['outstanding_rfid' => 'STAT-SCAN-1', 'outstanding_rs_scan' => $rs->rs_id, 'outstanding_status_proses' => 'SCAN']);
    Outstanding::create(['outstanding_rfid' => 'STAT-GUDANG-1', 'outstanding_rs_scan' => $rs->rs_id, 'outstanding_status_proses' => 'GUDANG']);
    Outstanding::create(['outstanding_rfid' => 'STAT-PACKING-1', 'outstanding_rs_scan' => $rs->rs_id, 'outstanding_status_proses' => 'PACKING']);

    $bersihPage = $this->actingAs($this->admin)->get('/bersih/table?tab=packing')->assertOk()->assertSee('STAT-PACKED-TODAY');
    expect($bersihPage->viewData('stats'))->toMatchArray([
        'antrean_packing' => 2, // SCAN + GUDANG
        'siap_delivery' => 1,   // PACKING
        'bersih_hari_ini' => 1, // hanya STAT-REPORT-TODAY
    ]);

    // Angka yang sama harus muncul sebagai KPI Bersih di dashboard admin.
    $dashboard = $this->actingAs($this->admin)->get('/dashboard/admin')->assertOk();
    expect($dashboard->viewData('kpi')['bersih'])->toBe(1);
});

it('allows developer role on admin dashboard', function () {
    $dev = User::create([
        'name' => 'Dev', 'email' => 'dev@example.com',
        'password' => Hash::make('password123'), 'role' => 'developer',
        'verified_at' => now(), 'email_verified_at' => now(),
    ]);
    $this->actingAs($dev)->get('/dashboard/admin')
        ->assertOk()->assertSee('Dashboard Admin', false);
});
