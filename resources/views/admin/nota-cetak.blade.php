<!DOCTYPE html>
<html lang="id">
<head>
    @php
        $tagihan = $tagihan ?? $pembayaran->tagihan;
        $priodeYm = preg_match('/^\d{4}-\d{2}$/', (string) $tagihan->priode) === 1
            ? substr((string) $tagihan->priode, 2, 2).substr((string) $tagihan->priode, 5, 2)
            : now()->format('ym');
        $kodeNota = 'TGH-'.$priodeYm.'-'.str_pad((string) $tagihan->id, 4, '0', STR_PAD_LEFT);
        $isLunas = ($tagihan->status_bayar === 'lunas');
    @endphp
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Rekening Air Sumur Bor #{{ $kodeNota }} — Grand Sulawesi Parepare</title>

    <!-- Favicon -->
    <link rel="icon" type="image/png" href="{{ asset('images/logo.png') }}">
    <link rel="shortcut icon" type="image/png" href="{{ asset('images/logo.png') }}">

    @vite(['resources/css/app.css', 'resources/js/app.js'])

    <style>
        body {
            font-family: 'Courier New', Courier, 'Consolas', monospace;
            color: #111827;
        }
        .ui-sans {
            font-family: 'Poppins', system-ui, sans-serif;
        }
        .nota-table {
            width: 100%;
            border-collapse: collapse;
        }
        .nota-table th,
        .nota-table td {
            border: 1px solid #334155;
            padding: 2.5px 5px;
            font-size: 11px;
            line-height: 1.28;
        }
        .nota-table th {
            background-color: #F8FAFC;
            font-weight: 700;
            text-align: center;
        }

        /* PRINT STYLES - KHUSUS CETAK 1 HALAMAN LANDSCAPE PENUH */
        @page {
            size: landscape;
            margin: 5mm 8mm;
        }
        @media print {
            html, body {
                width: 100% !important;
                height: 100% !important;
                margin: 0 !important;
                padding: 0 !important;
                background: #FFFFFF !important;
                font-size: 10px !important;
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }
            .no-print {
                display: none !important;
            }
            main {
                max-width: 100% !important;
                width: 100% !important;
                margin: 0 !important;
                padding: 0 !important;
            }
            .nota-sheet {
                width: 100% !important;
                max-width: 100% !important;
                box-shadow: none !important;
                border: 1.5px solid #1E293B !important;
                padding: 5mm 7mm !important;
                page-break-inside: avoid !important;
                break-inside: avoid !important;
                page-break-after: avoid !important;
                break-after: avoid !important;
            }
            .nota-table th,
            .nota-table td {
                padding: 2px 4px !important;
                font-size: 10px !important;
                line-height: 1.25 !important;
                border: 1px solid #334155 !important;
            }
        }
    </style>
