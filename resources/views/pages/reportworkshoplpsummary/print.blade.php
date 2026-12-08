<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>SUMMARY WORKSHOP LP - {{ $rs->rs_nama ?? 'Semua Rumah Sakit' }}</title>
    <style>
        body { font-family: Arial, Helvetica, sans-serif; font-size: 11px; color: #000; margin: 20px; }
        .header { width: 100%; border: 0; margin-bottom: 10px; }
        .header h3 { margin: 2px 0; white-space: nowrap; }
        .header td { white-space: nowrap; }
        table.data { width: 100%; border-collapse: collapse; border-spacing: 0; }
        table.data th, table.data td { border: 1px solid #000; padding: 4px 6px; white-space: nowrap; }
        table.data thead th { background: #eee; text-align: left; }
        table.data td.num { text-align: right; }
        table.data tfoot td { font-weight: bold; background: #eee; }
        .footer { width: 100%; margin-top: 20px; border: 0; }
        .print-date, .print-person { text-align: right; }
        .no-print { margin-bottom: 12px; }
        @media print { .no-print { display: none !important; } }
    </style>
</head>
<body>

<div class="no-print" style="position:fixed;bottom:16px;right:16px;z-index:9999;display:flex;gap:8px;">
    <button onclick="window.print()" style="padding:8px 20px;font-size:14px;cursor:pointer;box-shadow:0 2px 8px rgba(0,0,0,.2);">Cetak / Simpan PDF</button>
    <a href="{{ route('report-workshop-lp-summary.getExportExcel', request()->query()) }}" style="padding:8px 20px;font-size:14px;cursor:pointer;box-shadow:0 2px 8px rgba(0,0,0,.2);background:#16a34a;color:#fff;text-decoration:none;font-family:Arial,Helvetica,sans-serif;">Export Excel</a>
</div>

@php($logoUrl = \App\Models\WebsiteSetting::fileUrl(config('website.logo')))
<table class="header">
    <tr>
        <td style="vertical-align:middle;">
            <h3><b>SUMMARY WORKSHOP LP</b></h3>
            <h3>RUMAH SAKIT (SCAN) : {{ $rs->rs_nama ?? 'Semua Rumah Sakit' }}</h3>
            <h3>Periode : {{ formatDate($filter['start'] ?? null) ?? '-' }} - {{ formatDate($filter['end'] ?? null) ?? '-' }}</h3>
            <h3>Status : {{ $filter['status_transaksi'] ?? 'Semua' }} | Proses : {{ $filter['status_proses'] ?? 'Semua' }}</h3>
        </td>
        <td style="width:100px;min-width:100px;text-align:right;vertical-align:middle;">
            @if($logoUrl)
            <img src="{{ $logoUrl }}" alt="Logo" style="display:block;margin-left:auto;width:90px;max-width:90px;height:auto;max-height:60px;object-fit:contain;">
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
                <th>RUMAH SAKIT</th>
                <th>JENIS LINEN</th>
                <th>STATUS TRANSAKSI</th>
                {{-- REMARK 2026-12-08: kolom STATUS PROSES disembunyikan, semua data sudah GUDANG.
                <th>STATUS PROSES</th>
                --}}
                <th>TOTAL</th>
            </tr>
        </thead>
        <tbody>
            @forelse($data as $table)
            <tr>
                <td>{{ $loop->iteration }}</td>
                <td>{{ $table->rs_nama ?? '-' }}</td>
                <td>{{ $table->jenis_nama ?? '-' }}</td>
                <td>{{ $table->outstanding_status_transaksi ?? '-' }}</td>
                {{-- REMARK 2026-12-08: kolom STATUS PROSES disembunyikan, semua data sudah GUDANG.
                <td>{{ $table->outstanding_status_proses ?? '-' }}</td>
                --}}
                <td class="num">{{ $table->total }}</td>
            </tr>
            @empty
            <tr><td colspan="5" style="text-align:center;">Tidak ada data.</td></tr>
            @endforelse
        </tbody>
        @if(count($data) > 0)
        <tfoot>
            <tr>
                <td colspan="4">TOTAL</td>
                <td class="num">{{ $data->sum('total') }}</td>
            </tr>
        </tfoot>
        @endif
    </table>
</div>

<table class="footer">
    <tr>
        <td colspan="2" class="print-date">{{ config('app.location') }}, {{ date('d F Y') }}</td>
    </tr>
    <tr>
        <td colspan="2" class="print-person">{{ auth()->user()->name ?? '' }}</td>
    </tr>
</table>

</body>
</html>
