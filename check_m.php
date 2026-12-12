<?php

use Illuminate\Support\Facades\DB;

foreach (DB::table('transaksi_master')->orderByDesc('master_id')->limit(3)->get() as $r) {
    echo $r->master_kode.' | rs='.$r->master_rs_id.' | '.$r->master_status.' | tgl='.$r->master_tanggal.' | qty='.$r->master_qty.PHP_EOL;
}
