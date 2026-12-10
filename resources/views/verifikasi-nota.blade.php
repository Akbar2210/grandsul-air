<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Verifikasi Nota — Pengelolaan Air Terintegrasi Grand Sulawesi</title>

    <!-- Favicon -->
    <link rel="icon" type="image/png" href="{{ asset('images/logo.png') }}">
    <link rel="shortcut icon" type="image/png" href="{{ asset('images/logo.png') }}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>body { font-family: 'Poppins', sans-serif !important; }</style>
</head>
<body class="bg-[#0B132B] min-h-screen flex justify-center antialiased">
    <div class="w-full max-w-[430px] min-h-screen bg-[#F1F5F9] p-4 flex flex-col gap-4">

        <header class="bg-[#0F172A] text-white rounded-2xl p-4 flex items-center gap-3">
            <div class="w-10 h-10 rounded-xl bg-[#1E293B] p-1.5 shrink-0">
                <x-brand-logo class="w-full h-full object-contain" />
            </div>
            <div>
                <p class="text-xs font-extrabold tracking-wide">GRAND SULAWESI AIR</p>
                <p class="text-[10px] text-[#00F2FE] font-semibold">Verifikasi Keaslian Nota Digital</p>
            </div>
        </header>

        @php
            $ok = (bool) ($result['is_authentic'] ?? false);
            $statusBayar = (string) ($result['data_nota']['status_bayar'] ?? 'belum_lunas');
            $isLunas = $ok && $statusBayar === 'lunas';
            $isUnpaidAuthentic = $ok && ! $isLunas;
        @endphp

        <div class="rounded-2xl p-5 text-center border-2 {{ $isLunas ? 'bg-[#DCFCE7] border-[#16A34A]' : ($isUnpaidAuthentic ? 'bg-[#E2E8F0]/75 border-[#94A3B8]' : 'bg-[#FEE2E2] border-[#DC2626]') }}">
            <div class="w-16 h-16 mx-auto rounded-full flex items-center justify-center {{ $isLunas ? 'bg-[#16A34A]' : ($isUnpaidAuthentic ? 'bg-[#64748B]' : 'bg-[#DC2626]') }}">
                @if($ok)
                    <svg class="w-9 h-9 text-white" fill="none" stroke="currentColor" stroke-width="3" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4.5 12.75l6 6 9-13.5"/></svg>
                @else
                    <svg class="w-9 h-9 text-white" fill="none" stroke="currentColor" stroke-width="3" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                @endif
            </div>
            <h1 class="mt-3 text-base font-extrabold {{ $isLunas ? 'text-[#166534]' : ($isUnpaidAuthentic ? 'text-[#334155]' : 'text-[#991B1B]') }}">{{ $result['status_label'] }}</h1>
            <p class="text-xs mt-1 {{ $isLunas ? 'text-[#166534]' : ($isUnpaidAuthentic ? 'text-[#475569]' : 'text-[#991B1B]') }}">{{ $result['reason'] }}</p>
        </div>

        @if($ok)
            <div class="rounded-2xl border-2 p-4 text-center shadow-xs {{ $isLunas ? 'bg-white border-[#BBF7D0]' : 'bg-[#F8FAFC]/75 border-[#CBD5E1] opacity-75' }}">
                <div class="flex items-center justify-between gap-2 pb-2 mb-3 border-b border-[#E2E8F0]">
                    <span class="text-xs font-bold {{ $isLunas ? 'text-[#0F172A]' : 'text-[#475569]' }}">Tanda Tangan Digital Terenkripsi</span>
                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold {{ $isLunas ? 'bg-[#DCFCE7] text-[#166534]' : 'bg-[#E2E8F0] text-[#475569]' }}">
                        <svg class="w-3 h-3" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75m-3-7.036A11.959 11.959 0 013.598 6 11.99 11.99 0 003 9.749c0 5.592 3.824 10.29 9 11.623 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285z"/></svg>
                        {{ $isLunas ? 'RSA-2048 SAH' : 'BELUM LUNAS' }}
                    </span>
                </div>

                <div class="relative rounded-xl border border-dashed border-[#CBD5E1] px-4 py-3 flex flex-col items-center justify-center {{ $isLunas ? 'bg-[#F8FAFC]' : 'bg-[#E2E8F0]/40' }}">
                    <img src="{{ asset('images/ttd-pengelola.png') }}"
                         alt="Tanda Tangan Digital Admin Pengelola Air PT. Arista Jaya"
                         class="h-24 w-auto object-contain select-none pointer-events-none {{ $isLunas ? '' : 'opacity-40 grayscale' }}">
                    <div class="mt-2 pt-2 border-t border-[#CBD5E1] w-48">
                        <p class="text-xs font-extrabold {{ $isLunas ? 'text-[#0F172A]' : 'text-[#475569]' }}">Admin Pengelola Air</p>
                        <p class="text-[10px] font-medium {{ $isLunas ? 'text-[#475569]' : 'text-[#64748B]' }}">PT. Arista Jaya • Grand Sulawesi Parepare</p>
                    </div>
                </div>

                <p class="mt-2.5 text-[10px] text-[#64748B] leading-relaxed">
                    @if($isLunas)
                        Tanda tangan digital ini dilindungi enkripsi <strong>RSA-2048</strong> dan sidik jari <strong>SHA-256</strong> sehingga terjamin asli dan tidak dapat dipalsukan.
                    @else
                        Tagihan ini terdaftar sah secara kriptografis, namun <strong>belum berstatus lunas</strong>. Tampilan akan otomatis berwarna hijau setelah pembayaran dicatat.
                    @endif
                </p>
            </div>
        @else
            <div class="bg-[#FEF2F2] rounded-2xl border border-[#FECACA] p-3.5 text-center text-[11px] text-[#991B1B] font-medium">
                Tanda tangan digital tidak ditampilkan karena verifikasi kriptografi RSA-2048 / SHA-256 tidak cocok atau nota tidak terdaftar.
            </div>
        @endif

        <div class="rounded-2xl border border-[#CBD5E1] p-4 space-y-2 text-xs {{ $isUnpaidAuthentic ? 'bg-white/75 opacity-80' : 'bg-white' }}">
            <p class="font-bold {{ $isUnpaidAuthentic ? 'text-[#475569]' : 'text-[#0F172A]' }} mb-1">Hasil Pemeriksaan Kriptografi</p>
            @foreach([
                'terdaftar_di_sistem' => 'Nota terdaftar di sistem',
                'tanda_tangan_cocok' => 'Tanda tangan RSA-2048 cocok',
                'integritas_hash_cocok' => 'Integritas hash SHA-256 cocok',
            ] as $key => $label)
                <div class="flex items-center justify-between">
                    <span class="text-[#475569]">{{ $label }}</span>
                    <span class="font-bold {{ $result['checks'][$key] ? ($isUnpaidAuthentic ? 'text-[#64748B]' : 'text-[#16A34A]') : 'text-[#DC2626]' }}">
                        {{ $result['checks'][$key] ? '✓ Ya' : '✕ Tidak' }}
                    </span>
                </div>
            @endforeach
        </div>

        @if($result['data_nota'])
            @php $d = $result['data_nota']; @endphp
            <div class="rounded-2xl border border-[#CBD5E1] p-4 space-y-2 text-xs {{ $isUnpaidAuthentic ? 'bg-white/75 opacity-80 text-[#475569]' : 'bg-white' }}">
                <p class="font-bold {{ $isUnpaidAuthentic ? 'text-[#475569]' : 'text-[#0F172A]' }} mb-1">Detail Nota</p>
                <div class="flex justify-between"><span class="text-[#64748B]">Nomor Nota</span><span class="font-bold font-mono">{{ $d['nomor_nota'] }}</span></div>
                <div class="flex justify-between"><span class="text-[#64748B]">Unit / Penghuni</span><span class="font-bold">{{ $d['unit_penghuni'] }}</span></div>
                <div class="flex justify-between"><span class="text-[#64748B]">Periode</span><span class="font-bold">{{ $d['periode'] }}</span></div>
                <div class="flex justify-between"><span class="text-[#64748B]">Volume</span><span class="font-bold">{{ $d['volume_m3'] }} m³</span></div>
                <div class="flex justify-between"><span class="text-[#64748B]">Total Bayar</span><span class="font-extrabold">Rp {{ number_format($d['total_bayar'], 0, ',', '.') }}</span></div>
                <div class="flex justify-between"><span class="text-[#64748B]">Algoritma</span><span class="font-bold">{{ $d['algoritma'] }}</span></div>
                <div class="flex justify-between"><span class="text-[#64748B]">Sidik Jari</span><span class="font-mono">{{ $d['fingerprint_sha256'] }}</span></div>
            </div>
        @endif

        <p class="text-center text-[10px] text-[#94A3B8] mt-auto">Diverifikasi otomatis oleh server pengelola • {{ now()->translatedFormat('d M Y H:i') }}</p>
    </div>
</body>
</html>

