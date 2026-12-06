<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Laporan Harian {{ $tanggalFormatted }} — Grand Sulawesi Parepare</title>
    <style>
        @page {
            size: A4 portrait;
            margin: 14mm 16mm;
        }
        body {
            margin: 0;
            padding: 0;
        }
        @include('admin.partials.laporan-print-styles')
    </style>
</head>
<body>
    @include('admin.partials.laporan-harian-cetak')
</body>
</html>
