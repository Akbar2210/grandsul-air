@extends('layouts.admin')

@section('title', 'Tagihan Air — Pengelolaan Air Terintegrasi Grand Sulawesi')
@section('page-title', 'Tagihan')
@section('page-subtitle', 'Tagihan otomatis terbit dari pembacaan meter beserta bukti foto dan koreksi manual OCR')

@section('content')
@php
    $nowCarbon = now();
    $defaultManualDate = $nowCarbon->copy()->subMonths(2);
    $unitOptions = $allUnits->map(fn ($u) => [
        'id' => (int) $u->id,
        'nomor' => (string) $u->nomor_rumah,
        'pemilik' => (string) $u->nama_pemilik,
        'blok' => (string) ($u->blok->nama_blok ?? 'Blok'),
        'label' => $u->nomor_rumah.' — '.$u->nama_pemilik.' ('.($u->blok->nama_blok ?? 'Blok').')',
    ])->values()->all();
    $tarifTierPayload = $tarifTiers->map(fn ($tier) => [
        'batas_bawah' => (int) $tier->batas_bawah,
        'batas_atas' => $tier->batas_atas !== null ? (int) $tier->batas_atas : null,
        'tarif_per_m3' => (float) $tier->tarif_per_m3,
    ])->values()->all();
    $namaBulanList = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
    ];
