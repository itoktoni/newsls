<?php

/*
 * Sumber pengisian awal rs_dan_jenis.parstock (= "stock awal" di Report
 * Summary Linen) per RS.
 *
 * Nilai parstock = Total SO dari Report Rekap Opname untuk opname_id
 * terkait: jumlah opname_detail.opname_detail_ketemu = 1 per jenis
 * (jenis diambil dari detail_linen via opname_detail_rfid), sama
 * dengan kolom "Total SO" di print rekap opname.
 *
 * Aturan pengisian awal (sekali jalan, bukan otomatis):
 * - Jenis yang ada di opname diisi Total SO-nya, termasuk 0 bila
 *   tidak ada yang ketemu.
 * - Jenis di pivot rs_dan_jenis yang tidak ada di opname tetap NULL.
 *
 * Mapping 'rs_id' => 'opname_id'.
 */
return [
    'sources' => [
        85 => 14, // Hermina Pandanaran — Opname #14 "Validasi Stok Hermina Pandanaran"
    ],
];
