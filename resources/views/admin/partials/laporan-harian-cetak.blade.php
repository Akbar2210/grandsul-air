<div class="report-sheet">
    @include('admin.partials.laporan-kop')

    <div class="doc-title-wrap">
        <p class="doc-title">LAPORAN HARIAN TRANSAKSI &amp; PENCATATAN METER AIR</p>
        <p class="doc-subtitle">Perumahan Grand Sulawesi Parepare &mdash; Tanggal {{ $tanggalFormatted }}</p>
    </div>

    <table class="meta-table">
        <tr>
            <td style="width: 17%;"><strong>Tanggal Laporan</strong></td>
            <td style="width: 33%;">: {{ $tanggalFormatted }}</td>
            <td style="width: 17%;"><strong>Wilayah / Blok</strong></td>
            <td style="width: 33%;">: {{ $selectedBlokName ?? 'Semua Blok' }}</td>
        </tr>
        <tr>
            <td><strong>Jenis Laporan</strong></td>
            <td>: Laporan Harian</td>
            <td><strong>Tanggal Cetak</strong></td>
            <td>: {{ now()->translatedFormat('d F Y, H:i') }} WITA</td>
        </tr>
    </table>

    <table class="summary-inline-table">
        <thead>
            <tr>
                <th style="width: 26%;">Total Pemasukan Harian</th>
                <th style="width: 24%;">Tunai</th>
                <th style="width: 24%;">Transfer</th>
                <th style="width: 26%;">Pencatatan Meter</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td>Rp {{ number_format($harianTotalMasuk, 0, ',', '.') }} ({{ number_format($harianJumlahTransaksi, 0, ',', '.') }} transaksi)</td>
                <td>Rp {{ number_format($harianTotalTunai, 0, ',', '.') }}</td>
                <td>Rp {{ number_format($harianTotalTransfer, 0, ',', '.') }}</td>
                <td>{{ number_format($harianJumlahBacaan, 0, ',', '.') }} Unit ({{ number_format($harianTotalVolume, 0, ',', '.') }} m³)</td>
            </tr>
        </tbody>
    </table>

    <p class="section-heading">1. Rincian Pembayaran Masuk ({{ $harianJumlahTransaksi }} Transaksi)</p>
    <table class="data-table" style="margin-bottom: 12px;">
        <thead>
            <tr>
                <th class="text-center" style="width: 6%;">No</th>
                <th class="text-center" style="width: 10%;">Waktu</th>
                <th class="text-left" style="width: 11%;">Unit</th>
                <th class="text-left" style="width: 28%;">Nama Pemilik</th>
                <th class="text-center" style="width: 12%;">Metode</th>
                <th class="text-right" style="width: 20%;">Nominal Bayar</th>
                <th class="text-center" style="width: 13%;">Status</th>
            </tr>
        </thead>
        <tbody>
            @forelse($pembayaranHarian->take(15) as $p)
                <tr>
                    <td class="text-center">{{ $loop->iteration }}</td>
                    <td class="text-center">{{ $p->created_at ? $p->created_at->format('H:i') : '-' }}</td>
                    <td><strong>{{ $p->tagihan->unit->nomor_rumah ?? '-' }}</strong></td>
                    <td>{{ $p->tagihan->unit->nama_pemilik ?? '-' }}</td>
                    <td class="text-center">{{ $p->metode_bayar }}</td>
                    <td class="text-right">Rp {{ number_format($p->jumlah_bayar, 0, ',', '.') }}</td>
                    <td class="text-center">{{ $p->status_pembayaran ?? 'Sukses' }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="7" class="text-center">Tidak ada transaksi pembayaran tercatat pada tanggal {{ $tanggalFormatted }}.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <p class="section-heading">2. Rincian Pencatatan Meter Lapangan ({{ $harianJumlahBacaan }} Unit)</p>
    <table class="data-table">
        <thead>
            <tr>
                <th class="text-center" style="width: 6%;">No</th>
                <th class="text-center" style="width: 10%;">Waktu</th>
                <th class="text-left" style="width: 11%;">Unit</th>
                <th class="text-left" style="width: 23%;">Petugas</th>
                <th class="text-right" style="width: 13%;">Stand Lalu</th>
                <th class="text-right" style="width: 13%;">Stand Kini</th>
                <th class="text-right" style="width: 12%;">Volume</th>
                <th class="text-center" style="width: 12%;">Status</th>
            </tr>
        </thead>
        <tbody>
            @forelse($bacaanHarian->take(15) as $b)
                @php
                    $vol = max(0, (float) $b->angka_meter - (float) $b->angka_meter_bulanlalu);
                @endphp
                <tr>
                    <td class="text-center">{{ $loop->iteration }}</td>
                    <td class="text-center">{{ $b->created_at ? $b->created_at->format('H:i') : '-' }}</td>
                    <td><strong>{{ $b->unit->nomor_rumah ?? '-' }}</strong></td>
                    <td>{{ $b->petugas->name ?? 'Petugas' }}</td>
                    <td class="text-right">{{ number_format($b->angka_meter_bulanlalu, 0, ',', '.') }} m³</td>
                    <td class="text-right">{{ number_format($b->angka_meter, 0, ',', '.') }} m³</td>
                    <td class="text-right"><strong>{{ number_format($vol, 0, ',', '.') }} m³</strong></td>
                    <td class="text-center">{{ strtoupper($b->status_verifikasi) }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="8" class="text-center">Tidak ada pencatatan meteran pada tanggal {{ $tanggalFormatted }}.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    @include('admin.partials.laporan-ttd')
</div>
