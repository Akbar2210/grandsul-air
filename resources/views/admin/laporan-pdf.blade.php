<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Laporan Bulanan {{ $periodeLabel }} — Grand Sulawesi Parepare</title>
    <style>
        @page {
            size: A4 portrait;
            margin: 15mm 14mm 16mm 14mm;
        }
        body {
            font-family: DejaVu Sans, Arial, Helvetica, sans-serif;
            color: #000000;
            font-size: 10.5px;
            line-height: 1.45;
            margin: 0;
            padding: 0;
        }
        .header-box {
            border-bottom: 2px solid #000000;
            padding-bottom: 10px;
            margin-bottom: 14px;
        }
        .header-title {
            font-size: 16px;
            font-weight: bold;
            color: #000000;
            margin: 0;
            letter-spacing: 0.4px;
        }
        .header-sub {
            font-size: 10px;
            color: #000000;
            margin: 3px 0 0 0;
        }
        .meta-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 14px;
            font-size: 10px;
            color: #000000;
        }
        .meta-table td {
            padding: 3px 0;
        }
        .summary-table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 8px 0;
            margin: 0 -8px 16px -8px;
        }
        .summary-card {
            border: 1px solid #000000;
            background: #FFFFFF;
            padding: 10px 12px;
            width: 33.33%;
            vertical-align: top;
        }
        .summary-label {
            font-size: 8.5px;
            font-weight: bold;
            color: #000000;
            text-transform: uppercase;
            margin: 0 0 4px 0;
        }
        .summary-value {
            font-size: 14px;
            font-weight: bold;
            font-family: DejaVu Sans Mono, monospace;
            color: #000000;
            margin: 0;
        }
        .summary-value.paid { color: #000000; }
        .summary-value.unpaid { color: #000000; }
        .summary-foot {
            font-size: 8.5px;
            color: #000000;
            margin: 4px 0 0 0;
        }
        .data-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 9.5px;
            color: #000000;
        }
        .data-table th {
            background: #000000;
            color: #FFFFFF;
            font-weight: bold;
            text-transform: uppercase;
            padding: 7px 6px;
            border: 1px solid #000000;
        }
        .data-table td {
            padding: 6px;
            border: 1px solid #000000;
            color: #000000;
        }
        .data-table tbody tr:nth-child(even) {
            background: #F7F7F7;
        }
        .data-table tfoot td {
            background: #EAEAEA;
            font-weight: bold;
            border-top: 2px solid #000000;
            padding: 7px 6px;
            color: #000000;
        }
        .text-left { text-align: left; }
        .text-center { text-align: center; }
        .text-right { text-align: right; }
        .mono { font-family: DejaVu Sans Mono, monospace; }
        .text-paid { color: #000000; font-weight: bold; }
        .text-unpaid { color: #000000; font-weight: bold; }
        .footer {
            margin-top: 18px;
            padding-top: 8px;
            border-top: 1px solid #000000;
            font-size: 9px;
            color: #000000;
        }
    </style>
</head>
<body>
    @include('admin.partials.laporan-bulanan-cetak')
</body>
</html>
