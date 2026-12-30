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
            padding: 3px 6px;
            font-size: 11px;
            line-height: 1.3;
        }
        .nota-table th {
            background-color: #F8FAFC;
            font-weight: 700;
            text-align: center;
        }

        /* PRINT STYLES - SETENGAH LEMBAR CONTINUOUS FORM, 9,5 x 5,5 INCI (TEPI 0,5 INCI = JALUR LUBANG) */
        @page {
            size: 9.5in 5.5in;
            /* Margin 0 supaya browser tidak menambah tanggal, judul, dan alamat web; jaraknya diatur di body */
            margin: 0;
        }
        @media print {
            html {
                margin: 0 !important;
                padding: 0 !important;
            }
            body {
                width: 100% !important;
                height: auto !important;
                margin: 0 !important;
                padding: 0.35in 0.9in 0 !important;
                box-sizing: border-box !important;
                background: #FFFFFF !important;
                font-size: 10px !important;
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }
            /* Hitam penuh supaya jelas di printer dot matrix */
            .nota-sheet,
            .nota-sheet * {
                color: #000000 !important;
                border-color: #000000 !important;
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
                border: 0 !important;
                padding: 0 !important;
                page-break-inside: avoid !important;
                break-inside: avoid !important;
                page-break-after: avoid !important;
                break-after: avoid !important;
            }
            .nota-table th,
            .nota-table td {
                padding: 3px 5px !important;
                font-size: 11px !important;
                line-height: 1.25 !important;
                border: 1px solid #334155 !important;
            }
            .print-blocked-sheet {
                display: none !important;
            }
            .print-blocked-notice {
                display: block !important;
            }
        }
        .print-blocked-notice {
            display: none;
        }
    </style>
