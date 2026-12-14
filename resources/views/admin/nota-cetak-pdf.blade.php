<!DOCTYPE html>
<html lang="id">
<head>
    @php
        $tagihan = $tagihan ?? $pembayaran->tagihan;
        $priodeYm = preg_match('/^\d{4}-\d{2}$/', (string) $tagihan->priode) === 1
            ? substr((string) $tagihan->priode, 2, 2).substr((string) $tagihan->priode, 5, 2)
            : now()->format('ym');
        $kodeNota = 'TGH-'.$priodeYm.'-'.str_pad((string) $tagihan->id, 4, '0', STR_PAD_LEFT);

        $volume = (float) ($tagihan->volume_pemakaian ?? 0);
        $meterLalu = (float) ($tagihan->bacaanMeter?->angka_meter_bulanlalu ?? 0);
        $meterKini = (float) ($tagihan->bacaanMeter?->angka_meter ?? ($meterLalu + $volume));

        $rincianBlok = $rincianTarif['rincian_blok'] ?? [
            ['blok' => '0 - 10 m³', 'volume' => min(10, $volume), 'tarif_per_m3' => 2000, 'subtotal' => min(10, $volume) * 2000],
            ['blok' => '11 - 20 m³', 'volume' => max(0, min(10, $volume - 10)), 'tarif_per_m3' => 3000, 'subtotal' => max(0, min(10, $volume - 10)) * 3000],
            ['blok' => '> 20 m³', 'volume' => max(0, $volume - 20), 'tarif_per_m3' => 5000, 'subtotal' => max(0, $volume - 20) * 5000],
        ];
        $hargaAir = (float) ($rincianTarif['harga_air'] ?? collect($rincianBlok)->sum('subtotal'));
        $biayaAdm = (float) ($tagihan->biaya_admin ?? $rincianTarif['biaya_admin'] ?? 11000);
        $totalTagihanDb = (float) ($tagihan->total_tagihan ?? ($hargaAir + $biayaAdm));
        $denda = isset($pembayaran) && $pembayaran
            ? max((float) ($tagihan->denda ?? 0), max(0, (float) $pembayaran->jumlah_bayar - $totalTagihanDb))
            : $tagihan->getDendaEfektif();
        $totalBayar = isset($pembayaran) && $pembayaran
            ? (float) $pembayaran->jumlah_bayar
            : ($totalTagihanDb + $denda);

        try {
            $periodeDate = \Carbon\Carbon::createFromFormat('!Y-m', (string) $tagihan->priode);
            $periodeLabel = strtoupper($periodeDate->translatedFormat('F Y'));
        } catch (\Throwable) {
            $periodeLabel = strtoupper(\Carbon\Carbon::now()->translatedFormat('F Y'));
        }
    @endphp
    <meta charset="utf-8">
    <title>Rekening Air Sumur Bor #{{ $kodeNota }} — Grand Sulawesi Parepare</title>
    <style>
        @page {
            size: A5 landscape;
            margin: 7mm 9mm;
        }
        body {
            font-family: DejaVu Sans Mono, Courier New, monospace;
            color: #111827;
            font-size: 9px;
            line-height: 1.28;
            margin: 0;
            padding: 0;
        }
        table {
            border-collapse: collapse;
        }
        .full-w {
            width: 100%;
        }
        .kop-table {
            width: 100%;
            border-bottom: 1.5px solid #1E293B;
            margin-bottom: 5px;
        }
        .kop-logo-cell {
            width: 24%;
            text-align: center;
            vertical-align: middle;
            padding-bottom: 4px;
        }
        .kop-title-cell {
            width: 76%;
            text-align: center;
            vertical-align: middle;
            padding-right: 24px;
            padding-bottom: 4px;
        }
        .nota-table {
            width: 100%;
            border-collapse: collapse;
        }
        .nota-table th,
        .nota-table td {
            border: 1px solid #334155;
            padding: 2.5px 4px;
            font-size: 8.5px;
            line-height: 1.25;
        }
        .nota-table th {
            background-color: #F8FAFC;
            font-weight: bold;
            text-align: center;
        }
        .text-center {
            text-align: center;
        }
        .text-right {
            text-align: right;
        }
        .font-bold {
            font-weight: bold;
        }
        .bg-soft {
            background-color: #F8FAFC;
        }
        .ttd-box {
            width: 135px;
            margin: 5px auto 0 auto;
            text-align: center;
        }
    </style>
