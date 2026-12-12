<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cache pendek untuk payload dashboard (array plain, bukan object chart).
 *
 * Key: dash:{gen}:{scope}:{segment}
 * - gen   → di-bump oleh flush() setelah commit write path (basi semua key lama).
 * - scope → role + hash RS yang boleh dilihat (cegah bocor antar RS).
 * - segment → mis. "kpi", "sebaran", "chart:kotorBersih:7".
 */
class DashboardCache
{
    public const GEN_KEY = 'dashboard:gen';

    public static function remember(string $scope, string $segment, \Closure $callback): mixed
    {
        $ttl = max(1, (int) config('dashboard.cache_ttl', 60));
        $key = self::key($scope, $segment);

        return Cache::remember($key, $ttl, $callback);
    }

    /**
     * Basikan seluruh cache dashboard (panggil SETELAH DB::commit).
     */
    public static function flush(): void
    {
        try {
            Cache::forever(self::GEN_KEY, self::generation() + 1);
        } catch (\Throwable) {
            // cache store down — TTL tetap jadi batas kebasahan.
        }
    }

    /**
     * Total berat bersih (kg) = SUM jenis_berat untuk query berbasis
     * detail_linen. Dipakai KPI bobot dashboard (stok, bukan timbangan).
     */
    public static function sumBerat($query): float
    {
        return (float) (clone $query)
            ->leftJoin('jenis_linen', 'jenis_linen.jenis_id', '=', 'detail_linen.detail_id_jenis')
            ->sum('jenis_linen.jenis_berat');
    }

    /**
     * SUM jenis_berat untuk RFID pada query berbasis tabel transaksi
     * (join via transaksi_rfid). RFID asing tanpa detail ikut 0.
     */
    public static function sumBeratTransaksi($query): float
    {
        return (float) (clone $query)
            ->leftJoin('detail_linen', 'detail_linen.detail_rfid', '=', 'transaksi.transaksi_rfid')
            ->leftJoin('jenis_linen', 'jenis_linen.jenis_id', '=', 'detail_linen.detail_id_jenis')
            ->sum('jenis_linen.jenis_berat');
    }

    /**
     * SUM jenis_berat untuk RFID pada query berbasis tabel bersih
     * (join via bersih_rfid).
     */
    public static function sumBeratBersih($query): float
    {
        return (float) (clone $query)
            ->leftJoin('detail_linen', 'detail_linen.detail_rfid', '=', 'bersih.bersih_rfid')
            ->leftJoin('jenis_linen', 'jenis_linen.jenis_id', '=', 'detail_linen.detail_id_jenis')
            ->sum('jenis_linen.jenis_berat');
    }

    /**
     * Timbangan kotor (kg) per tanggal = SUM transaksi_master.master_qty
     * status KOTOR — sumber yang sama dengan Report Invoice. Dipakai badge
     * kg dashboard (jenis_berat master belum terisi sehingga SUM via
     * detail_linen selalu ~0).
     *
     * @return array<string, float> tanggal Y-m-d => kg
     */
    public static function sumKotorTimbanganRange(?int $rsId, mixed $from, mixed $to): array
    {
        if (! Schema::hasTable('transaksi_master')) {
            return [];
        }

        $rows = User::applyRsFilter(
            DB::table('transaksi_master')
                ->where('transaksi_master.master_status', 'KOTOR')
                ->whereDate('transaksi_master.master_tanggal', '>=', $from)
                ->whereDate('transaksi_master.master_tanggal', '<=', $to),
            'transaksi_master.master_rs_id',
            $rsId
        )->selectRaw('DATE(transaksi_master.master_tanggal) as d, SUM(transaksi_master.master_qty) as kg')
            ->groupBy('d')->pluck('kg', 'd');

        return $rows->map(fn ($v) => (float) $v)->all();
    }

    public static function key(string $scope, string $segment): string
    {
        return 'dash:'.self::generation().':'.$scope.':'.$segment;
    }

    /**
     * Scope per user login: "{role}:{hash rs}" atau "{role}:all".
     */
    public static function userScope(): string
    {
        $user = auth()->user();
        $role = (string) ($user?->role ?? 'guest');

        if (! $user) {
            return $role.':all';
        }

        $ids = User::allowedRsIds();

        if ($ids === null) {
            return $role.':all';
        }

        sort($ids);

        return $role.':'.md5(implode(',', $ids));
    }

    private static function generation(): int
    {
        try {
            return max(1, (int) Cache::get(self::GEN_KEY, 1));
        } catch (\Throwable) {
            return 1;
        }
    }
}
