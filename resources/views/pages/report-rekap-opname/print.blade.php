<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>REKAP OPNAME - {{ $opname->hasRs?->rs_nama ?? '' }}</title>
    <style>
        body { font-family: Arial, Helvetica, sans-serif; font-size: 11px; color: #000; margin: 20px; }
        .header { width: 100%; border: 0; margin-bottom: 10px; }
        .header h3 { margin: 2px 0; white-space: nowrap; }
        .header td { white-space: nowrap; }
        table.data { width: 100%; border-collapse: collapse; border-spacing: 0; }
        table.data th, table.data td { border: 1px solid #000; padding: 4px 6px; white-space: nowrap; }
        table.data thead th { background: #eee; text-align: left; }
        table.data td.num, table.data th.num { text-align: right; }
        table.data tfoot th { background: #eee; }
        .footer { width: 100%; margin-top: 20px; border: 0; }
        .print-date, .print-person { text-align: right; }
        .no-print { margin-bottom: 12px; }
        @media print { .no-print { display: none !important; } }
    </style>
</head>
<body>

<div class="no-print" style="position:fixed;bottom:16px;right:16px;z-index:9999;display:flex;gap:8px;">
    <button onclick="window.print()" style="padding:8px 20px;font-size:14px;cursor:pointer;box-shadow:0 2px 8px rgba(0,0,0,.2);">Cetak / Simpan PDF</button>
    <a href="{{ route('report-rekap-opname.getExportExcel', request()->query()) }}" style="padding:8px 20px;font-size:14px;cursor:pointer;box-shadow:0 2px 8px rgba(0,0,0,.2);background:#16a34a;color:#fff;text-decoration:none;font-family:Arial,Helvetica,sans-serif;">Export Excel</a>
</div>

@php
    $logoUrl = \App\Models\WebsiteSetting::fileUrl(config('website.logo'));
    $rows = [];
    $colSo = [];
    $colSelisih = [];
    $colHasSelisih = [];
    $grandSa = 0;
    $hasSa = false;
    foreach ($dates as $date) {
        $colSo[$date] = 0;
        $colSelisih[$date] = 0;
        $colHasSelisih[$date] = false;
    }
    foreach ($linens as $jenisId => $jenisNama) {
        // Stock Awal = snapshot parstock saat capture, tampil sekali per jenis.
        // NULL bila belum diset -> selisih '-'. SO per tanggal saja (ketemu
        // pada tanggal itu, tidak kumulatif); selisih = SO - Stock Awal
        // tanggal itu. Tanggal tanpa ketemu (SO 0) dikosongkan di view.
        $rowSa = $saParstock[$jenisId] ?? null;
        if ($rowSa !== null) {
            $hasSa = true;
            $grandSa += $rowSa;
        }
        $cells = [];
        foreach ($dates as $date) {
            $soDay = (int) ($so[$jenisId][$date] ?? 0);
            $cells[$date] = $soDay;
            $colSo[$date] += $soDay;
            if ($rowSa !== null && $soDay > 0) {
                $colSelisih[$date] += $soDay - $rowSa;
                $colHasSelisih[$date] = true;
            }
        }
        $rows[] = compact('jenisNama', 'cells', 'rowSa');
    }
@endphp

<table class="header">
    <tr>
        <td style="vertical-align:middle;">
            <h3><b>REKAP OPNAME</b></h3>
            <h3>RUMAH SAKIT : {{ $opname->hasRs?->rs_nama ?? 'Semua Rumah Sakit' }}</h3>
            <h3>OPNAME : #{{ $opname->opname_id }} {{ $opname->opname_nama }}</h3>
            <h3>Periode : {{ formatDate($opname->opname_mulai) ?? '-' }} - {{ formatDate($opname->opname_selesai) ?? '-' }}</h3>
            <h3>Stock Awal : Parstock RS saat capture. SO per tanggal, Selisih = SO - Stock Awal.</h3>
        </td>
        <td style="width:60px;text-align:right;vertical-align:middle;">
            @if($logoUrl)
            <img src="{{ $logoUrl }}" alt="Logo" height="40">
            @endif
        </td>
    </tr>
</table>

<br>

<div class="table-responsive" id="table_data">
    <table class="data">
        <thead>
            <tr>
                <th width="1">No.</th>
                <th style="width:200px;">Nama Linen</th>
                <th class="num">STOCK AWAL</th>
                @foreach($dates as $date)
                <th colspan="2" style="text-align:center;">{{ \Carbon\Carbon::parse($date)->format('d/m/Y') }}</th>
                @endforeach
            </tr>
            <tr>
                <th></th>
                <th></th>
                <th></th>
                @foreach($dates as $date)
                <th class="num">SO</th>
                <th class="num">Selisih</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $i => $row)
            <tr>
                <td>{{ $i + 1 }}</td>
                <td>{{ $row['jenisNama'] }}</td>
                <td class="num">{{ $row['rowSa'] ?? '-' }}</td>
                @foreach($dates as $date)
                <td class="num">{{ ($row['cells'][$date] ?? 0) > 0 ? $row['cells'][$date] : '' }}</td>
                <td class="num">{{ ($row['cells'][$date] ?? 0) === 0 ? '' : ($row['rowSa'] === null ? '-' : $row['cells'][$date] - $row['rowSa']) }}</td>
                @endforeach
            </tr>
            @empty
            <tr><td colspan="{{ 3 + (count($dates) * 2) }}" style="text-align:center;">Tidak ada data.</td></tr>
            @endforelse
        </tbody>
        <tfoot>
            <tr>
                <th colspan="2" style="text-align:right;">Total:</th>
                <th class="num">{{ $hasSa ? $grandSa : '-' }}</th>
                @foreach($dates as $date)
                <th class="num">{{ ($colSo[$date] ?? 0) > 0 ? $colSo[$date] : '' }}</th>
                <th class="num">{{ ($colSo[$date] ?? 0) === 0 ? '' : (($colHasSelisih[$date] ?? false) ? $colSelisih[$date] : '-') }}</th>
                @endforeach
            </tr>
        </tfoot>
    </table>
</div>

<table class="footer">
    <tr>
        <td colspan="2">
            <p style="margin:0;white-space:normal;"><strong>Selisih yang ditampilkan merupakan hasil perbandingan jumlah fisik linen yang ditemukan pada hari opname dengan saldo awal hasil Stock Validation.</strong></p>
            <hr style="border:0;border-top:1px solid #000;margin:6px 0;">
            <p style="margin:0 0 8px;white-space:normal;"><strong>Perhitungan dilakukan setiap hari dan tidak diakumulasikan sebagai jumlah linen yang belum ditemukan selama periode SO.</strong></p>
        </td>
    </tr>
    <tr>
        <td colspan="2" class="print-date">{{ config('app.location') }}, {{ date('d F Y') }}</td>
    </tr>
    <tr>
        <td colspan="2" class="print-person">{{ auth()->user()->name ?? '' }}</td>
    </tr>
</table>

</body>
</html>
