<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('opname_stock_awal')) {
            return;
        }

        // Snapshot Stock Awal per (opname, jenis) saat capture: salinan
        // parstock rs_dan_jenis pada saat itu, dibekukan — perubahan
        // rs_dan_jenis sesudahnya tidak mengubah Report Rekap Opname
        // untuk opname ini. NULL = parstock memang belum diset saat capture.
        Schema::create('opname_stock_awal', function (Blueprint $table) {
            $table->integer('opname_stock_awal_id_opname');
            $table->integer('opname_stock_awal_id_jenis');
            $table->integer('opname_stock_awal_parstock')->nullable();
            $table->primary(['opname_stock_awal_id_opname', 'opname_stock_awal_id_jenis']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('opname_stock_awal');
    }
};