</head>
<body class="bg-[#E2E8F0] py-6 sm:py-8 antialiased">

    {{-- Top Action Bar (No Print) --}}
    <div class="max-w-[960px] mx-auto px-4 mb-4 no-print ui-sans flex flex-col sm:flex-row items-center justify-between gap-3">
        @if($isLunas || request()->routeIs('admin.nota.cetak'))
            <a href="{{ route('admin.riwayat-pembayaran') }}" class="inline-flex items-center gap-2 text-xs font-bold text-[#334155] hover:text-[#0F172A]">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M10.5 19.5L3 12m0 0l7.5-7.5M3 12h18"/></svg>
                Kembali ke Riwayat Pembayaran
            </a>
        @else
            <a href="{{ route('admin.tagihan') }}" class="inline-flex items-center gap-2 text-xs font-bold text-[#334155] hover:text-[#0F172A]">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M10.5 19.5L3 12m0 0l7.5-7.5M3 12h18"/></svg>
                Kembali ke Daftar Tagihan
            </a>
        @endif

        <div class="flex items-center gap-2.5">
            @if(! $isLunas)
                <a href="{{ route('admin.pembayaran', ['tagihan_id' => $tagihan->id]) }}"
                   class="px-4 py-2.5 rounded-xl bg-[#2563EB] hover:bg-[#1D4ED8] text-white text-xs font-bold flex items-center gap-1.5 shadow-xs">
                    <span>Catat Pembayaran Nota Ini</span>
                </a>
            @endif
            <button onclick="window.print()" class="px-5 py-2.5 rounded-xl bg-[#0F172A] hover:bg-[#1E293B] text-white text-xs font-bold flex items-center gap-2 cursor-pointer shadow-xs">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                    <path d="M6 9V2h12v7"></path>
                    <path d="M6 18H4a2 2 0 01-2-2v-5a2 2 0 012-2h16a2 2 0 012 2v5a2 2 0 01-2 2h-2"></path>
                    <rect x="6" y="14" width="12" height="8"></rect>
                </svg>
                <span>Cetak Nota Fisik</span>
            </button>
        </div>
    </div>

    @php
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

    {{-- ==================== LEMBAR NOTA RESMI MITRA (PT. ARISTA JAYA - GRAND SULAWESI PAREPARE) ==================== --}}
    <main class="max-w-[960px] mx-auto px-4">
        <div class="nota-sheet bg-white border border-[#94A3B8] shadow-md p-5 sm:p-6">

            {{-- 1. KOP NOTA MITRA --}}
            <div class="flex items-start justify-between gap-4 pb-2 border-b-2 border-[#1E293B]">
                <div class="w-36 shrink-0 text-center">
                    <svg viewBox="0 0 100 72" class="w-12 h-9 mx-auto" fill="none" xmlns="http://www.w3.org/2000/svg">
                        <path d="M50 4L14 28V66H86V28L50 4Z" stroke="#1E293B" stroke-width="3.5" fill="none"/>
                        <text x="50" y="54" text-anchor="middle" font-family="Georgia, serif" font-size="30" font-weight="bold" fill="#1E293B">AJ</text>
                    </svg>
                    <p class="text-[9px] font-bold tracking-wide text-[#0F172A] leading-tight mt-0.5">PT. ARISTA JAYA</p>
                    <p class="text-[7.5px] text-[#334155] leading-tight">General Kontraktor & Real Estate</p>
                </div>

                <div class="flex-1 text-center pr-4">
                    <p class="text-[11px] font-bold tracking-widest uppercase text-[#0F172A]">PERUMAHAN</p>
                    <h1 class="text-[16px] font-extrabold tracking-wider uppercase text-[#0F172A] leading-tight">
                        GRAND SULAWESI PAREPARE
                    </h1>
                    <p class="text-[8.5px] text-[#334155] mt-0.5 leading-snug">
                        KANTOR PUSAT : Jl. Tun Abdul Razak-Perum Bumi Aroepala Ruko 10-12 Telp/Fax 2079998-8223011 Gowa
                    </p>
                    <p class="text-[8.5px] text-[#334155] leading-snug">
                        CABANG PAREPARE : Jl. Jend. M. Yusuf/Lingkar Blok A No.12 Kel. Lompoe-Kec. Bacukiki Telp. 0421-3313537
                    </p>
                </div>
            </div>

            {{-- Subjudul Rekening --}}
            <div class="text-center py-1.5">
                <p class="text-[11.5px] font-bold tracking-widest uppercase text-[#0F172A]">REKENING AIR SUMUR BOR</p>
                <p class="text-[11px] font-bold tracking-wider uppercase text-[#0F172A]">BULAN {{ $periodeLabel }}</p>
            </div>

            {{-- 2. TABEL IDENTITAS PELANGGAN --}}
            <table class="nota-table mb-2">
                <tr>
                    <td class="w-[15%] font-bold">No. Langg</td>
                    <td class="w-[15%] font-bold">Gol. Tarif</td>
                    <td class="w-[13%] font-bold">Tn/Ny. :</td>
                    <td class="w-[57%] text-center font-bold uppercase">{{ $tagihan->unit->nama_pemilik ?? 'WARGA GRAND SULAWESI' }}</td>
                </tr>
                <tr>
                    <td class="font-bold">{{ $tagihan->unit->nomor_rumah ?? '—' }}</td>
                    <td class="text-center">RT-1</td>
                    <td class="font-bold">Alamat :</td>
                    <td class="text-center font-bold">{{ $tagihan->unit->nomor_rumah ?? '—' }} ({{ $tagihan->unit->blok->nama_blok ?? 'Blok A' }})</td>
                </tr>
            </table>

            {{-- 3. DUA TABEL BERDAMPINGAN: HARGA AIR (KIRI) & ADM DLL (KANAN) --}}
            <div class="flex flex-row gap-3 mb-2 w-full">
                {{-- Kiri: Harga Satuan & Pemakaian --}}
                <div class="w-[58%]">
                    <table class="nota-table">
                        <thead>
                            <tr>
                                <th colspan="2">Harga Satuan</th>
                                <th class="w-[18%]">Pemakaian</th>
                                <th class="w-[30%]">Harga Air</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rincianBlok as $tier)
                                <tr>
                                    <td class="w-[24%]">{{ $tier['blok'] }}</td>
                                    <td class="w-[28%] text-right">Rp {{ number_format((float) $tier['tarif_per_m3'], 0, ',', '.') }}</td>
                                    <td class="text-center">{{ number_format((float) $tier['volume'], 0) }}</td>
                                    <td class="text-right">Rp {{ number_format((float) $tier['subtotal'], 0, ',', '.') }}</td>
                                </tr>
                            @endforeach
                            <tr class="font-bold bg-[#F8FAFC]">
                                <td colspan="3" class="text-center">TOTAL</td>
                                <td class="text-right">Rp {{ number_format($hargaAir, 0, ',', '.') }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                {{-- Kanan: ADM dll. --}}
                <div class="w-[42%]">
                    <table class="nota-table">
                        <thead>
                            <tr>
                                <th colspan="2">ADM dll.</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td class="w-[45%]">Pem Meter</td>
                                <td class="text-right">-</td>
                            </tr>
                            <tr>
                                <td>PPN 10%</td>
                                <td class="text-right">Rp -</td>
                            </tr>
                            <tr>
                                <td>Biaya ADM</td>
                                <td class="text-right">Rp {{ number_format($biayaAdm, 0, ',', '.') }}</td>
                            </tr>
                            <tr class="font-bold bg-[#F8FAFC]">
                                <td>TOTAL</td>
                                <td class="text-right">Rp {{ number_format($biayaAdm, 0, ',', '.') }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            {{-- 4. BAGIAN BAWAH: STAND METER + STATUS (KIRI), TTD DIGITAL BER-QR RSA-2048 (TENGAH), TOTAL BAYAR (KANAN) --}}
            <div class="flex flex-row gap-3 items-start pt-1 w-full">

                {{-- Kolom Kiri: Stand Meter & Info Kriptografi Nota --}}
                <div class="w-[34%] space-y-2">
                    <table class="nota-table text-center">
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

                    <div class="border border-[#334155] bg-[#F8FAFC] p-2 text-[9px] leading-relaxed text-[#1E293B] space-y-0.5">
                        <div class="flex justify-between gap-2">
                            <span>No. Nota</span>
                            <strong class="text-[#0F172A]">{{ $kodeNota }}</strong>
                        </div>
                        <div class="flex justify-between gap-2">
                            <span>Status</span>
                            <strong class="text-[#0F172A]">{{ $isLunas ? 'LUNAS ('.($pembayaran->metode_bayar ?? 'Tunai').')' : 'BELUM DIBAYAR' }}</strong>
                        </div>
                        <div class="flex justify-between gap-2">
                            <span>Jatuh Tempo</span>
                            <strong class="text-[#0F172A]">{{ \Carbon\Carbon::parse($tagihan->tgl_jatuh_tempo)->format('d/m/Y') }}</strong>
                        </div>
                        <div class="pt-0.5 border-t border-[#CBD5E1] text-[7.5px] text-[#475569] break-all">
                            SHA256: {{ substr($hashSha256, 0, 20) }}...
                        </div>
                    </div>
                </div>

                {{-- Kolom Tengah: KOLOM TANDA TANGAN DIGITAL (QR CODE RSA-2048 TEPAT DI POSISI TTD) --}}
                <div class="w-[24%] flex flex-col items-center justify-center text-center px-1.5 py-0.5">
                    <p class="text-[10px] font-bold text-[#0F172A] leading-tight">Ttd.</p>
                    <a href="{{ $qrPayload }}" target="_blank" title="Scan QR untuk verifikasi & melihat tanda tangan digital"
                       class="mt-1 mb-1 block w-[82px] h-[82px] bg-white p-1 border border-[#334155] [&>svg]:w-full [&>svg]:h-full hover:border-[#2563EB] transition-colors">
                        {!! $qrSvg !!}
                    </a>
                    <span class="text-[7px] font-bold uppercase tracking-wider text-[#334155] leading-tight">
                        TTD DIGITAL RSA-2048
                    </span>
                    <p class="text-[10px] font-bold underline text-[#0F172A] mt-1 leading-tight">Admin</p>
                    <p class="text-[9px] text-[#334155] leading-tight">PT. Arista Jaya</p>
                </div>

                {{-- Kolom Kanan: Ringkasan Total Bayar & Denda --}}
                <div class="w-[42%] space-y-1.5">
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
                                <td class="text-right">Rp {{ number_format($denda, 0, ',', '.') }}</td>
                            </tr>
                            <tr class="font-bold bg-[#F8FAFC]">
                                <td colspan="2">TOTAL BAYAR</td>
                                <td class="text-right text-[12px]">Rp {{ number_format($totalBayar, 0, ',', '.') }}</td>
                            </tr>
                        </tbody>
                    </table>

                    <p class="text-[8px] text-[#475569] leading-snug text-right">
                        * Nota ini ditandatangani secara elektronik (RSA-2048 + SHA-256). Pindai QR pada kolom <strong>Ttd.</strong> untuk melihat tanda tangan &amp; validasi keaslian nota.
                    </p>
                </div>

            </div>

        </div>
    </main>

</body>
</html>