@endphp
<div class="space-y-5"
     x-data="{
        manualModalOpen: {{ $errors->has('unit_id') || $errors->has('bulan') || $errors->has('tahun') || $errors->has('angka_meter') || $errors->has('total_tagihan') ? 'true' : 'false' }},
        editMeterModalOpen: false,
        editMeter: {
            id: null,
            kode: '',
            unit: '',
            pemilik: '',
            periode: '',
            fotoUrl: '',
            angkaLalu: 0,
            angkaSekarang: 0,
            confidence: '',
            catatan: '',
            actionUrl: ''
        },
        openEditMeterModal(data) {
            this.editMeter = { ...data };
            this.editMeterModalOpen = true;
        },
        get editVolume() {
            const lalu = Number(this.editMeter.angkaLalu || 0);
            const kini = Number(this.editMeter.angkaSekarang || 0);
            if (lalu <= 0 && this.editMeter.hasBacaan) {
                return 0;
            }
            return Math.max(0, kini - lalu);
        },
        get editEstimasiTotal() {
            return this.hitungProgresif(this.editVolume);
        },
        units: {{ Js::from($unitOptions) }},
        tiers: {{ Js::from($tarifTierPayload) }},
        unitFilter: '',
        selectedUnitId: '{{ old('unit_id', $unitOptions[0]['id'] ?? '') }}',
        manualBulan: {{ (int) old('bulan', $nowCarbon->month) }},
        manualTahun: {{ (int) old('tahun', $nowCarbon->year) }},
        manualStandLalu: '{{ old('angka_meter_bulanlalu', '') }}',
        manualStandKini: '{{ old('angka_meter', '') }}',
        manualVolume: '{{ old('volume_pemakaian', '') }}',
        manualNominal: '{{ old('total_tagihan', '') }}',
        manualDenda: '{{ old('denda', '') }}',
        manualJatuhTempo: '{{ old('tgl_jatuh_tempo', '') }}',
        manualCatatan: '{{ old('catatan', '') }}',
        syncManualVolumeFromStand() {
            if (this.manualStandKini !== '') {
                const lalu = Number(this.manualStandLalu || 0);
                const kini = Number(this.manualStandKini || 0);
                this.manualVolume = String(Math.max(0, kini - lalu));
            }
        },
        nowYear: {{ (int) $nowCarbon->year }},
        nowMonth: {{ (int) $nowCarbon->month }},

        get filteredUnits() {
            const q = this.unitFilter.toLowerCase().trim();
            if (!q) return this.units;
            return this.units.filter(u =>
                u.nomor.toLowerCase().includes(q) ||
                u.pemilik.toLowerCase().includes(q) ||
                u.blok.toLowerCase().includes(q)
            );
        },

        get selisihBulan() {
            const diff = ((this.nowYear - Number(this.manualTahun || this.nowYear)) * 12) + (this.nowMonth - Number(this.manualBulan || this.nowMonth));
            return Math.max(0, diff);
        },

        get estimasiDenda() {
            return this.selisihBulan >= 2 ? 10000 : 0;
        },

        hitungProgresif(vol) {
            const v = Math.max(0, Math.round(Number(vol || 0)));
            let covered = 0;
            let hargaAir = 0;
            let hasOpen = false;
            const list = this.tiers.length ? this.tiers : [
                { batas_bawah: 0, batas_atas: 10, tarif_per_m3: 5000 },
                { batas_bawah: 11, batas_atas: 20, tarif_per_m3: 6000 },
                { batas_bawah: 21, batas_atas: null, tarif_per_m3: 7000 }
            ];
            for (const t of list) {
                let tv = 0;
                if (t.batas_atas === null) {
                    tv = Math.max(0, v - covered);
                    covered = Math.max(covered, v);
                    hasOpen = true;
                } else {
                    const upper = Math.max(covered, Number(t.batas_atas));
                    tv = Math.max(0, Math.min(v, upper) - covered);
                    covered = upper;
                }
                hargaAir += tv * Number(t.tarif_per_m3);
            }
            if (!hasOpen && v > covered) {
                hargaAir += (v - covered) * 7000;
            }
            return hargaAir + 11000;
        },

        get estimasiPokok() {
            if (this.manualNominal !== '' && Number(this.manualNominal) > 0) {
                return Number(this.manualNominal);
            }
            if (this.manualVolume !== '' && Number(this.manualVolume) >= 0) {
                return this.hitungProgresif(this.manualVolume);
            }
            if (this.manualStandKini !== '') {
                const vol = Math.max(0, Number(this.manualStandKini || 0) - Number(this.manualStandLalu || 0));
                return this.hitungProgresif(vol);
            }
            return 0;
        },

        get estimasiDendaFinal() {
            if (this.manualDenda !== '' && Number(this.manualDenda) >= 0) {
                return Number(this.manualDenda);
            }
            return this.estimasiDenda;
        },

        formatRupiah(n) {
            return 'Rp ' + Number(n || 0).toLocaleString('id-ID');
        }
     }"
     @open-manual-tagihan-modal.window="manualModalOpen = true"
     @keydown.escape.window="manualModalOpen = false; editMeterModalOpen = false">

    @php
        $activeBatchId = (string) (request()->query('batch_id') ?: session('active_batch_id', ''));
        $activeBatchObj = $activeBatchId !== '' ? \Illuminate\Support\Facades\Bus::findBatch($activeBatchId) : null;
        $isBatchRunning = $activeBatchObj !== null && ! $activeBatchObj->finished();
        $batchDoneCount = request()->query('batch_done');
        $cleanTagihanUrl = route('admin.tagihan', array_filter([
            'periode' => $selectedPeriode ?: null,
            'blok' => $selectedBlok ?: null,
            'search' => ($search ?? '') !== '' ? $search : null,
        ]));
    @endphp

    @if($batchDoneCount !== null)
        <div x-data="{ show: true }"
             x-init="
                setTimeout(() => show = false, 7000);
                if (window.history && window.history.replaceState) {
                    window.history.replaceState({}, '', '{{ $cleanTagihanUrl }}');
                }
             "
             x-show="show"
             x-transition.opacity.duration.300ms
             class="px-4 py-3 bg-white border border-[#E2E8F0] rounded-xl text-sm flex items-center justify-between shadow-xs">
            <div class="flex items-center gap-2.5 text-[#0F172A] font-medium">
                <svg class="w-5 h-5 text-[#10B981] shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                <span>Proses tagihan selesai ({{ (int) $batchDoneCount }} tagihan baru terbit untuk periode {{ $periodeStr }}).</span>
            </div>
            <span class="text-xs px-2.5 py-0.5 rounded-md bg-[#F8FAFC] border border-[#CBD5E1] text-[#0F172A] font-semibold">Berhasil</span>
        </div>
    @endif

    {{-- ==================== FILTER BAR (PERIODE, BLOK & PENCARIAN) ==================== --}}
    <div class="bg-white rounded-xl border border-[#CBD5E1] p-4 sm:p-5 shadow-sm space-y-3.5">
        <div class="pb-2.5 border-b border-[#F1F5F9] flex flex-wrap items-center justify-between gap-2">
            <h3 class="text-sm font-bold text-[#0F172A]">Periode {{ $periodeStr }}</h3>
            <span class="text-[11px] font-medium text-[#64748B]">Aturan denda: tunggakan ≥ 2 bulan otomatis kena denda <strong class="text-[#DC2626]">Rp 10.000</strong> / tagihan</span>
        </div>

        <form method="GET" action="{{ route('admin.tagihan') }}" class="grid grid-cols-1 sm:grid-cols-12 gap-3.5 items-end">
            <div class="sm:col-span-3">
                <label class="text-xs font-bold text-[#0F172A] block mb-1">Periode Tagihan</label>
                <select name="periode" onchange="this.form.submit()" class="w-full pl-3.5 pr-10 py-2.5 rounded-xl border border-[#CBD5E1] text-xs font-semibold text-[#0F172A] focus:outline-none focus:ring-2 focus:ring-[#2563EB] bg-white shadow-xs">
                    <option value="">Semua periode</option>
                    @foreach($periodeOptions as $ym => $label)
                    <option value="{{ $ym }}" {{ $selectedPeriode === $ym ? 'selected' : '' }}>{{ $label }}</option>
                    @endforeach
                </select>
            </div>

            <div class="sm:col-span-3">
                <label class="text-xs font-bold text-[#0F172A] block mb-1">Blok Hunian</label>
                <select name="blok" onchange="this.form.submit()" class="w-full pl-3.5 pr-10 py-2.5 rounded-xl border border-[#CBD5E1] text-xs font-semibold text-[#0F172A] focus:outline-none focus:ring-2 focus:ring-[#2563EB] bg-white shadow-xs">
                    <option value="">Semua blok</option>
                    @foreach($bloks as $b)
                    <option value="{{ $b->id }}" {{ $selectedBlok == $b->id ? 'selected' : '' }}>{{ $b->nama_blok }}</option>
                    @endforeach
                </select>
            </div>

            <div class="sm:col-span-4">
                <label class="text-xs font-bold text-[#0F172A] block mb-1">Cari Unit / Pemilik</label>
                <div class="flex gap-2">
                    <input type="text" name="search" value="{{ $search ?? '' }}" placeholder="Contoh: A-05 atau Nur Hidayah"
                           class="w-full px-3.5 py-2.5 rounded-xl border border-[#CBD5E1] text-xs font-medium text-[#0F172A] bg-white focus:outline-none focus:ring-2 focus:ring-[#2563EB] shadow-xs">
                    <button type="submit" class="px-4 py-2.5 rounded-xl bg-[#0F172A] hover:bg-[#1E293B] text-white text-xs font-bold cursor-pointer shrink-0">
                        Cari
                    </button>
                </div>
            </div>

            <div class="sm:col-span-2">
                <a href="{{ route('admin.tagihan') }}" class="w-full py-2.5 px-3 rounded-xl bg-[#F1F5F9] hover:bg-[#E2E8F0] border border-[#CBD5E1] text-center text-xs font-bold text-[#334155] block transition-colors shadow-xs">
                    Reset
                </a>
            </div>
        </form>
    </div>

    {{-- Tagihan terbit otomatis saat petugas mencatat; panel ini untuk bacaan yang masuk lewat impor --}}
    @if($isBatchRunning)
        <div class="px-4 py-3 bg-white border border-[#CBD5E1] rounded-xl text-sm font-medium text-[#0F172A] shadow-xs"
             x-init="setTimeout(() => window.location.href = {{ Js::from(route('admin.tagihan', ['batch_id' => $activeBatchId, 'periode' => $selectedPeriode ?: null])) }}, 3000)">
            Sedang menerbitkan tagihan. Halaman ini dimuat ulang otomatis.
        </div>
    @elseif($periodeBelumDitagih)
        <div class="bg-white rounded-xl border border-[#CBD5E1] p-4 sm:p-5 shadow-sm space-y-3">
            <div>
                <h3 class="text-sm font-bold text-[#0F172A]">Tagihan Massal</h3>
                <p class="text-[11px] text-[#64748B] mt-0.5">Ada angka meter yang sudah valid tetapi tagihannya belum terbit.</p>
            </div>
            @foreach($periodeBelumDitagih as $ym => $info)
            <form action="{{ route('admin.tagihan.batch') }}" method="POST" class="flex flex-wrap items-center justify-between gap-3"
                  onsubmit="if (! confirm({{ Js::from("Terbitkan {$info['jumlah']} tagihan untuk {$info['label']}?") }})) return false; this.querySelector('button').disabled = true;">
                @csrf
                <input type="hidden" name="periode" value="{{ $ym }}">
                <span class="text-xs font-semibold text-[#334155]">{{ $info['label'] }}: {{ $info['jumlah'] }} unit belum ditagih</span>
                <button type="submit" class="btn-cyan-cta px-4 py-2.5 text-xs font-bold shadow-sm cursor-pointer whitespace-nowrap disabled:opacity-60">
                    Terbitkan Tagihan {{ $info['label'] }}
                </button>
            </form>
            @endforeach
        </div>
    @endif

    {{-- ==================== TABEL DAFTAR TAGIHAN ==================== --}}
    <div class="bg-white rounded-xl border border-[#CBD5E1] shadow-sm overflow-hidden">
        <div class="px-6 py-3.5 border-b border-[#F1F5F9] flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div class="min-w-0">
                <h3 class="text-sm font-bold text-[#0F172A]">Daftar Tagihan & Nota Rekening Pelanggan</h3>
                <p class="text-[11px] text-[#64748B] mt-0.5">Menampilkan tagihan aktif yang belum lunas (Belum Dibayar &amp; Sebagian). Tagihan lunas otomatis pindah ke Riwayat Pembayaran.</p>
            </div>
            <button type="button"
                    onclick="window.dispatchEvent(new CustomEvent('open-manual-tagihan-modal'))"
                    class="px-4 py-2.5 rounded-xl bg-white hover:bg-[#F8FAFC] border border-[#CBD5E1] text-[#0F172A] text-xs font-bold flex items-center gap-2 shadow-xs cursor-pointer transition-colors shrink-0 whitespace-nowrap self-start sm:self-auto">
                <svg class="w-4 h-4 text-[#2563EB] shrink-0" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15"/>
                </svg>
                <span>Tambah Tagihan Manual</span>
            </button>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead>
                    <tr class="bg-[#F8FAFC] border-b border-[#CBD5E1] text-[#0F172A] font-bold uppercase tracking-wider text-[11px]">
                        <th class="py-3.5 px-5 whitespace-nowrap">Kode Tagihan</th>
                        <th class="py-3.5 px-4 whitespace-nowrap">Unit</th>
                        <th class="py-3.5 px-4 whitespace-nowrap">Pemilik / Warga</th>
                        <th class="py-3.5 px-4 whitespace-nowrap">Volume (m³)</th>
                        <th class="py-3.5 px-4 text-center whitespace-nowrap">Bukti Foto &amp; OCR</th>
                        <th class="py-3.5 px-4 whitespace-nowrap">Total Tagihan</th>
                        <th class="py-3.5 px-4 whitespace-nowrap">Jatuh Tempo</th>
                        <th class="py-3.5 px-4 text-center whitespace-nowrap">Status</th>
                        <th class="py-3.5 px-4 text-center whitespace-nowrap">Pratinjau Nota</th>
                        <th class="py-3.5 px-5 text-center whitespace-nowrap">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-[#F1F5F9]">
                    @forelse($tagihans as $t)
                    <tr class="hover:bg-[#F8FAFC] transition-colors">
                        @php
                            $kodePeriode = preg_match('/^\d{4}-\d{2}$/', (string) $t->priode) === 1
                                ? substr((string) $t->priode, 2, 2).substr((string) $t->priode, 5, 2)
                                : '2611';
                            $labelPeriodeRow = preg_match('/^\d{4}-\d{2}$/', (string) $t->priode) === 1
                                ? \Carbon\Carbon::createFromFormat('!Y-m', (string) $t->priode)->translatedFormat('M Y')
                                : (string) $t->priode;
                            $dendaEfektif = $t->getDendaEfektif();
                            $totalKewajiban = (float) $t->total_tagihan + $dendaEfektif;
                        @endphp
                        <td class="py-3.5 px-5 font-mono font-bold text-[#0F172A] tabular-nums whitespace-nowrap">
                            <div>{{ $t->kode_tagihan ?? ('TGH-'.$kodePeriode.'-'.str_pad($t->id, 4, '0', STR_PAD_LEFT)) }}</div>
                            <div class="mt-0.5 flex items-center gap-1.5 font-sans">
                                <span class="text-[10px] font-semibold text-[#64748B]">{{ $labelPeriodeRow }}</span>
                                @if($t->bacaan_meter_id === null)
                                <span class="inline-flex items-center px-1.5 py-0.5 rounded bg-[#FEF3C7] text-[#92400E] border border-[#FCD34D] text-[9px] font-bold uppercase tracking-wide">
                                    Manual
                                </span>
                                @endif
                            </div>
                        </td>
                        <td class="py-3.5 px-4 whitespace-nowrap">
                            <span class="font-mono font-bold text-xs text-[#0F172A] tabular-nums">
                                {{ $t->unit->nomor_rumah ?? '—' }}
                            </span>
                        </td>
                        <td class="py-3.5 px-4 whitespace-nowrap">
                            <span class="font-semibold text-[#0F172A] block">{{ $t->unit->nama_pemilik ?? 'Warga' }}</span>
                            <span class="text-[10px] text-[#64748B]">{{ $t->unit->blok->nama_blok ?? 'Blok' }}</span>
                        </td>
                        <td class="py-3.5 px-4 font-mono font-bold text-[#0F172A] tabular-nums whitespace-nowrap">
                            <div>{{ $t->volume_pemakaian }} m³</div>
                            @if($t->bacaanMeter)
                            <div class="text-[10px] font-normal text-[#64748B]">
                                {{ (int) $t->bacaanMeter->angka_meter_bulanlalu }} → {{ (int) $t->bacaanMeter->angka_meter }}
                                @if($t->bacaanMeter->foto_meter === \App\Services\BisnisDigital\MeterPhotoStorageService::NO_PHOTO)
                                    <span class="block text-[10px] font-sans text-[#B45309]">{{ $t->bacaanMeter->catatan_anomali }}</span>
                                @endif
                            </div>
                            @endif
                        </td>
                        <td class="py-3.5 px-4 text-center whitespace-nowrap">
                            @php
                                $fotoMeterUrl = $photoUrls[$t->id] ?? null;
                                $editPayload = [
                                    'id' => (int) $t->id,
                                    'kode' => (string) ($t->kode_tagihan ?? ('TGH-'.$kodePeriode.'-'.str_pad($t->id, 4, '0', STR_PAD_LEFT))),
                                    'unit' => (string) ($t->unit->nomor_rumah ?? '—'),
                                    'pemilik' => (string) ($t->unit->nama_pemilik ?? 'Warga'),
                                    'periode' => (string) $labelPeriodeRow,
                                    'fotoUrl' => (string) ($fotoMeterUrl ?? ''),
                                    'hasBacaan' => $t->bacaanMeter !== null,
                                    'angkaLalu' => (int) ($t->bacaanMeter->angka_meter_bulanlalu ?? 0),
                                    'angkaSekarang' => (int) ($t->bacaanMeter->angka_meter ?? $t->volume_pemakaian),
                                    'confidence' => $t->bacaanMeter && $t->bacaanMeter->confidence_score !== null ? ((int) $t->bacaanMeter->confidence_score.'%') : '',
                                    'catatan' => '',
                                    'actionUrl' => route('admin.tagihan.update-meter', $t->id),
                                ];
                            @endphp
                            <button type="button"
                                    @click="openEditMeterModal({{ Js::from($editPayload) }})"
                                    class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-[#F8FAFC] hover:bg-[#EFF6FF] text-[#0F172A] hover:text-[#1D4ED8] border border-[#CBD5E1] font-semibold text-[11px] cursor-pointer transition-colors">
                                <svg class="w-3.5 h-3.5 text-[#2563EB]" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 15.75l5.159-5.159a2.25 2.25 0 013.182 0l5.159 5.159m-1.5-1.5l1.409-1.409a2.25 2.25 0 013.182 0l2.909 2.909M3.75 20.25h16.5a1.5 1.5 0 001.5-1.5V5.25a1.5 1.5 0 00-1.5-1.5H3.75a1.5 1.5 0 00-1.5 1.5v13.5a1.5 1.5 0 001.5 1.5z"/>
                                </svg>
                                <span>{{ $fotoMeterUrl ? 'Foto / Edit' : 'Edit Meter' }}</span>
                            </button>
                        </td>
                        <td class="py-3.5 px-4 font-mono tabular-nums whitespace-nowrap">
                            <div class="font-extrabold text-[#0F172A]">
                                Rp {{ number_format($totalKewajiban, 0, ',', '.') }}
                            </div>
                            @if($dendaEfektif > 0)
                            <div class="mt-0.5 flex items-center gap-1 font-sans text-[10px]">
                                <span class="text-[#64748B]">Pokok Rp {{ number_format($t->total_tagihan, 0, ',', '.') }}</span>
                                <span class="font-semibold text-[#DC2626]">+ Denda Rp {{ number_format($dendaEfektif, 0, ',', '.') }}</span>
                            </div>
                            @endif
                        </td>
                        <td class="py-3.5 px-4 font-mono text-[#64748B] tabular-nums whitespace-nowrap">
                            {{ \Carbon\Carbon::parse($t->tgl_jatuh_tempo)->translatedFormat('d M Y') }}
                        </td>
                        <td class="py-3.5 px-4 text-center whitespace-nowrap">
                            @if($t->status_bayar === 'lunas')
                            <span class="inline-flex items-center justify-center px-3 py-1 rounded-md bg-[#16A34A] text-white font-bold text-[11px] shadow-xs">
                                <span>Lunas</span>
                            </span>
                            @elseif($t->status_bayar === 'sebagian')
                            <span class="inline-flex items-center justify-center px-3 py-1 rounded-md bg-[#EFF6FF] text-[#1D4ED8] font-bold text-[11px] border border-[#93C5FD]">
                                <span>Sebagian</span>
                            </span>
                            @else
                            <span class="inline-flex items-center justify-center px-3 py-1 rounded-md bg-[#FEF2F2] text-[#B91C1C] font-bold text-[11px] border border-[#FCA5A5]">
                                <span>Belum Dibayar</span>
                            </span>
                            @endif
                        </td>
                        <td class="py-3.5 px-4 text-center whitespace-nowrap">
                            @if($t->status_bayar === 'lunas')
                            <a href="{{ route('admin.tagihan.nota', $t->id) }}"
                               target="_blank"
                               class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-[#0F172A] hover:bg-[#1E293B] text-white font-normal text-[11px] transition-colors">
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                                    <path d="M6 9V2h12v7"></path>
                                    <path d="M6 18H4a2 2 0 01-2-2v-5a2 2 0 012-2h16a2 2 0 012 2v5a2 2 0 01-2 2h-2"></path>
                                    <rect x="6" y="14" width="12" height="8"></rect>
                                </svg>
                                <span>Cetak Nota</span>
                            </a>
                            <a href="{{ route('admin.tagihan.nota', ['id' => $t->id, 'format' => 'pdf', 'download' => 1]) }}"
                               download
                               title="Unduh Nota PDF (DomPDF)"
                               class="inline-flex items-center ml-1 px-2.5 py-1.5 rounded-lg bg-white hover:bg-[#F8FAFC] text-[#0F172A] border border-[#CBD5E1] font-normal text-[11px] transition-colors">
                                PDF
                            </a>
                            @else
                            <a href="{{ route('admin.tagihan.nota', $t->id) }}"
                               target="_blank"
                               title="Lihat pratinjau nota (cetak aktif setelah lunas)"
                               class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-white hover:bg-[#F8FAFC] text-[#334155] border border-[#CBD5E1] font-normal text-[11px] transition-colors">
                                <svg class="w-3.5 h-3.5 text-[#64748B]" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                                    <path d="M2.036 12.322a1.012 1.012 0 010-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178z"/>
                                    <circle cx="12" cy="12" r="3"/>
                                </svg>
                                <span>Lihat Nota</span>
                            </a>
                            @endif
                        </td>
                        <td class="py-3.5 px-5 text-center whitespace-nowrap">
                            @if($t->status_bayar !== 'lunas')
                            <a href="{{ route('admin.pembayaran', ['tagihan_id' => $t->id]) }}"
                               class="inline-flex items-center px-3 py-1.5 rounded-lg bg-[#F8FAFC] hover:bg-[#F1F5F9] text-[#2563EB] border border-[#CBD5E1] font-normal text-[11px] transition-colors">
                                Bayar
                            </a>
                            @else
                            <span class="text-xs font-medium text-[#94A3B8]">—</span>
                            @endif
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="10" class="py-12 text-center text-[#64748B]">
                            <p class="font-semibold text-sm">Tidak ada tagihan aktif (belum lunas) untuk filter yang dipilih.</p>
                            <p class="text-xs text-[#94A3B8] mt-1">Tagihan otomatis terbit saat petugas selesai mencatat meteran, atau klik "Tambah Tagihan Manual" di atas.</p>
                        </td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if($tagihans->hasPages())
        <div class="px-6 py-4 border-t border-[#F1F5F9] bg-[#F8FAFC]">
            {{ $tagihans->links() }}
        </div>
        @endif
    </div>

    {{-- ==================== MODAL BUKTI FOTO & KOREKSI MANUAL ANGKA METER / OCR ==================== --}}
    <template x-teleport="body">
        <div x-show="editMeterModalOpen"
             x-cloak
             class="fixed inset-0 z-[999] mt-0 flex items-center justify-center p-4 bg-[#0F172A]/60 backdrop-blur-xs"
             @click.self="editMeterModalOpen = false">
            <div class="bg-white rounded-2xl border border-[#CBD5E1] shadow-2xl w-full max-w-xl overflow-hidden">
                <div class="px-6 py-4 border-b border-[#F1F5F9] bg-[#F8FAFC] flex items-center justify-between gap-3">
                    <div>
                        <h3 class="text-sm font-bold text-[#0F172A]">
                            Bukti Foto Meter &amp; Validasi Manual (<span x-text="editMeter.unit"></span>)
                        </h3>
                        <p class="text-[11px] text-[#64748B] mt-0.5">
                            <span x-text="editMeter.kode"></span> &bull; <span x-text="editMeter.pemilik"></span> (<span x-text="editMeter.periode"></span>)
                        </p>
                    </div>
                    <button type="button" @click="editMeterModalOpen = false" class="p-1.5 rounded-lg text-[#64748B] hover:text-[#0F172A] hover:bg-[#E2E8F0] cursor-pointer transition-colors">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>

                <form :action="editMeter.actionUrl" method="POST" class="p-6 space-y-4 text-xs">
                    @csrf

                    <div class="rounded-xl border border-[#CBD5E1] bg-[#0F172A] overflow-hidden">
                        <template x-if="editMeter.fotoUrl">
                            <div class="relative">
                                <img :src="editMeter.fotoUrl" alt="Foto Meteran Petugas" class="w-full max-h-64 object-contain mx-auto bg-[#0F172A]">
                                <div class="px-3 py-2 bg-[#0F172A]/90 border-t border-white/10 flex items-center justify-between text-[11px] text-white">
                                    <span>Foto Meteran Petugas <span x-show="editMeter.confidence" x-text="'(OCR: ' + editMeter.confidence + ')'"></span></span>
                                    <a :href="editMeter.fotoUrl" target="_blank" class="text-[#60A5FA] hover:underline font-semibold">Buka Ukuran Penuh</a>
                                </div>
                            </div>
                        </template>
                        <template x-if="!editMeter.fotoUrl">
                            <div class="py-10 px-4 text-center text-[#94A3B8]">
                                <p class="font-semibold text-white">Belum ada foto meteran tersimpan</p>
                                <p class="text-[11px] mt-1">Admin tetap dapat mengubah angka meter dan memvalidasi nominal tagihan secara manual di bawah.</p>
                            </div>
                        </template>
                    </div>

                    <div class="grid grid-cols-2 gap-3.5">
                        <div>
                            <label class="font-bold text-[#0F172A] block mb-1">Stand Bulan Lalu (m³)</label>
                            <input type="number" name="angka_meter_bulanlalu" x-model.number="editMeter.angkaLalu" min="0"
                                   class="w-full px-3.5 py-2.5 rounded-xl border border-[#CBD5E1] text-xs font-mono font-bold text-[#0F172A] focus:outline-none focus:ring-2 focus:ring-[#2563EB] bg-white">
                        </div>
                        <div>
                            <label class="font-bold text-[#0F172A] block mb-1">Stand Bulan Ini / Hasil OCR (m³) <span class="text-[#DC2626]">*</span></label>
                            <input type="number" name="angka_meter" x-model.number="editMeter.angkaSekarang" min="0" required
                                   class="w-full px-3.5 py-2.5 rounded-xl border border-[#CBD5E1] text-xs font-mono font-bold text-[#0F172A] focus:outline-none focus:ring-2 focus:ring-[#2563EB] bg-white">
                        </div>
                    </div>

                    <div>
                        <label class="font-bold text-[#0F172A] block mb-1">Catatan Validasi Admin (Opsional)</label>
                        <input type="text" name="catatan" x-model="editMeter.catatan" placeholder="Contoh: Koreksi angka OCR sesuai foto meteran"
                               class="w-full px-3.5 py-2.5 rounded-xl border border-[#CBD5E1] text-xs font-medium text-[#0F172A] focus:outline-none focus:ring-2 focus:ring-[#2563EB] bg-white">
                    </div>

                    <div class="rounded-xl border border-[#CBD5E1] bg-[#F8FAFC] p-3.5 flex items-center justify-between">
                        <div>
                            <span class="text-[11px] text-[#64748B] block">Pemakaian Terhitung</span>
                            <span class="font-mono font-bold text-sm text-[#0F172A]" x-text="editVolume + ' m³'"></span>
                        </div>
                        <div class="text-right">
                            <span class="text-[11px] text-[#64748B] block">Estimasi Pokok Tagihan</span>
                            <span class="font-mono font-black text-sm text-[#2563EB]" x-text="formatRupiah(editEstimasiTotal)"></span>
                        </div>
                    </div>

                    <div class="flex items-center justify-end gap-2 pt-1">
                        <button type="button" @click="editMeterModalOpen = false"
                                class="px-4 py-2.5 rounded-xl bg-[#F1F5F9] hover:bg-[#E2E8F0] text-[#334155] text-xs font-bold cursor-pointer transition-colors">
                            Batal
                        </button>
                        <button type="submit"
                                class="btn-cyan-cta px-5 py-2.5 text-xs font-bold shadow-xs cursor-pointer">
                            Simpan &amp; Validasi Nilai
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </template>

    {{-- ==================== MODAL INPUT TAGIHAN MANUAL ==================== --}}
    <template x-teleport="body">
        <div x-show="manualModalOpen"
             x-cloak
             class="fixed inset-0 z-[999] mt-0 flex items-center justify-center p-4 bg-[#0F172A]/60 backdrop-blur-xs overflow-y-auto"
             @click.self="manualModalOpen = false">
        <div class="bg-white rounded-2xl border border-[#CBD5E1] shadow-2xl w-full max-w-xl overflow-hidden my-auto">
            <div class="px-6 py-4 border-b border-[#F1F5F9] bg-[#F8FAFC] flex items-center justify-between gap-3">
                <div>
                    <h3 class="text-sm font-bold text-[#0F172A]">Tambah Tagihan Manual</h3>
                    <p class="text-[11px] text-[#64748B] mt-0.5">Tambahkan tagihan unit yang belum tercatat oleh sistem agar lengkap di daftar tagihan &amp; nota</p>
                </div>
                <button type="button" @click="manualModalOpen = false" class="p-1.5 rounded-lg text-[#64748B] hover:text-[#0F172A] hover:bg-[#E2E8F0] cursor-pointer transition-colors">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>

            <form action="{{ route('admin.tagihan.manual.store') }}" method="POST" class="p-6 space-y-4 text-xs">
                @csrf

                <div>
                    <label class="font-bold text-[#0F172A] block mb-1">Cari &amp; Pilih Unit Hunian <span class="text-[#DC2626]">*</span></label>
                    <input type="text"
                           x-model="unitFilter"
                           placeholder="Ketik nomor rumah atau nama pemilik (misal: A-05)..."
                           class="w-full px-3.5 py-2 mb-2 rounded-xl border border-[#CBD5E1] text-xs font-medium text-[#0F172A] focus:outline-none focus:ring-2 focus:ring-[#2563EB] bg-[#F8FAFC]">
                    <select name="unit_id" x-model="selectedUnitId" required
                            class="w-full px-3.5 py-2.5 rounded-xl border border-[#CBD5E1] text-xs font-semibold text-[#0F172A] focus:outline-none focus:ring-2 focus:ring-[#2563EB] bg-white">
                        <template x-for="u in filteredUnits" :key="u.id">
                            <option :value="String(u.id)" :selected="String(u.id) === String(selectedUnitId)" x-text="u.label"></option>
                        </template>
                    </select>
                </div>

                <div class="grid grid-cols-3 gap-3">
                    <div>
                        <label class="font-bold text-[#0F172A] block mb-1">Bulan Periode <span class="text-[#DC2626]">*</span></label>
                        <select name="bulan" x-model.number="manualBulan" required
                                class="w-full px-3.5 py-2.5 rounded-xl border border-[#CBD5E1] text-xs font-semibold text-[#0F172A] focus:outline-none focus:ring-2 focus:ring-[#2563EB] bg-white">
                            @foreach($namaBulanList as $num => $namaBulan)
                            <option value="{{ $num }}">{{ $namaBulan }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="font-bold text-[#0F172A] block mb-1">Tahun <span class="text-[#DC2626]">*</span></label>
                        <input type="number" name="tahun" x-model.number="manualTahun" min="2020" max="2099" required
                               class="w-full px-3.5 py-2.5 rounded-xl border border-[#CBD5E1] text-xs font-mono font-bold text-[#0F172A] focus:outline-none focus:ring-2 focus:ring-[#2563EB] bg-white">
                    </div>
                    <div>
                        <label class="font-bold text-[#0F172A] block mb-1">Jatuh Tempo</label>
                        <input type="date" name="tgl_jatuh_tempo" x-model="manualJatuhTempo"
                               class="w-full px-3 py-2.5 rounded-xl border border-[#CBD5E1] text-xs font-mono font-semibold text-[#0F172A] focus:outline-none focus:ring-2 focus:ring-[#2563EB] bg-white">
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-3.5">
                    <div>
                        <label class="font-bold text-[#0F172A] block mb-1">Stand Bulan Lalu (m³)</label>
                        <input type="number" name="angka_meter_bulanlalu" x-model="manualStandLalu" @input="syncManualVolumeFromStand()" min="0" placeholder="Misal: 1204"
                               class="w-full px-3.5 py-2.5 rounded-xl border border-[#CBD5E1] text-xs font-mono font-semibold text-[#0F172A] focus:outline-none focus:ring-2 focus:ring-[#2563EB] bg-white">
                        <p class="text-[10px] text-[#64748B] mt-1">Hanya dipakai bila stand bulan ini juga diisi.</p>
                    </div>
                    <div>
                        <label class="font-bold text-[#0F172A] block mb-1">Stand Bulan Ini (m³)</label>
                        <input type="number" name="angka_meter" x-model="manualStandKini" @input="syncManualVolumeFromStand()" min="0" placeholder="Misal: 1215"
                               class="w-full px-3.5 py-2.5 rounded-xl border border-[#CBD5E1] text-xs font-mono font-bold text-[#0F172A] focus:outline-none focus:ring-2 focus:ring-[#2563EB] bg-white">
                        <p class="text-[10px] text-[#64748B] mt-1">Otomatis hitung pemakaian (Bulan Ini - Lalu).</p>
                    </div>
                </div>

                <div class="grid grid-cols-3 gap-3">
                    <div>
                        <label class="font-bold text-[#0F172A] block mb-1">Pemakaian (m³)</label>
                        <input type="number" name="volume_pemakaian" x-model="manualVolume" min="0" placeholder="Otomatis / manual"
                               class="w-full px-3.5 py-2.5 rounded-xl border border-[#CBD5E1] text-xs font-mono font-semibold text-[#0F172A] focus:outline-none focus:ring-2 focus:ring-[#2563EB] bg-white">
                    </div>
                    <div>
                        <label class="font-bold text-[#0F172A] block mb-1">Pokok Tagihan (Rp)</label>
                        <input type="number" name="total_tagihan" x-model="manualNominal" min="0" step="500" placeholder="Otomatis dari m³"
                               class="w-full px-3.5 py-2.5 rounded-xl border border-[#CBD5E1] text-xs font-mono font-bold text-[#0F172A] focus:outline-none focus:ring-2 focus:ring-[#2563EB] bg-white">
                    </div>
                    <div>
                        <label class="font-bold text-[#0F172A] block mb-1">Denda (Rp)</label>
                        <input type="number" name="denda" x-model="manualDenda" min="0" step="500" placeholder="Otomatis"
                               class="w-full px-3.5 py-2.5 rounded-xl border border-[#CBD5E1] text-xs font-mono font-semibold text-[#0F172A] focus:outline-none focus:ring-2 focus:ring-[#2563EB] bg-white">
                    </div>
                </div>

                <div>
                    <label class="font-bold text-[#0F172A] block mb-1">Catatan (Opsional)</label>
                    <input type="text" name="catatan" x-model="manualCatatan" placeholder="Contoh: Tagihan manual karena belum tercatat di sistem"
                           class="w-full px-3.5 py-2.5 rounded-xl border border-[#CBD5E1] text-xs font-medium text-[#0F172A] focus:outline-none focus:ring-2 focus:ring-[#2563EB] bg-white">
                </div>

                {{-- RINGKASAN KALKULASI TAGIHAN & DENDA --}}
                <div class="rounded-xl border p-3.5 space-y-1.5"
                     :class="estimasiDendaFinal > 0 ? 'bg-[#FEF2F2] border-[#FCA5A5]' : 'bg-[#F8FAFC] border-[#CBD5E1]'">
                    <div class="flex items-center justify-between text-[11px]">
                        <span class="font-semibold text-[#334155]">Nominal Pokok Tagihan (sudah termasuk ADM Rp 11.000 jika hitung m³):</span>
                        <span class="font-mono font-bold text-[#0F172A]" x-text="formatRupiah(estimasiPokok)"></span>
                    </div>
                    <div class="flex items-center justify-between text-[11px]">
                        <span class="font-semibold" :class="estimasiDendaFinal > 0 ? 'text-[#B91C1C]' : 'text-[#334155]'">
                            Denda Keterlambatan (<span x-text="selisihBulan"></span> bln):
                        </span>
                        <span class="font-mono font-bold" :class="estimasiDendaFinal > 0 ? 'text-[#DC2626]' : 'text-[#64748B]'" x-text="formatRupiah(estimasiDendaFinal)"></span>
                    </div>
                    <div class="pt-1.5 border-t flex items-center justify-between text-xs"
                         :class="estimasiDendaFinal > 0 ? 'border-[#FECACA]' : 'border-[#E2E8F0]'">
                        <span class="font-bold text-[#0F172A]">Total Kewajiban Saat Ini:</span>
                        <span class="font-mono font-black text-[#2563EB]" x-text="formatRupiah(estimasiPokok + estimasiDendaFinal)"></span>
                    </div>
                </div>

                <div class="flex items-center justify-end gap-2 pt-1">
                    <button type="button" @click="manualModalOpen = false"
                            class="px-4 py-2.5 rounded-xl bg-[#F1F5F9] hover:bg-[#E2E8F0] text-[#334155] text-xs font-bold cursor-pointer transition-colors">
                        Batal
                    </button>
                    <button type="submit"
                            class="btn-cyan-cta px-5 py-2.5 text-xs font-bold shadow-xs cursor-pointer">
                        Simpan Tagihan
                    </button>
                </div>
            </form>
        </div>
        </div>
    </template>

</div>
@endsection