</head>
<body>
    {{-- 1. KOP NOTA RESMI PT. ARISTA JAYA --}}
    <table class="kop-table">
        <tr>
            <td class="kop-logo-cell">
                @if(! empty($logoDataUri))
                    <img src="{{ $logoDataUri }}" alt="Logo PT. Arista Jaya" style="width: 44px; height: auto;">
                @endif
                <div style="font-size: 8px; font-weight: bold; margin-top: 2px;">PT. ARISTA JAYA</div>
                <div style="font-size: 6.5px; color: #334155;">General Kontraktor dan Real Estate</div>
            </td>
            <td class="kop-title-cell">
                <div style="font-size: 9.5px; font-weight: bold; letter-spacing: 1px;">PERUMAHAN</div>
                <div style="font-size: 13.5px; font-weight: bold; letter-spacing: 0.8px;">GRAND SULAWESI PAREPARE</div>
                <div style="font-size: 7px; color: #334155; margin-top: 2px;">
                    KANTOR PUSAT : Jl. Tun Abdul Razak-Perum Bumi Aroepala Ruko 10-12 Telp/Fax 2079998-8223011 Gowa
                </div>
                <div style="font-size: 7px; color: #334155;">
                    CABANG PAREPARE : Jl. Jend. M. Yusuf/Lingkar Blok A No.12 Kel. Lompoe-Kec. Bacukiki Telp. 0421-3313537
                </div>
            </td>
        </tr>
    </table>

    {{-- Subjudul --}}
    <div class="text-center" style="margin-bottom: 5px;">
        <div style="font-size: 9.5px; font-weight: bold; letter-spacing: 1px;">REKENING AIR SUMUR BOR</div>
        <div style="font-size: 9px; font-weight: bold;">BULAN {{ $periodeLabel }}</div>
    </div>

    {{-- 2. IDENTITAS PELANGGAN --}}
    <table class="nota-table" style="margin-bottom: 6px;">
        <tr>
            <td style="width: 14%;" class="font-bold">No. Langg</td>
            <td style="width: 14%;" class="font-bold">Gol. Tarif</td>
            <td style="width: 13%;" class="font-bold">Tn/Ny. :</td>
            <td style="width: 59%; text-transform: uppercase;" class="text-center font-bold">{{ $tagihan->unit->nama_pemilik ?? 'WARGA GRAND SULAWESI' }}</td>
        </tr>
        <tr>
            <td class="font-bold">{{ $tagihan->unit->nomor_rumah ?? '—' }}</td>
            <td class="text-center">RT-1</td>
            <td class="font-bold">Alamat :</td>
            <td class="text-center font-bold">{{ $tagihan->unit->nomor_rumah ?? '—' }}</td>
        </tr>
    </table>

    {{-- 3. HARGA AIR (KIRI) & ADM DLL (KANAN) --}}
    <table class="full-w" style="margin-bottom: 6px;">
        <tr>
            <td style="width: 54%; vertical-align: top; padding-right: 10px;">
                <table class="nota-table">
                    <thead>
                        <tr>
                            <th colspan="2">Harga Satuan</th>
                            <th style="width: 19%;">Pemakaian</th>
                            <th style="width: 30%;">Harga Air</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rincianBlok as $tier)
                            <tr>
                                <td style="width: 24%;">{{ $tier['blok'] }}</td>
                                <td style="width: 27%;" class="text-right">Rp {{ number_format((float) $tier['tarif_per_m3'], 0, ',', '.') }}</td>
                                <td class="text-center">{{ number_format((float) $tier['volume'], 0) }}</td>
                                <td class="text-right">Rp {{ number_format((float) $tier['subtotal'], 0, ',', '.') }}</td>
                            </tr>
                        @endforeach
                        <tr class="font-bold bg-soft">
                            <td colspan="3" class="text-center">TOTAL</td>
                            <td class="text-right">Rp {{ number_format($hargaAir, 0, ',', '.') }}</td>
                        </tr>
                    </tbody>
                </table>
            </td>
            <td style="width: 46%; vertical-align: top; padding-left: 10px;">
                <table class="nota-table">
                    <thead>
                        <tr>
                            <th colspan="2">ADM dll.</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td style="width: 45%;">Pem Meter</td>
                            <td class="text-right">&nbsp;</td>
                        </tr>
                        <tr>
                            <td>PPN 10%</td>
                            <td class="text-right">Rp &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;-</td>
                        </tr>
                        <tr>
                            <td>Biaya ADM</td>
                            <td class="text-right">Rp {{ number_format($biayaAdm, 0, ',', '.') }}</td>
                        </tr>
                        <tr class="font-bold bg-soft">
                            <td>TOTAL</td>
                            <td class="text-right">Rp {{ number_format($biayaAdm, 0, ',', '.') }}</td>
                        </tr>
                    </tbody>
                </table>
            </td>
        </tr>
    </table>

    {{-- 4. BAGIAN BAWAH: STAND METER + TTD QR (KIRI) & RINGKASAN TOTAL BAYAR (KANAN) --}}
    <table class="full-w">
        <tr>
            <td style="width: 54%; vertical-align: top; padding-right: 10px;">
                <table class="nota-table text-center" style="width: 78%;">
                    <thead>
                        <tr>
                            <th>Bulan Ini</th>
                            <th>Bulan Lalu</th>
                            <th>Pemakaian</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="font-bold">
                            <td>{{ number_format($meterKini, 0) }}</td>
                            <td>{{ number_format($meterLalu, 0) }}</td>
                            <td>{{ number_format($volume, 0) }}</td>
                        </tr>
                    </tbody>
                </table>

                <div class="ttd-box" style="margin-left: 18px;">
                    <div style="font-size: 8.5px; font-weight: bold;">Ttd.</div>
                    @if(! empty($qrDataUri))
                        <div style="margin: 3px auto; width: 64px; height: 64px; border: 1px solid #334155; padding: 2px; background: #FFFFFF;">
                            <img src="{{ $qrDataUri }}" alt="QR Tanda Tangan Digital RSA-2048" style="width: 60px; height: 60px; display: block;">
                        </div>
                    @endif
                    <div style="font-size: 6px; font-weight: bold; color: #334155; letter-spacing: 0.4px;">TTD DIGITAL RSA-2048</div>
                    <div style="font-size: 8.5px; font-weight: bold; text-decoration: underline; margin-top: 2px;">Admin</div>
                    <div style="font-size: 8px; color: #334155;">PT. Arista Jaya</div>
                </div>
            </td>
            <td style="width: 46%; vertical-align: top; padding-left: 10px;">
                <table class="nota-table">
                    <thead>
                        <tr>
                            <th>Harga Air</th>
                            <th>ADM dll.</th>
                            <th>TOTAL BAYAR</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="font-bold text-right">
                            <td>Rp {{ number_format($hargaAir, 0, ',', '.') }}</td>
                            <td>Rp {{ number_format($biayaAdm, 0, ',', '.') }}</td>
                            <td>Rp {{ number_format($hargaAir + $biayaAdm, 0, ',', '.') }}</td>
                        </tr>
                        <tr>
                            <td colspan="2" class="font-bold">DENDA</td>
                            <td class="text-right">
                                @if($denda > 0)
                                    Rp {{ number_format($denda, 0, ',', '.') }}
                                @else
                                    &nbsp;
                                @endif
                            </td>
                        </tr>
                        <tr class="font-bold bg-soft">
                            <td colspan="2">TOTAL BAYAR</td>
                            <td class="text-right" style="font-size: 9.5px;">Rp {{ number_format($totalBayar, 0, ',', '.') }}</td>
                        </tr>
                    </tbody>
                </table>

                @if(! empty($hashSha256))
                    <div style="margin-top: 6px; padding-top: 4px; border-top: 1px dashed #CBD5E1; font-size: 6.5px; line-height: 1.3; color: #475569;">
                        <div style="font-weight: bold; color: #334155;">SIDIK JARI SHA-256:</div>
                        <div style="font-family: 'Courier New', monospace; word-break: break-all; color: #0F172A;">{{ $hashSha256 }}</div>
                    </div>
                @endif
            </td>
        </tr>
    </table>
</body>
</html>