</head>
<body class="bg-[#E2E8F0] py-6 sm:py-8 antialiased">

    @php
        $pdfStreamUrl = request()->fullUrlWithQuery(['format' => 'pdf', 'download' => null]);
        $pdfDownloadUrl = request()->fullUrlWithQuery(['format' => 'pdf', 'download' => 1]);
    @endphp

    {{-- Top Action Bar (No Print) --}}
    <div class="max-w-[920px] mx-auto px-4 mb-4 no-print ui-sans flex flex-col sm:flex-row items-center justify-between gap-3">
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

        <div class="flex flex-wrap items-center justify-end gap-2">
            @if($isLunas)
                <a href="{{ $pdfStreamUrl }}" target="_blank"
                   class="px-4 py-2.5 rounded-xl bg-[#2563EB] hover:bg-[#1D4ED8] text-white text-xs font-bold flex items-center gap-1.5 shadow-xs transition-colors">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 00-3.375-3.375h-1.5A1.125 1.125 0 0113.5 7.125v-1.5a3.375 3.375 0 00-3.375-3.375H8.25m2.25 0H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 00-9-9z"/></svg>
                    <span>Buka PDF</span>
                </a>
                <a href="{{ $pdfDownloadUrl }}"
                   class="px-4 py-2.5 rounded-xl bg-white hover:bg-[#F8FAFC] border border-[#CBD5E1] text-[#0F172A] text-xs font-bold flex items-center gap-1.5 shadow-xs transition-colors">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75V16.5M16.5 12L12 16.5m0 0L7.5 12m4.5 4.5V3"/></svg>
                    <span>Unduh PDF</span>
                </a>
                <button onclick="window.print()" class="px-4 py-2.5 rounded-xl bg-[#0F172A] hover:bg-[#1E293B] text-white text-xs font-bold flex items-center gap-2 cursor-pointer shadow-xs transition-colors">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                        <path d="M6 9V2h12v7"></path>
                        <path d="M6 18H4a2 2 0 01-2-2v-5a2 2 0 012-2h16a2 2 0 012 2v5a2 2 0 01-2 2h-2"></path>
                        <rect x="6" y="14" width="12" height="8"></rect>
                    </svg>
                    <span>Cetak Langsung</span>
                </button>
            @else
                <span class="px-3 py-2 rounded-xl bg-[#FEF3C7] border border-[#FCD34D] text-[#92400E] text-xs font-bold">
                    Pratinjau Tagihan (Cetak aktif setelah lunas)
                </span>
                <a href="{{ route('admin.pembayaran', ['tagihan_id' => $tagihan->id]) }}"
                   class="px-4 py-2.5 rounded-xl bg-[#2563EB] hover:bg-[#1D4ED8] text-white text-xs font-bold flex items-center gap-1.5 shadow-xs transition-colors">
                    <span>Catat Pembayaran</span>
                </a>
            @endif
        </div>
    </div>

    @if(session('error'))
        <div class="max-w-[920px] mx-auto px-4 mb-3 no-print ui-sans">
            <div class="p-3 rounded-xl bg-[#FEF2F2] border border-[#FECACA] text-xs font-semibold text-[#B91C1C]">
                {{ session('error') }}
            </div>
        </div>
    @endif

    @php
        $volume = (float) ($tagihan->volume_pemakaian ?? 0);
        $meterLalu = (float) ($tagihan->bacaanMeter?->angka_meter_bulanlalu ?? 0);
        $meterKini = (float) ($tagihan->bacaanMeter?->angka_meter ?? ($meterLalu + $volume));

        $rincianBlok = $rincianTarif['rincian_blok'] ?? [
            ['blok' => '0 - 10 m³', 'volume' => min(10, $volume), 'tarif_per_m3' => 5000, 'subtotal' => min(10, $volume) * 5000],
            ['blok' => '11 - 20 m³', 'volume' => max(0, min(10, $volume - 10)), 'tarif_per_m3' => 6000, 'subtotal' => max(0, min(10, $volume - 10)) * 6000],
            ['blok' => '> 20 m³', 'volume' => max(0, $volume - 20), 'tarif_per_m3' => 7000, 'subtotal' => max(0, $volume - 20) * 7000],
        ];
        $hargaHitung = (float) ($rincianTarif['harga_air'] ?? collect($rincianBlok)->sum('subtotal'));
        $biayaAdm = (float) ($tagihan->biaya_admin ?? $rincianTarif['biaya_admin'] ?? 11000);
        $totalTagihanDb = (float) ($tagihan->total_tagihan ?? ($hargaHitung + $biayaAdm));
        // Harga air diambil dari tagihan tersimpan (bisa nominal manual atau tarif lama).
        $hargaAir = max(0, $totalTagihanDb - $biayaAdm);
        if (abs($hargaAir - $hargaHitung) >= 1) {
            $rincianBlok = [['blok' => 'Sesuai tagihan', 'volume' => $volume, 'tarif_per_m3' => null, 'subtotal' => $hargaAir]];
        }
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
    @if(! $isLunas)
        <div class="print-blocked-notice p-6 text-center ui-sans font-bold text-sm">
            Tagihan belum dilunasi. Cetak nota hanya diizinkan setelah pembayaran lunas.
        </div>
    @endif
    @if($isLunas)
        <p class="max-w-[920px] mx-auto px-4 mb-3 no-print ui-sans text-xs text-[#475569]">
            Ukuran kertas nota: <strong>9,5 × 5,5 inci</strong>. Di jendela cetak, pilih printer nota atau <strong>Save as PDF</strong>, bukan Microsoft Print to PDF.
        </p>
    @endif
    <main class="max-w-[920px] mx-auto px-4 {{ $isLunas ? '' : 'print-blocked-sheet' }}">
        <div class="nota-sheet bg-white border border-[#94A3B8] shadow-md px-6 py-5 sm:px-8 sm:py-6">

            {{-- 1. KOP NOTA MITRA (PERSIS FORMAT RESMI PT. ARISTA JAYA) --}}
            <div class="flex items-start justify-between gap-4 pb-2 border-b-[1.5px] border-[#1E293B]">
                <div class="w-40 shrink-0 text-center">
                    <img src="{{ asset('images/logo-arista-jaya.png') }}"
                         alt="Logo PT. Arista Jaya"
                         class="w-14 h-auto mx-auto object-contain">
                    <p class="text-[9.5px] font-bold tracking-wide text-[#0F172A] leading-tight mt-0.5">PT. ARISTA JAYA</p>
                    <p class="text-[7.5px] text-[#334155] leading-tight">General Kontraktor dan Real Estate</p>
                </div>

                <div class="flex-1 text-center pr-6">
                    <p class="text-[11px] font-bold tracking-widest uppercase text-[#0F172A]">PERUMAHAN</p>
                    <h1 class="text-[16px] font-extrabold tracking-wider uppercase text-[#0F172A] leading-tight">
                        GRAND SULAWESI PAREPARE
                    </h1>
                    <p class="text-[8.5px] text-[#334155] mt-1 leading-snug">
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
                @if(! $isLunas)
                    <span class="inline-block mt-1 px-2.5 py-0.5 rounded bg-white border border-[#DC2626] text-[9.5px] font-extrabold tracking-widest uppercase text-[#DC2626]">
                        BELUM DIBAYAR — PRATINJAU (TIDAK DAPAT DICETAK)
                    </span>
                @endif
            </div>

            {{-- 2. TABEL IDENTITAS PELANGGAN --}}
            <table class="nota-table mb-2.5">
                <tr>
                    <td class="w-[14%] font-bold">No. Langg</td>
                    <td class="w-[14%] font-bold">Gol. Tarif</td>
                    <td class="w-[13%] font-bold">Tn/Ny. :</td>
                    <td class="w-[59%] text-center font-bold uppercase">{{ $tagihan->unit->nama_pemilik ?? 'WARGA GRAND SULAWESI' }}</td>
                </tr>
                <tr>
                    <td class="font-bold">{{ $tagihan->unit->nomor_rumah ?? '—' }}</td>
                    <td class="text-center">RT-1</td>
                    <td class="font-bold">Alamat :</td>
                    <td class="text-center font-bold">{{ $tagihan->unit->nomor_rumah ?? '—' }}</td>
                </tr>
            </table>

            {{-- 3. DUA TABEL BERDAMPINGAN: HARGA AIR (KIRI) & ADM DLL (KANAN) --}}
            <div class="flex flex-row justify-between gap-6 mb-2.5 w-full">
                {{-- Kiri: Harga Satuan & Pemakaian --}}
                <div class="w-[54%]">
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
                                    <td class="w-[28%] text-right">{{ $tier['tarif_per_m3'] === null ? '-' : 'Rp '.number_format((float) $tier['tarif_per_m3'], 0, ',', '.') }}</td>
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
                                <td class="text-right">&nbsp;</td>
                            </tr>
                            <tr>
                                <td>PPN 10%</td>
                                <td class="text-right">Rp &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;-</td>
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

            {{-- 4. BAGIAN BAWAH (PERSIS FORMAT ASLI: STAND METER + TTD DI KIRI, TOTAL BAYAR DI KANAN — TANPA KOTAK STATUS) --}}
            <div class="flex flex-row justify-between gap-6 items-start pt-1 w-full">

                {{-- Kolom Kiri: Stand Meter & Tanda Tangan --}}
                <div class="w-[44%] space-y-2">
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
                                <td>{{ $tagihan->bacaanMeter ? number_format($meterKini, 0) : '-' }}</td>
                                <td>{{ $tagihan->bacaanMeter ? number_format($meterLalu, 0) : '-' }}</td>
                                <td>{{ number_format($volume, 0) }}</td>
                            </tr>
                        </tbody>
                    </table>

                    <div class="pt-1 flex flex-col items-center justify-center text-center w-44 mx-auto">
                        <p class="text-[10.5px] font-bold text-[#0F172A] leading-tight">Ttd.</p>
                        <div class="h-[64px]"></div>
                        <p class="text-[10.5px] font-bold underline text-[#0F172A] mt-1 leading-tight">Admin</p>
                        <p class="text-[9.5px] text-[#334155] leading-tight">PT. Arista Jaya</p>
                    </div>
                </div>

                {{-- Kolom Kanan: Ringkasan Harga Air, ADM dll., DENDA, TOTAL BAYAR --}}
                <div class="w-[42%]">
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
                            <tr class="font-bold bg-[#F8FAFC]">
                                <td colspan="2">TOTAL BAYAR</td>
                                <td class="text-right text-[11.5px]">Rp {{ number_format($totalBayar, 0, ',', '.') }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

            </div>

        </div>
    </main>

</body>
</html>
