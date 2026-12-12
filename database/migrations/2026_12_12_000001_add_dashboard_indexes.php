<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Index pendukung dashboard (Rs/Admin/Laundry) + chart 7 hari:
 * dashboard/rs sebelumnya 500 (max execution time) karena belasan
 * count/sum whereDate memindai penuh tabel transaksi/bersih/detail
 * tanpa index tanggal (DB remote, ~100rb baris per tabel).
 *
 * - transaksi(transaksi_status, transaksi_created_at): filter KOTOR harian.
 * - transaksi(transaksi_rs_ori), transaksi(transaksi_rs_scan): scope RS (OR).
 * - bersih(bersih_status, bersih_created_at): filter BERSIH harian.
 * - bersih(bersih_id_rs): scope RS.
 * - detail_linen(detail_status_linen, detail_id_rs): KPI + sebaran.
 * - outstanding(outstanding_rs_scan): KPI pending.
 * - transaksi_master(master_status, master_tanggal): kg kotor harian.
 * - transaksi_master(master_rs_id): scope RS kg.
 *
 * Additive saja (tidak mengubah kolom/data). Tiap index dibungkus try/catch
 * supaya tetap aman bila DB legacy sudah punya index sejenis.
 */
return new class extends Migration
{
    public function up(): void
    {
        $targets = [
            ['transaksi', ['transaksi_status', 'transaksi_created_at'], 'transaksi_status_created_index'],
            ['transaksi', ['transaksi_rs_ori'], 'transaksi_rs_ori_index'],
            ['transaksi', ['transaksi_rs_scan'], 'transaksi_rs_scan_index'],
            ['bersih', ['bersih_status', 'bersih_created_at'], 'bersih_status_created_index'],
            ['bersih', ['bersih_id_rs'], 'bersih_id_rs_index'],
            ['detail_linen', ['detail_status_linen', 'detail_id_rs'], 'detail_linen_status_rs_index'],
            ['outstanding', ['outstanding_rs_scan'], 'outstanding_rs_scan_index'],
            ['transaksi_master', ['master_status', 'master_tanggal'], 'master_status_tanggal_index'],
            ['transaksi_master', ['master_rs_id'], 'master_rs_id_index'],
        ];

        foreach ($targets as [$table, $columns, $name]) {
            try {
                Schema::table($table, function (Blueprint $table) use ($columns, $name) {
                    $table->index($columns, $name);
                });
            } catch (\Throwable $e) {
            }
        }
    }

    public function down(): void
    {
        foreach ([
            ['transaksi', 'transaksi_status_created_index'],
            ['transaksi', 'transaksi_rs_ori_index'],
            ['transaksi', 'transaksi_rs_scan_index'],
            ['bersih', 'bersih_status_created_index'],
            ['bersih', 'bersih_id_rs_index'],
            ['detail_linen', 'detail_linen_status_rs_index'],
            ['outstanding', 'outstanding_rs_scan_index'],
            ['transaksi_master', 'master_status_tanggal_index'],
            ['transaksi_master', 'master_rs_id_index'],
        ] as [$table, $index]) {
            try {
                Schema::table($table, function (Blueprint $table) use ($index) {
                    $table->dropIndex($index);
                });
            } catch (\Throwable $e) {
            }
        }
    }
};
