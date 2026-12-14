@extends('layouts.admin')

@section('title', 'Tagihan Air — Pengelolaan Air Terintegrasi Grand Sulawesi')
@section('page-title', 'Tagihan')
@section('page-subtitle', 'Proses tagihan massal bertarif progresif secara asinkron')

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
        manualModalOpen: {{ $errors->has('unit_id') || $errors->has('bulan') || $errors->has('tahun') || $errors->has('total_tagihan') ? 'true' : 'false' }},
        units: {{ Js::from($unitOptions) }},
        tiers: {{ Js::from($tarifTierPayload) }},
        unitFilter: '',
        selectedUnitId: '{{ old('unit_id', $unitOptions[0]['id'] ?? '') }}',
        manualBulan: {{ (int) old('bulan', $defaultManualDate->month) }},
        manualTahun: {{ (int) old('tahun', $defaultManualDate->year) }},
        manualVolume: '{{ old('volume_pemakaian', '') }}',
        manualNominal: '{{ old('total_tagihan', '') }}',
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
                { batas_bawah: 0, batas_atas: 10, tarif_per_m3: 2000 },
                { batas_bawah: 11, batas_atas: 20, tarif_per_m3: 3000 },
                { batas_bawah: 21, batas_atas: null, tarif_per_m3: 5000 }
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
                hargaAir += (v - covered) * 5000;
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
            return 0;
        },

        formatRupiah(n) {
            return 'Rp ' + Number(n || 0).toLocaleString('id-ID');
        }
     }"
     @open-manual-tagihan-modal.window="manualModalOpen = true"
     @keydown.escape.window="manualModalOpen = false">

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

    {{-- ==================== PEMROSESAN TAGIHAN MASSAL (BATCH) ==================== --}}
    <div class="bg-white rounded-xl border border-[#CBD5E1] p-5 sm:p-6 shadow-sm"
         x-data="{
            batchId: '{{ $isBatchRunning ? $activeBatchId : '' }}',
            statusUrl: '{{ $isBatchRunning ? route('admin.tagihan.batch-status', ['batchId' => $activeBatchId]) : '' }}',
            chunkUrl: '{{ route('admin.tagihan.batch-chunk') }}',
            completeUrl: '{{ route('admin.tagihan.batch-complete') }}',
            reloadUrl: '{{ $cleanTagihanUrl }}',
            batchPeriode: '{{ $batchInfo['periode'] ?? ($selectedPeriode ?: now()->format('Y-m')) }}',
            pendingIds: @js($batchInfo['pending_ids'] ?? []),
            initialUnbilled: {{ (int) ($batchInfo['unbilled_count'] ?? 0) }},
            initialProcessed: {{ (int) ($batchInfo['processed'] ?? 0) }},
            totalTarget: {{ (int) ($batchInfo['total_target'] ?? 0) }},
            unbilledCount: {{ (int) ($batchInfo['unbilled_count'] ?? 0) }},
            processedCount: {{ (int) ($batchInfo['processed'] ?? 0) }},
            percent: {{ (int) ($batchInfo['percent'] ?? 0) }},
            isRunning: {{ $isBatchRunning ? 'true' : 'false' }},
            timer: null,
            updateBarPercent() {
                if (this.unbilledCount > 0 && this.totalTarget > 0) {
                    this.percent = Math.min(100, Math.max(3, Math.round((this.unbilledCount / this.totalTarget) * 100)));
                } else {
                    this.percent = 0;
                }
            },
            async startChunkedBatch(formEl) {
                if (this.isRunning) return;
                if (!Array.isArray(this.pendingIds) || this.pendingIds.length === 0) {
                    formEl.submit();
                    return;
                }

                this.isRunning = true;
                const csrf = document.querySelector('meta[name=csrf-token]')?.getAttribute('content') || '';
                const chunkSize = this.pendingIds.length > 10 ? 10 : 1;
                const startedAt = performance.now();
                let totalProcessedNow = 0;

                try {
                    for (let i = 0; i < this.pendingIds.length; i += chunkSize) {
                        const chunk = this.pendingIds.slice(i, i + chunkSize);
                        const res = await fetch(this.chunkUrl, {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': csrf,
                            },
                            body: JSON.stringify({
                                periode: this.batchPeriode,
                                bacaan_ids: chunk,
                            }),
                        });

                        if (!res.ok) {
                            throw new Error('Chunk request failed');
                        }

                        const data = await res.json();
                        const done = Number(data.processed_now || chunk.length);
                        totalProcessedNow += done;
                        this.unbilledCount = Math.max(0, this.unbilledCount - done);
                        this.processedCount += done;
                        this.updateBarPercent();

                        if (i + chunkSize < this.pendingIds.length) {
                            await new Promise((resolve) => setTimeout(resolve, 250));
                        }
                    }

                    const elapsed = ((performance.now() - startedAt) / 1000).toFixed(2);
                    await fetch(this.completeUrl, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrf,
                        },
                        body: JSON.stringify({
                            periode: this.batchPeriode,
                            total_processed: totalProcessedNow,
                            elapsed_seconds: Number(elapsed),
                        }),
                    });

                    const sep = this.reloadUrl.includes('?') ? '&' : '?';
                    window.location.href = this.reloadUrl + sep + 'batch_done=' + totalProcessedNow;
                } catch (err) {
                    this.isRunning = false;
                    formEl.submit();
                }
            },
            async poll() {
                if (!this.statusUrl) return;
                try {
                    const res = await fetch(this.statusUrl, { headers: { 'Accept': 'application/json' } });
                    if (!res.ok) return;
                    const data = await res.json();
                    const doneNow = Number(data.processed_units || 0);
                    this.unbilledCount = Math.max(0, this.initialUnbilled - doneNow);
                    this.processedCount = this.initialProcessed + doneNow;
                    this.updateBarPercent();
                    if (Boolean(data.finished)) {
                        this.isRunning = false;
                        if (this.timer) {
                            clearInterval(this.timer);
                            this.timer = null;
                        }
                        const sep = this.reloadUrl.includes('?') ? '&' : '?';
                        setTimeout(() => { window.location.href = this.reloadUrl + sep + 'batch_done=' + doneNow; }, 300);
                    }
                } catch (e) {}
            },
            init() {
                if (this.batchId !== '' && this.statusUrl !== '') {
                    this.poll();
                    this.timer = setInterval(() => this.poll(), 1000);
                }
            }
         }">
        <div class="flex flex-col xl:flex-row xl:items-center justify-between gap-3 mb-3">
            <div class="min-w-0">
                <h3 class="text-sm font-bold text-[#0F172A] flex items-center gap-2">
                    <span class="w-2.5 h-2.5 rounded-full shrink-0" :class="unbilledCount > 0 ? 'bg-[#2563EB] animate-pulse' : 'bg-[#16A34A]'"></span>
                    <span>Pemrosesan Tagihan Massal (Batch)</span>
                </h3>
                <p class="text-xs text-[#64748B] mt-0.5" x-text="isRunning ? 'Sedang memproses tagihan secara bertahap...' : 'Antrean data meteran valid dari Petugas & hasil tinjauan Admin siap dieksekusi menjadi nota rekening'"></p>
            </div>
            <div class="flex flex-wrap sm:flex-nowrap items-center gap-3 shrink-0 self-start xl:self-auto">
                <span x-show="unbilledCount > 0" class="text-xs font-bold text-[#2563EB] font-mono inline-flex items-center gap-1.5 whitespace-nowrap">
                    <svg class="w-3.5 h-3.5 text-[#2563EB] shrink-0" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 12h16.5m-16.5 3.75h16.5M3.75 19.5h16.5M5.625 4.5h12.75a1.875 1.875 0 0 1 0 3.75H5.625a1.875 1.875 0 0 1 0-3.75Z"/></svg>
                    <span x-text="unbilledCount + ' / ' + totalTarget + ' Data Valid Siap Diproses'"></span>
                </span>
                <span x-show="unbilledCount <= 0" class="text-xs font-bold text-[#14532D] font-mono inline-flex items-center gap-1.5 whitespace-nowrap">
                    <svg class="w-3.5 h-3.5 text-[#16A34A] shrink-0" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4.5 12.75l6 6 9-13.5"/></svg>
                    <span>Antrean Kosong (0 Unit Siap Diproses)</span>
                </span>
                <span x-show="processedCount > 0" class="text-xs font-extrabold text-[#0F172A] font-mono tabular-nums whitespace-nowrap">
                    <span class="text-[#94A3B8] mr-2 font-normal">&bull;</span><span x-text="processedCount + ' / ' + totalTarget + ' Tagihan Terbit'"></span>
                </span>

                <form action="{{ route('admin.tagihan.batch') }}" method="POST" @submit.prevent="startChunkedBatch($el)" class="shrink-0">
                    @csrf
                    <input type="hidden" name="periode" value="{{ $selectedPeriode ?: now()->format('Y-m') }}">
                    <button type="submit" :disabled="isRunning" class="btn-cyan-cta px-4 py-2.5 text-xs font-bold flex items-center gap-2 shadow-sm cursor-pointer whitespace-nowrap disabled:opacity-60">
                        <svg class="w-4 h-4 text-white shrink-0" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M5.25 5.653c0-.856.917-1.398 1.667-.986l11.54 6.348a1.125 1.125 0 010 1.971l-11.54 6.347a1.125 1.125 0 01-1.667-.985V5.653z"/>
                        </svg>
                        <span x-text="isRunning ? 'Memproses...' : 'Proses Tagihan (Batch)'"></span>
                    </button>
                </form>
            </div>
        </div>

        {{-- PROGRESS BAR ANTREAN BATCH: BAR INI TERISI DARI DATA YANG SUDAH DIFOTO PETUGAS & VALID SERTA DATA FLAG YANG SUDAH DITINJAU --}}
        <div class="w-full h-3.5 bg-[#E2E8F0] rounded-full overflow-hidden p-0.5">
            <div class="h-full rounded-full transition-all duration-500 shadow-xs"
                 :style="'width: ' + percent + '%; background-color: ' + (unbilledCount > 0 ? '#2563EB' : (processedCount > 0 ? '#16A34A' : '#CBD5E1')) + ';'">
            </div>
        </div>
    </div>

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
                <span>Tambah Tunggakan Manual</span>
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
                            {{ $t->volume_pemakaian }} m³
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
                        <td colspan="9" class="py-12 text-center text-[#64748B]">
                            <p class="font-semibold text-sm">Tidak ada tagihan aktif (belum lunas) untuk filter yang dipilih.</p>
                            <p class="text-xs text-[#94A3B8] mt-1">Tekan tombol "Proses Tagihan (Batch)" atau "Tambah Tunggakan Manual" di atas, atau cek menu Riwayat Pembayaran untuk tagihan yang sudah lunas.</p>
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

    {{-- ==================== MODAL INPUT TUNGGAKAN MANUAL (MIGRASI DATA LAMA) ==================== --}}
    <template x-teleport="body">
        <div x-show="manualModalOpen"
             x-cloak
             class="fixed inset-0 z-[999] mt-0 flex items-center justify-center p-4 bg-[#0F172A]/60 backdrop-blur-xs"
             @click.self="manualModalOpen = false">
        <div class="bg-white rounded-2xl border border-[#CBD5E1] shadow-2xl w-full max-w-lg overflow-hidden">
            <div class="px-6 py-4 border-b border-[#F1F5F9] bg-[#F8FAFC] flex items-center justify-between gap-3">
                <div>
                    <h3 class="text-sm font-bold text-[#0F172A]">Tambah Tunggakan Manual (Migrasi Data Lama)</h3>
                    <p class="text-[11px] text-[#64748B] mt-0.5">Tambahkan tagihan bulan-bulan sebelumnya yang belum dibayar warga</p>
                </div>
                <button type="button" @click="manualModalOpen = false" class="p-1.5 rounded-lg text-[#64748B] hover:text-[#0F172A] hover:bg-[#E2E8F0] cursor-pointer transition-colors">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>

            <form action="{{ route('admin.tagihan.manual.store') }}" method="POST" class="p-6 space-y-4 text-xs">
                @csrf

                <div>
                    <label class="font-bold text-[#0F172A] block mb-1">Cari & Pilih Unit Hunian <span class="text-[#DC2626]">*</span></label>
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

                <div class="grid grid-cols-2 gap-3.5">
                    <div>
                        <label class="font-bold text-[#0F172A] block mb-1">Bulan Tunggakan <span class="text-[#DC2626]">*</span></label>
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
                </div>

                <div class="grid grid-cols-2 gap-3.5">
                    <div>
                        <label class="font-bold text-[#0F172A] block mb-1">Volume Pemakaian (m³)</label>
                        <input type="number" name="volume_pemakaian" x-model="manualVolume" min="0" placeholder="Opsional, misal: 14"
                               class="w-full px-3.5 py-2.5 rounded-xl border border-[#CBD5E1] text-xs font-mono font-semibold text-[#0F172A] focus:outline-none focus:ring-2 focus:ring-[#2563EB] bg-white">
                        <p class="text-[10px] text-[#64748B] mt-1">Kosongkan nominal di kanan untuk hitung otomatis dari volume.</p>
                    </div>
                    <div>
                        <label class="font-bold text-[#0F172A] block mb-1">Nominal Pokok Tagihan (Rp)</label>
                        <input type="number" name="total_tagihan" x-model="manualNominal" min="0" step="500" placeholder="Isi langsung atau biarkan otomatis"
                               class="w-full px-3.5 py-2.5 rounded-xl border border-[#CBD5E1] text-xs font-mono font-bold text-[#0F172A] focus:outline-none focus:ring-2 focus:ring-[#2563EB] bg-white">
                        <p class="text-[10px] text-[#64748B] mt-1">Isi langsung nominal lama jika tidak pakai hitung m³.</p>
                    </div>
                </div>

                {{-- RINGKASAN KALKULASI DENDA OTOMATIS --}}
                <div class="rounded-xl border p-3.5 space-y-1.5"
                     :class="estimasiDenda > 0 ? 'bg-[#FEF2F2] border-[#FCA5A5]' : 'bg-[#F8FAFC] border-[#CBD5E1]'">
                    <div class="flex items-center justify-between text-[11px]">
                        <span class="font-semibold text-[#334155]">Nominal Pokok Tagihan:</span>
                        <span class="font-mono font-bold text-[#0F172A]" x-text="formatRupiah(estimasiPokok)"></span>
                    </div>
                    <div class="flex items-center justify-between text-[11px]">
                        <span class="font-semibold" :class="estimasiDenda > 0 ? 'text-[#B91C1C]' : 'text-[#334155]'">
                            Denda Keterlambatan (<span x-text="selisihBulan"></span> bln):
                        </span>
                        <span class="font-mono font-bold" :class="estimasiDenda > 0 ? 'text-[#DC2626]' : 'text-[#64748B]'" x-text="formatRupiah(estimasiDenda)"></span>
                    </div>
                    <div class="pt-1.5 border-t flex items-center justify-between text-xs"
                         :class="estimasiDenda > 0 ? 'border-[#FECACA]' : 'border-[#E2E8F0]'">
                        <span class="font-bold text-[#0F172A]">Total Kewajiban Saat Ini:</span>
                        <span class="font-mono font-black text-[#2563EB]" x-text="formatRupiah(estimasiPokok + estimasiDenda)"></span>
                    </div>
                    <p class="text-[10px] pt-0.5" :class="estimasiDenda > 0 ? 'text-[#991B1B]' : 'text-[#64748B]'">
                        <span x-show="estimasiDenda > 0">Periode ini sudah tertunggak ≥ 2 bulan sehingga otomatis dikenakan denda Rp 10.000.</span>
                        <span x-show="estimasiDenda === 0">Belum dikenakan denda. Denda Rp 10.000 otomatis berlaku jika belum dibayar hingga 2 bulan kemudian.</span>
                    </p>
                </div>

                <div class="flex items-center justify-end gap-2 pt-1">
                    <button type="button" @click="manualModalOpen = false"
                            class="px-4 py-2.5 rounded-xl bg-[#F1F5F9] hover:bg-[#E2E8F0] text-[#334155] text-xs font-bold cursor-pointer transition-colors">
                        Batal
                    </button>
                    <button type="submit"
                            class="btn-cyan-cta px-5 py-2.5 text-xs font-bold shadow-xs cursor-pointer">
                        Simpan Tunggakan
                    </button>
                </div>
            </form>
        </div>
        </div>
    </template>

</div>
@endsection
