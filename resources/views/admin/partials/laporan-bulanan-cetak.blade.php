<div class="report-sheet">
    @include('admin.partials.laporan-kop')

    <div class="doc-title-wrap">
        <p class="doc-title">LAPORAN REKAPITULASI TAGIHAN &amp; PEMBAYARAN AIR</p>
        <p class="doc-subtitle">Perumahan Grand Sulawesi Parepare &mdash; Periode {{ $periodeLabel }}</p>
    </div>

    <table class="meta-table">
        <tr>
            <td style="width: 17%;"><strong>Periode Laporan</strong></td>
            <td style="width: 33%;">: {{ $periodeLabel }}</td>
            <td style="width: 17%;"><strong>Wilayah / Blok</strong></td>
            <td style="width: 33%;">: {{ $selectedBlokName }}</td>
        </tr>
        <tr>
            <td><strong>Status Tagihan</strong></td>
            <td>: {{ $selectedStatusLabel }}</td>
            <td><strong>Tanggal Cetak</strong></td>
            <td>: {{ now()->translatedFormat('d F Y, H:i') }} WITA</td>
        </tr>
    </table>

    @php
        $effPersen = $grandTotalTagihan > 0 ? round(($grandTotalTerbayar / $grandTotalTagihan) * 100, 1) : 0;
        $grandAvgUnit = $grandTotalUnit > 0 ? round($grandTotalVolume / $grandTotalUnit, 1) : 0;
    @endphp

    <table class="data-table">
        <thead>
            <tr>
                <th class="text-center" style="width: 5%;">No</th>
                <th class="text-left" style="width: 15%;">Blok Hunian</th>
                <th class="text-center" style="width: 7%;">Unit</th>
                <th class="text-right" style="width: 13%;">Volume (m³)</th>
                <th class="text-right" style="width: 12%;">Rata-rata</th>
                <th class="text-right" style="width: 14%;">Total Tagihan</th>
                <th class="text-right" style="width: 13%;">Terbayar</th>
                <th class="text-right" style="width: 13%;">Belum Lunas</th>
                <th class="text-center" style="width: 8%;">Efisiensi</th>
            </tr>
        </thead>
        <tbody>
            @foreach($rekapBlok as $b)
                @php
                    $blokEff = $b['total_tagihan'] > 0 ? round(($b['terbayar'] / $b['total_tagihan']) * 100, 1) : 0;
                    $avgUnit = $b['jumlah_unit'] > 0 ? round($b['total_pemakaian'] / $b['jumlah_unit'], 1) : 0;
                @endphp
                <tr>
                    <td class="text-center">{{ $loop->iteration }}</td>
                    <td class="text-left"><strong>{{ $b['nama'] }}</strong></td>
                    <td class="text-center">{{ number_format($b['jumlah_unit'], 0, ',', '.') }}</td>
                    <td class="text-right">{{ number_format($b['total_pemakaian'], 0, ',', '.') }} m³</td>
                    <td class="text-right">{{ number_format($avgUnit, 1, ',', '.') }} m³</td>
                    <td class="text-right">Rp {{ number_format($b['total_tagihan'], 0, ',', '.') }}</td>
                    <td class="text-right">Rp {{ number_format($b['terbayar'], 0, ',', '.') }}</td>
                    <td class="text-right">Rp {{ number_format($b['sisa'], 0, ',', '.') }}</td>
                    <td class="text-center">{{ number_format($blokEff, 1, ',', '.') }}%</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td colspan="2" class="text-left">TOTAL KESELURUHAN</td>
                <td class="text-center">{{ number_format($grandTotalUnit, 0, ',', '.') }}</td>
                <td class="text-right">{{ number_format($grandTotalVolume, 0, ',', '.') }} m³</td>
                <td class="text-right">{{ number_format($grandAvgUnit, 1, ',', '.') }} m³</td>
                <td class="text-right">Rp {{ number_format($grandTotalTagihan, 0, ',', '.') }}</td>
                <td class="text-right">Rp {{ number_format($grandTotalTerbayar, 0, ',', '.') }}</td>
                <td class="text-right">Rp {{ number_format($grandBelumLunas, 0, ',', '.') }}</td>
                <td class="text-center">{{ number_format($effPersen, 1, ',', '.') }}%</td>
            </tr>
        </tfoot>
    </table>

    <p class="doc-note">
        <strong>Keterangan:</strong> Data rekapitulasi di atas bersumber dari pencatatan meter tervalidasi serta transaksi pembayaran resmi pada periode {{ $periodeLabel }} dengan perhitungan tarif progresif bertingkat.
    </p>

    @include('admin.partials.laporan-ttd')
</div>
