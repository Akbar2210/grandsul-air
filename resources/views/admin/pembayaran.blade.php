@extends('layouts.admin')

@section('title', 'Pencatatan Pembayaran — Pengelolaan Air Terintegrasi Grand Sulawesi')
@section('page-title', 'Pencatatan Pembayaran')
@section('page-subtitle', 'Pencatatan transaksi pembayaran tunai atau transfer warga secara akurat')

@section('content')
<style>
@font-face {
    font-family: 'OCR A Std';
    src: local('OCR A Std'), local('OCR A Extended'), local('OCRAStd'), url('{{ asset("fonts/ocra.ttf") }}') format('truetype');
    font-weight: normal;
    font-style: normal;
}
.font-ocr, .font-ocr * {
    font-family: 'OCR A Std', 'OCR A Extended', 'OCR-A', monospace !important;
}
</style>
@php
    $formatBillCode = function ($bill): string {
        if (! $bill) {
            return '—';
        }
        $ym = preg_match('/^\d{4}-\d{2}$/', (string) $bill->priode) === 1
            ? substr((string) $bill->priode, 2, 2).substr((string) $bill->priode, 5, 2)
            : now()->format('ym');

        return $bill->kode_tagihan ?? ('TGH-'.$ym.'-'.str_pad((string) $bill->id, 4, '0', STR_PAD_LEFT));
    };

    $formatBillPeriode = function ($bill): string {
        if (! $bill) {
            return '—';
        }
        if (preg_match('/^\d{4}-\d{2}$/', (string) $bill->priode) === 1) {
            return \Carbon\Carbon::createFromFormat('!Y-m', (string) $bill->priode)->translatedFormat('M Y');
        }

        return (string) ($bill->priode ?: '—');
    };

    $initialUnitId = $selectedTagihan ? (int) $selectedTagihan->unit_id : 0;
    $initialUnitBills = $initialUnitId > 0 ? ($unpaidByUnit[$initialUnitId] ?? []) : [];
    $initialSelectedId = $selectedTagihan ? (string) $selectedTagihan->id : '';
    $initialSelectedIds = $initialSelectedId !== '' && collect($initialUnitBills)->contains('id', $initialSelectedId)
        ? [$initialSelectedId]
        : (count($initialUnitBills) > 0 ? [$initialUnitBills[0]['id']] : []);
    $initialActiveBill = collect($initialUnitBills)->firstWhere('id', $initialSelectedIds[0] ?? null);
@endphp
<div class="space-y-5" x-data="{
    unpaidByUnit: {{ Js::from($unpaidByUnit) }},
    currentUnitId: {{ $initialUnitId }},
    selectedIds: {{ Js::from($initialSelectedIds) }},
    currentUnit: {{ Js::from($selectedTagihan?->unit->nomor_rumah ?? '—') }},
    currentWarga: {{ Js::from($selectedTagihan?->unit->nama_pemilik ?? 'Pilih salah satu tagihan') }},
    currentBlok: {{ Js::from($selectedTagihan?->unit->blok->nama_blok ?? '—') }},
    currentKode: {{ Js::from($initialActiveBill['kode'] ?? $formatBillCode($selectedTagihan)) }},
    currentPeriode: {{ Js::from($initialActiveBill['periode'] ?? $formatBillPeriode($selectedTagihan)) }},
    currentPokok: {{ (float) ($initialActiveBill['pokok'] ?? $selectedTagihan?->total_tagihan ?? 0) }},
    currentDenda: {{ (float) ($initialActiveBill['denda'] ?? ($selectedTagihan ? $selectedTagihan->getDendaEfektif() : 0)) }},
    currentTotal: {{ (float) ($initialActiveBill['total'] ?? ($selectedTagihan ? $selectedTagihan->getSisaKewajiban() : 0)) }},
    currentVol: {{ (float) ($initialActiveBill['vol'] ?? $selectedTagihan?->volume_pemakaian ?? 0) }},
    jumlahBayar: {{ (float) ($initialActiveBill['total'] ?? ($selectedTagihan ? $selectedTagihan->getSisaKewajiban() : 0)) }},
    metode: 'Tunai',
    statusResult: 'lunas',
    searchKeyword: '',
    showSuccessAlert: true,

    get unitBills() {
        return this.unpaidByUnit[this.currentUnitId] || [];
    },

    get selectedBills() {
        return this.unitBills.filter(b => this.selectedIds.includes(String(b.id)));
    },

    get primaryTagihanId() {
        return this.selectedIds.length > 0 ? this.selectedIds[0] : '';
    },

    syncTotals() {
        const list = this.selectedBills;
        if (list.length === 0) {
            this.currentPokok = 0;
            this.currentDenda = 0;
            this.currentTotal = 0;
            this.currentVol = 0;
            this.currentKode = '—';
            this.currentPeriode = 'Pilih bulan';
            this.jumlahBayar = 0;
            this.cekStatus();
            return;
        }

        this.currentPokok = list.reduce((sum, b) => sum + Number(b.pokok || 0), 0);
        this.currentDenda = list.reduce((sum, b) => sum + Number(b.denda || 0), 0);
        this.currentTotal = list.reduce((sum, b) => sum + Number(b.total || 0), 0);
        this.currentVol = list.reduce((sum, b) => sum + Number(b.vol || 0), 0);
        this.jumlahBayar = this.currentTotal;

        if (list.length === 1) {
            this.currentKode = list[0].kode;
            this.currentPeriode = list[0].periode;
        } else {
            this.currentKode = list.length + ' BULAN SEKALIGUS';
            this.currentPeriode = list[0].periode + ' s/d ' + list[list.length - 1].periode;
        }

        this.cekStatus();
    },

    pickBill(b) {
        const unitId = Number(b.unit_id);
        this.showSuccessAlert = false;
        this.currentUnitId = unitId;
        this.currentUnit = b.unit;
        this.currentWarga = b.warga;
        this.currentBlok = b.blok;
        this.selectedIds = [String(b.id)];
        this.syncTotals();

        if (window.history && window.history.replaceState) {
            const url = new URL(window.location.href);
            url.searchParams.set('tagihan_id', b.id);
            window.history.replaceState({}, '', url.toString());
        }

        const formCard = document.getElementById('formulir-pembayaran-card');
        if (formCard && window.innerWidth < 1024) {
            formCard.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    },

    toggleBillId(id) {
        const sid = String(id);
        if (this.selectedIds.includes(sid)) {
            if (this.selectedIds.length === 1) {
                return;
            }
            this.selectedIds = this.selectedIds.filter(x => x !== sid);
        } else {
            this.selectedIds = [...this.selectedIds, sid];
        }
        this.syncTotals();
    },

    selectOldestOnly() {
        if (this.unitBills.length === 0) return;
        this.selectedIds = [String(this.unitBills[0].id)];
        this.syncTotals();
    },

    selectAllForUnit() {
        if (this.unitBills.length === 0) return;
        this.selectedIds = this.unitBills.map(b => String(b.id));
        this.syncTotals();
    },

    setExactTotal() {
        this.jumlahBayar = this.currentTotal;
        this.cekStatus();
    },

    cekStatus() {
        if (this.jumlahBayar >= this.currentTotal && this.currentTotal > 0) {
            this.statusResult = 'lunas';
        } else {
            this.statusResult = 'sebagian';
        }
    },

    formatRupiah(num) {
        return 'Rp ' + Number(num || 0).toLocaleString('id-ID');
    },

    matchesSearch(unit, warga) {
        if (!this.searchKeyword) return true;
        const q = this.searchKeyword.toLowerCase().trim();
        return unit.includes(q) || warga.includes(q);
    }
}">

    {{-- ==================== 3 KARTU STATISTIK CEPAT (BENTUK ASLI DIPERTAHANKAN) ==================== --}}
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div class="bg-white rounded-xl border border-[#CBD5E1] p-4 sm:p-5 shadow-sm">
            <span class="text-[11px] font-bold text-[#0F172A] uppercase tracking-wider block">TAGIHAN TERTUNDA</span>
            <div class="mt-1 text-2xl font-black text-[#0F172A] tracking-tight font-mono tabular-nums">
                {{ $unpaidBills->count() }} <span class="text-xs font-sans font-semibold text-[#0F172A]">Tagihan</span>
            </div>
            <span class="text-[11px] text-[#64748B] font-medium mt-1 block">{{ $totalUnitMenunggak }} Unit Menunggu Pelunasan</span>
        </div>

        <div class="bg-white rounded-xl border border-[#CBD5E1] p-4 sm:p-5 shadow-sm">
            <span class="text-[11px] font-bold text-[#0F172A] uppercase tracking-wider block">TOTAL NOMINAL PIUTANG</span>
            <div class="mt-1 text-2xl font-black text-[#0F172A] tracking-tight font-mono tabular-nums">
                Rp {{ number_format($totalPiutangKewajiban, 0, ',', '.') }}
            </div>
            <span class="text-[11px] font-medium mt-1 block {{ $totalPiutangDenda > 0 ? 'text-[#DC2626]' : 'text-[#64748B]' }}">
                @if($totalPiutangDenda > 0)
                    Termasuk denda keterlambatan Rp {{ number_format($totalPiutangDenda, 0, ',', '.') }}
                @else
                    Periode {{ $periodeStr }}
                @endif
            </span>
        </div>

        <div class="bg-white rounded-xl border border-[#CBD5E1] p-4 sm:p-5 shadow-sm">
            <span class="text-[11px] font-bold text-[#0F172A] uppercase tracking-wider block">ATURAN DENDA & METODE</span>
            <div class="mt-1 text-2xl font-black text-[#0F172A] tracking-tight">
                Tunai / Transfer
            </div>
            <span class="text-[11px] text-[#64748B] font-medium mt-1 block">Denda Rp 10.000 otomatis jika tunggakan ≥ 2 bulan</span>
        </div>
    </div>

    {{-- ==================== 2-KOLOM UTAMA (50% / 50% BULLETPROOF GRID) ==================== --}}
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 items-start">

        {{-- ==================== PANEL KIRI: FORMULIR PEMBAYARAN ==================== --}}
        <div id="formulir-pembayaran-card" class="bg-white rounded-xl border border-[#CBD5E1] shadow-sm overflow-hidden scroll-mt-6">
            <div class="px-6 py-2.5 border-b border-[#F1F5F9] bg-[#F8FAFC]/50 flex items-center justify-between gap-2">
                <div>
                    <h2 class="text-sm font-bold text-[#0F172A]">Formulir Catat Pembayaran</h2>
                    <p class="text-xs text-[#64748B]">Bisa bayar 1 bulan saja atau beberapa bulan sekaligus</p>
                </div>
                <a href="{{ route('admin.tagihan') }}" class="text-[11px] font-bold text-[#2563EB] hover:text-[#1D4ED8] whitespace-nowrap">
                    + Input Tunggakan
                </a>
            </div>

            <form action="{{ route('admin.pembayaran.store') }}" method="POST" enctype="multipart/form-data" class="px-6 pt-2 pb-5 space-y-3.5 text-xs">
                @csrf

                <input type="hidden" name="tagihan_id" :value="primaryTagihanId">
                <template x-for="sid in selectedIds" :key="'hidden-' + sid">
                    <input type="hidden" name="tagihan_ids[]" :value="sid">
                </template>

                {{-- KARTU TIKET / VOUCHER IDENTITAS & TAGIHAN (SINGLE SEAMLESS VECTOR PATH) --}}
                <div class="relative w-full h-[165px] select-none font-ocr">

                    {{-- SINGLE SEAMLESS VECTOR TICKET SHAPE --}}
                    <svg class="absolute inset-0 w-full h-full pointer-events-none z-0" viewBox="0 0 460 165" preserveAspectRatio="none">
                        <path d="
                            M 18, 1.5
                            L 442, 1.5
                            A 16,16 0 0 1 458.5, 18
                            L 458.5, 26
                            A 6,6 0 0 0 458.5, 38
                            L 458.5, 48
                            A 6,6 0 0 0 458.5, 60
                            L 458.5, 70
                            A 12,12 0 0 0 458.5, 94
                            L 458.5, 104
                            A 6,6 0 0 0 458.5, 116
                            L 458.5, 126
                            A 6,6 0 0 0 458.5, 138
                            L 458.5, 147
                            A 16,16 0 0 1 442, 163.5
                            L 18, 163.5
                            A 16,16 0 0 1 1.5, 147
                            L 1.5, 138
                            A 6,6 0 0 0 1.5, 126
                            L 1.5, 116
                            A 6,6 0 0 0 1.5, 104
                            L 1.5, 94
                            A 12,12 0 0 0 1.5, 70
                            L 1.5, 60
                            A 6,6 0 0 0 1.5, 48
                            L 1.5, 38
                            A 6,6 0 0 0 1.5, 26
                            L 1.5, 18
                            A 16,16 0 0 1 18, 1.5
                            Z
                        " fill="#FFFFFF" stroke="#64748B" stroke-width="1.25" vector-effect="non-scaling-stroke" />

                        <line x1="14" y1="82" x2="446" y2="82"
                              stroke="#64748B" stroke-width="1.2" stroke-dasharray="6,4" stroke-opacity="0.5" vector-effect="non-scaling-stroke" />
                    </svg>

                    {{-- BAGIAN ATAS: UNIT & IDENTITAS + PILL HITAM --}}
                    <div class="relative z-10 px-8 pt-3 font-mono">
                        <div class="flex items-center justify-between gap-3">
                            <span class="text-[11px] font-bold text-[#0F172A] tracking-wider uppercase shrink-0">UNIT & IDENTITAS</span>
                            <div class="h-[1px] bg-[#64748B]/30 flex-1"></div>
                            <span class="bg-[#0B1E3D] text-white font-mono font-bold text-xs px-3 py-0.5 rounded-lg tracking-wider shrink-0" x-text="currentUnit"></span>
                        </div>

                        <div class="mt-2 space-y-0.5 text-xs">
                            <div class="flex justify-between items-center">
                                <span class="text-[#0F172A] tracking-wide">Nama Pemilik &nbsp;:</span>
                                <span class="font-bold text-[#0F172A]" x-text="currentWarga"></span>
                            </div>
                            <div class="flex justify-between items-center">
                                <span class="text-[#0F172A] tracking-wide">Volume Terpilih :</span>
                                <span class="font-bold text-[#0F172A]" x-text="currentVol + ' m³'"></span>
                            </div>
                        </div>
                    </div>

                    {{-- BAGIAN BAWAH: KODE TAGIHAN & TOTAL KEWAJIBAN --}}
                    <div class="absolute bottom-2.5 left-8 right-8 z-10 flex justify-between items-end font-mono">
                        <div class="min-w-0 pr-2">
                            <span class="text-[10px] font-bold text-[#0F172A] uppercase tracking-wider block truncate">
                                <span x-text="selectedIds.length > 1 ? 'MULTI-BULAN' : 'KODE TAGIHAN'"></span>
                                <span class="text-[#64748B]" x-text="currentPeriode && currentPeriode !== '—' ? (' • ' + currentPeriode) : ''"></span>
                            </span>
                            <span class="text-sm font-extrabold text-[#0F172A] tracking-wider block mt-0.5 truncate" x-text="currentKode"></span>
                        </div>
                        <div class="text-right shrink-0">
                            <span class="text-[10px] font-bold text-[#0F172A] uppercase tracking-wider block">TOTAL KEWAJIBAN</span>
                            <span class="text-lg font-black text-[#2563EB] tracking-tight block leading-tight mt-0.5" x-text="formatRupiah(currentTotal)"></span>
                            <span x-show="currentDenda > 0" class="text-[10px] font-sans font-bold text-[#DC2626] block leading-tight" x-text="'Sudah termasuk denda ' + formatRupiah(currentDenda)"></span>
                        </div>
                    </div>

                </div>

                {{-- ==================== RINCIAN TUNGGAKAN PER BULAN UNTUK UNIT TERPILIH ==================== --}}
                <div x-show="unitBills.length > 0" class="rounded-xl border border-[#CBD5E1] bg-[#F8FAFC] overflow-hidden">
                    <div class="px-3.5 py-2.5 border-b border-[#E2E8F0] bg-white flex flex-wrap sm:flex-nowrap items-center justify-between gap-2">
                        <div class="flex items-center gap-1.5 min-w-0">
                            <span class="text-[11px] font-bold text-[#0F172A] truncate">Rincian Tunggakan Unit <span x-text="currentUnit"></span></span>
                            <span class="text-[11px] font-bold whitespace-nowrap shrink-0"
                                  :class="unitBills.length >= 2 ? 'text-[#DC2626]' : 'text-[#2563EB]'"
                                  x-text="'• ' + unitBills.length + ' Bulan'"></span>
                        </div>
                        <div x-show="unitBills.length > 1" class="flex items-center gap-1.5 shrink-0">
                            <button type="button"
                                    @click="selectOldestOnly()"
                                    :class="selectedIds.length === 1 && selectedIds[0] === String(unitBills[0]?.id) ? 'bg-[#0F172A] text-white border-[#0F172A]' : 'bg-white text-[#334155] border-[#CBD5E1] hover:bg-[#F1F5F9]'"
                                    class="px-2.5 py-1 rounded-lg border text-[10px] font-bold cursor-pointer transition-colors whitespace-nowrap">
                                Bayar 1 Bulan
                            </button>
                            <button type="button"
                                    @click="selectAllForUnit()"
                                    :class="selectedIds.length === unitBills.length ? 'bg-[#2563EB] text-white border-[#2563EB]' : 'bg-white text-[#2563EB] border-[#BFDBFE] hover:bg-[#EFF6FF]'"
                                    class="px-2.5 py-1 rounded-lg border text-[10px] font-bold cursor-pointer transition-colors whitespace-nowrap">
                                Bayar Sekaligus (<span x-text="unitBills.length"></span>)
                            </button>
                        </div>
                    </div>

                    <div class="divide-y divide-[#E2E8F0] max-h-[210px] overflow-y-auto">
                        <template x-for="item in unitBills" :key="'unit-bill-' + item.id">
                            <label @click.prevent="toggleBillId(item.id)"
                                   class="flex items-center justify-between gap-3 px-3.5 py-2.5 cursor-pointer transition-colors select-none"
                                   :class="selectedIds.includes(String(item.id)) ? 'bg-[#EFF6FF]/70' : 'bg-white hover:bg-[#F8FAFC]'">
                                <div class="flex items-start gap-2.5 min-w-0">
                                    <input type="checkbox"
                                           :checked="selectedIds.includes(String(item.id))"
                                           class="mt-0.5 rounded border-[#94A3B8] text-[#2563EB] focus:ring-[#2563EB] cursor-pointer pointer-events-none">
                                    <div class="min-w-0">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span class="font-bold text-[#0F172A] text-xs" x-text="item.periode"></span>
                                            <span class="font-mono text-[10px] text-[#64748B]" x-text="item.kode"></span>
                                            <span x-show="item.is_manual" class="px-1.5 py-0.5 rounded bg-[#FEF3C7] text-[#92400E] border border-[#FCD34D] text-[9px] font-bold uppercase">Manual</span>
                                            <span x-show="item.status_bayar === 'sebagian'" class="px-1.5 py-0.5 rounded bg-[#EFF6FF] text-[#1D4ED8] border border-[#93C5FD] text-[9px] font-bold uppercase">Sebagian</span>
                                        </div>
                                        <div class="mt-0.5 flex flex-wrap items-center gap-1.5 text-[10px]">
                                            <span class="text-[#64748B]">Pokok <span class="font-mono font-semibold text-[#334155]" x-text="formatRupiah(item.pokok)"></span></span>
                                            <template x-if="item.denda > 0">
                                                <span class="font-semibold text-[#DC2626]">
                                                    • + Denda <span class="font-mono" x-text="formatRupiah(item.denda)"></span> (<span x-text="item.selisih_bulan"></span> bln)
                                                </span>
                                            </template>
                                            <template x-if="item.denda === 0">
                                                <span class="text-[#94A3B8]">• Tanpa denda</span>
                                            </template>
                                            <template x-if="item.sudah_dibayar > 0">
                                                <span class="text-[#15803D] font-semibold">• Terbayar <span class="font-mono" x-text="formatRupiah(item.sudah_dibayar)"></span></span>
                                            </template>
                                        </div>
                                    </div>
                                </div>
                                <div class="text-right shrink-0">
                                    <span class="font-mono font-extrabold text-xs text-[#0F172A] block tabular-nums" x-text="formatRupiah(item.total)"></span>
                                </div>
                            </label>
                        </template>
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div>
                        <label class="font-bold text-[#0F172A] block mb-1">Tanggal Bayar <span class="text-[#DC2626]">*</span></label>
                        <input type="date" name="tgl_bayar" value="{{ date('Y-m-d') }}" max="{{ date('Y-m-d') }}" required
                               class="w-full px-3.5 py-2.5 rounded-xl border border-[#CBD5E1] text-xs font-mono font-semibold text-[#0F172A] focus:outline-none focus:ring-2 focus:ring-[#2563EB] bg-white tabular-nums">
                    </div>
                    <div>
                        <label class="font-bold text-[#0F172A] block mb-1">Nominal Bayar (Rp) <span class="text-[#DC2626]">*</span></label>
                        <input type="number" name="jumlah_bayar" x-model.number="jumlahBayar" @input="cekStatus()" placeholder="0" required
                               class="w-full px-3.5 py-2.5 rounded-xl border border-[#CBD5E1] text-xs font-bold text-[#0F172A] focus:outline-none focus:ring-2 focus:ring-[#2563EB] font-mono tabular-nums">
                    </div>
                </div>

                <div>
                    <label class="font-bold text-[#0F172A] block mb-1.5">Metode Pembayaran <span class="text-[#DC2626]">*</span></label>
                    <div class="grid grid-cols-2 gap-3">
                        <button type="button" @click="metode = 'Tunai'"
                                :class="metode === 'Tunai' ? 'bg-[#0F172A] text-white font-normal border-[#0F172A] shadow-xs' : 'bg-[#F8FAFC] text-[#64748B] hover:bg-[#F1F5F9] border-[#CBD5E1] font-normal'"
                                class="py-2.5 px-3 rounded-xl border text-xs flex items-center justify-center gap-2 transition-all cursor-pointer">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M2.25 18.75a60.07 60.07 0 0115.797 2.101c.727.198 1.453-.342 1.453-1.096V18.75M3.75 4.5v.75A.75.75 0 013 6h-.75m0 0v-.375c0-.621.504-1.125 1.125-1.125H20.25M2.25 6v9m18-10.5v.75c0 .414.336.75.75.75h.75m-1.5-1.5h.375c.621 0 1.125.504 1.125 1.125v9.75c0 .621-.504 1.125-1.125 1.125h-.375m1.5-1.5H21a.75.75 0 00-.75.75v.75m0 0H3.75m0 0h-.375a1.125 1.125 0 01-1.125-1.125V15m1.5 1.5v-.75A.75.75 0 003 15h-.75M15 10.5a3 3 0 11-6 0 3 3 0 016 0zm6 3a2.25 2.25 0 01-2.25 2.25H5.25A2.25 2.25 0 013 13.5v-3a2.25 2.25 0 012.25-2.25h13.5A2.25 2.25 0 0121 10.5v3z"/></svg>
                            <span>Tunai</span>
                        </button>
                        <button type="button" @click="metode = 'Transfer'"
                                :class="metode === 'Transfer' ? 'bg-[#0F172A] text-white font-normal border-[#0F172A] shadow-xs' : 'bg-[#F8FAFC] text-[#64748B] hover:bg-[#F1F5F9] border-[#CBD5E1] font-normal'"
                                class="py-2.5 px-3 rounded-xl border text-xs flex items-center justify-center gap-2 transition-all cursor-pointer">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M7.5 21L3 16.5m0 0L7.5 12M3 16.5h13.5m0-13.5L21 7.5m0 0L16.5 12M21 7.5H7.5"/></svg>
                            <span>Transfer Bank</span>
                        </button>
                    </div>
                    <input type="hidden" name="metode_bayar" :value="metode">
                </div>

                <div x-show="metode === 'Transfer'" x-cloak class="space-y-1.5">
                    <label for="bukti_transfer" class="block text-[11px] font-bold text-[#334155]">
                        Bukti Transfer Bank <span class="font-normal text-[#64748B]">(Opsional — JPG/PNG maks. 2 MB)</span>
                    </label>
                    <input id="bukti_transfer"
                           type="file"
                           name="bukti_transfer"
                           accept="image/jpeg,image/png,.jpg,.jpeg,.png"
                           class="block w-full text-xs text-[#334155] file:mr-3 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:text-xs file:font-semibold file:bg-[#F1F5F9] file:text-[#0F172A] hover:file:bg-[#E2E8F0] border border-[#CBD5E1] rounded-xl p-1.5 bg-white">
                    @error('bukti_transfer')
                        <p class="text-[11px] font-semibold text-[#DC2626]">{{ $message }}</p>
                    @enderror
                </div>

                <div class="pt-2">
                    <button type="submit"
                            :disabled="selectedIds.length === 0"
                            class="btn-cyan-cta w-full py-3.5 text-xs font-bold flex items-center justify-center gap-2 shadow-xs cursor-pointer disabled:opacity-50">
                        <span x-text="selectedIds.length > 1 ? ('Simpan Pembayaran Sekaligus (' + selectedIds.length + ' Bulan)') : 'Simpan Pembayaran'"></span>
                    </button>
                </div>

                @if(session('pembayaran_success'))
                <div x-show="showSuccessAlert"
                     x-transition.opacity.duration.150ms
                     class="p-3.5 bg-[#DCFCE7] border border-[#86EFAC] rounded-xl flex items-start gap-2.5 shadow-xs" role="status">
                    <svg class="w-4 h-4 text-[#16A34A] shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                    <div class="flex-1 min-w-0">
                        <p class="text-xs font-bold text-[#15803D]">Pembayaran berhasil</p>
                        <p class="text-[11px] text-[#166534] mt-0.5">{{ session('pembayaran_success') }}</p>
                    </div>
                    <button type="button"
                            @click="showSuccessAlert = false"
                            aria-label="Tutup notifikasi"
                            class="text-[#166534]/70 hover:text-[#166534] text-xs font-bold leading-none p-1 cursor-pointer">
                        ✕
                    </button>
                </div>
                @endif

                @if(!old('_profile_modal') && $errors->any())
                <div class="p-3.5 bg-[#FEF2F2] border border-[#FECACA] rounded-xl text-xs text-[#DC2626] space-y-1" role="alert">
                    @foreach($errors->all() as $err)
                        <p>• {{ $err }}</p>
                    @endforeach
                </div>
                @endif
            </form>
        </div>

        {{-- ==================== PANEL KANAN: DAFTAR TAGIHAN BELUM LUNAS ==================== --}}
        <div class="bg-white rounded-xl border border-[#CBD5E1] shadow-sm overflow-hidden">
            <div class="px-5 py-3.5 border-b border-[#F1F5F9] flex flex-col sm:flex-row sm:items-center justify-between gap-3 bg-[#F8FAFC]/50">
                <h3 class="text-sm font-bold text-[#0F172A]">Daftar Tagihan Tertunda</h3>
                <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md bg-[#F8FAFC] text-[#0F172A] text-xs font-mono font-bold border border-[#CBD5E1] shrink-0 self-start sm:self-auto">
                    <span class="w-1.5 h-1.5 rounded-full bg-[#D97706]"></span>
                    <span>{{ $unpaidBills->count() }} Menunggu</span>
                </span>
            </div>

            <div class="p-4 border-b border-[#F1F5F9] bg-white">
                <div class="relative">
                    <svg class="w-4 h-4 text-[#94A3B8] absolute left-3.5 top-1/2 -translate-y-1/2" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607z"/></svg>
                    <input type="text" x-model="searchKeyword" placeholder="Cari unit (misal: A-05) atau nama warga..."
                           class="w-full pl-10 pr-3.5 py-2 rounded-xl border border-[#CBD5E1] text-xs font-medium text-[#0F172A] focus:outline-none focus:ring-2 focus:ring-[#2563EB]">
                </div>
            </div>

            <div class="overflow-x-auto max-h-[580px] overflow-y-auto">
                <table class="w-full text-left text-xs">
                    <thead class="sticky top-0 bg-[#F8FAFC] z-10 border-b border-[#CBD5E1] text-[#0F172A] font-bold uppercase tracking-wider text-[11px]">
                        <tr>
                            <th class="py-3 px-4 text-center whitespace-nowrap">Unit</th>
                            <th class="py-3 px-3">Nama Warga</th>
                            <th class="py-3 px-3 text-right">Volume</th>
                            <th class="py-3 px-3 text-right">Total Kewajiban</th>
                            <th class="py-3 px-4 text-right">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-[#F1F5F9]">
                        @forelse($unpaidBills as $b)
                        @php
                            $billPeriode = $formatBillPeriode($b);
                            $isTunggakanLama = preg_match('/^\d{4}-\d{2}$/', (string) $b->priode) === 1 && $b->priode < now()->format('Y-m');
                            $dendaEfektif = $b->getDendaEfektif();
                            $sisaKewajiban = $b->getSisaKewajiban();
                            $unitArrearsCount = $unitUnpaidCounts[(int) $b->unit_id] ?? 1;
                            $billPayload = [
                                'id' => (string) $b->id,
                                'unit_id' => (int) $b->unit_id,
                                'unit' => $b->unit->nomor_rumah,
                                'warga' => $b->unit->nama_pemilik,
                                'blok' => $b->unit->blok->nama_blok ?? 'Blok',
                                'total' => $sisaKewajiban,
                                'vol' => (float) $b->volume_pemakaian,
                                'kode' => $formatBillCode($b),
                                'periode' => $billPeriode,
                            ];
                        @endphp
                        <tr class="transition-colors cursor-pointer select-none"
                            :class="selectedIds.includes('{{ $b->id }}') ? 'bg-[#EFF6FF]/60' : 'hover:bg-[#F8FAFC]'"
                            x-show="matchesSearch({{ Js::from(strtolower((string) $b->unit->nomor_rumah)) }}, {{ Js::from(strtolower((string) $b->unit->nama_pemilik)) }})"
                            @click="pickBill({{ Js::from($billPayload) }})">
                            <td class="py-3.5 px-4 text-center whitespace-nowrap">
                                <div class="inline-flex flex-col items-center">
                                    <span class="font-mono font-bold text-xs text-[#0F172A] tabular-nums">
                                        {{ $b->unit->nomor_rumah }}
                                    </span>
                                    @if($unitArrearsCount >= 2)
                                    <span class="mt-0.5 text-[10px] font-bold text-[#DC2626]">
                                        {{ $unitArrearsCount }} Bulan
                                    </span>
                                    @endif
                                </div>
                            </td>
                            <td class="py-3.5 px-3">
                                <span class="font-bold text-[#0F172A] block">{{ $b->unit->nama_pemilik }}</span>
                                <span class="text-[10px] text-[#64748B] block">
                                    {{ $b->unit->blok->nama_blok ?? 'Blok' }} •
                                    <span class="{{ $isTunggakanLama ? 'font-bold text-[#DC2626]' : 'font-semibold text-[#0F172A]' }}">{{ $billPeriode }}</span>
                                </span>
                                @if($dendaEfektif > 0)
                                <span class="block mt-0.5 text-[10px] font-semibold text-[#DC2626]">
                                    + Denda Rp {{ number_format($dendaEfektif, 0, ',', '.') }}
                                </span>
                                @endif
                            </td>
                            <td class="py-3.5 px-3 text-right font-mono font-semibold text-[#64748B] whitespace-nowrap tabular-nums">
                                {{ $b->volume_pemakaian }} m³
                            </td>
                            <td class="py-3.5 px-3 text-right font-mono whitespace-nowrap tabular-nums">
                                <span class="font-extrabold text-[#0F172A] block">Rp {{ number_format($sisaKewajiban, 0, ',', '.') }}</span>
                                @if($dendaEfektif > 0)
                                <span class="text-[10px] text-[#64748B] font-sans">Pokok Rp {{ number_format($b->total_tagihan, 0, ',', '.') }}</span>
                                @endif
                            </td>
                            <td class="py-3.5 px-4 text-right whitespace-nowrap">
                                <a href="{{ route('admin.pembayaran', ['tagihan_id' => $b->id]) }}"
                                   @click.stop.prevent="pickBill({{ Js::from($billPayload) }})"
                                   :class="selectedIds.includes('{{ $b->id }}') ? 'bg-white border-2 border-[#0F172A] text-[#0F172A] font-normal shadow-xs' : 'bg-[#2563EB] hover:bg-[#1D4ED8] text-white border-2 border-transparent'"
                                   class="inline-flex items-center justify-center px-3 py-1 rounded-lg font-normal text-[11px] transition-all cursor-pointer whitespace-nowrap">
                                    Pilih
                                </a>
                            </td>
                        </tr>
                        @empty
                        <tr>
                            <td colspan="5" class="py-12 text-center text-[#64748B]">
                                <svg class="w-10 h-10 mx-auto text-[#16A34A] mb-2" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                <p class="font-bold text-[#0F172A] text-xs">Seluruh Tagihan Warga Telah Lunas</p>
                            </td>
                        </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

    </div>

    {{-- ==================== MODAL PILIHAN CETAK NOTA SETELAH PEMBAYARAN ==================== --}}
    @if(session('pembayaran_nota_prompt') && ! empty(session('pembayaran_nota_prompt')['notas']))
        @php $notaPrompt = session('pembayaran_nota_prompt'); @endphp
        <template x-teleport="body">
            <div x-data="{
                    open: false,
                    init() {
                        const show = () => requestAnimationFrame(() => { this.open = true; });
                        if (window.__vtFinished && typeof window.__vtFinished.then === 'function') {
                            window.__vtFinished.then(show);
                        } else {
                            show();
                        }
                    }
                 }"
                 x-show="open"
                 style="display: none;"
                 x-transition:enter="transition ease-out duration-200"
                 x-transition:enter-start="opacity-0"
                 x-transition:enter-end="opacity-100"
                 x-transition:leave="transition ease-in duration-150"
                 x-transition:leave-start="opacity-100"
                 x-transition:leave-end="opacity-0"
                 x-on:keydown.escape.window="open = false"
                 class="fixed inset-0 z-[999] mt-0 flex items-center justify-center p-4 sm:p-6 bg-[#0F172A]/60">
                <div @click.outside="open = false"
                     x-show="open"
                     x-transition:enter="transition ease-out duration-200"
                     x-transition:enter-start="opacity-0 transform scale-95"
                     x-transition:enter-end="opacity-100 transform scale-100"
                     x-transition:leave="transition ease-in duration-150"
                     x-transition:leave-start="opacity-100 transform scale-100"
                     x-transition:leave-end="opacity-0 transform scale-95"
                     class="w-full max-w-md bg-white rounded-2xl border border-[#CBD5E1] shadow-xl overflow-hidden">
                    <div class="px-6 py-5 text-center border-b border-[#F1F5F9] bg-white">
                        <div class="w-12 h-12 mx-auto rounded-full bg-[#16A34A] text-white flex items-center justify-center shadow-sm">
                            <svg class="w-7 h-7" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M4.5 12.75l6 6 9-13.5"/>
                            </svg>
                        </div>
                        <h3 class="mt-3 text-base font-extrabold text-[#166534]">Pembayaran Berhasil Dicatat</h3>
                        <p class="mt-1 text-xs text-[#15803D]">
                            Unit <strong>{{ $notaPrompt['unit'] }}</strong> ({{ $notaPrompt['warga'] }}) •
                            <strong>Rp {{ number_format((float) $notaPrompt['total'], 0, ',', '.') }}</strong> ({{ $notaPrompt['metode'] }})
                        </p>
                    </div>

                    <div class="p-6 space-y-5">
                        <div class="text-center">
                            <p class="text-sm font-bold text-[#0F172A]">Apakah Anda ingin mencetak Nota Kriptografis sekarang?</p>
                            <p class="mt-1 text-xs text-[#64748B]">Nota dilengkapi QR Tanda Tangan Digital terenkripsi RSA-2048 &amp; SHA-256. Anda juga bisa mencetaknya kapan saja lewat menu Riwayat Pembayaran.</p>
                        </div>

                        @if(count($notaPrompt['notas']) === 1)
                            @php $singleNota = $notaPrompt['notas'][0]; @endphp
                            <div class="flex flex-col gap-2">
                                <a href="{{ $singleNota['url'] }}?format=pdf&download=1"
                                   download
                                   @click="open = false"
                                   class="w-full inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-xl bg-[#0F172A] hover:bg-[#1E293B] text-white text-xs font-bold shadow-xs transition-colors">
                                    <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 9V2h12v7M6 18H4a2 2 0 01-2-2v-5a2 2 0 012-2h16a2 2 0 012 2v5a2 2 0 01-2 2h-2M6 14h12v8H6z"/>
                                    </svg>
                                    <span>Ya, Cetak Nota PDF ({{ $singleNota['periode'] }})</span>
                                </a>
                                <div class="grid grid-cols-2 gap-2">
                                    <a href="{{ $singleNota['url'] }}"
                                       target="_blank"
                                       @click="open = false"
                                       class="inline-flex items-center justify-center px-3 py-2 rounded-xl bg-[#EFF6FF] hover:bg-[#DBEAFE] border border-[#BFDBFE] text-[#1D4ED8] text-xs font-bold transition-colors whitespace-nowrap">
                                        Pratinjau Nota
                                    </a>
                                    <button type="button"
                                            @click="open = false"
                                            class="inline-flex items-center justify-center px-3 py-2 rounded-xl bg-white hover:bg-[#F8FAFC] border border-[#CBD5E1] text-[#334155] text-xs font-bold cursor-pointer transition-colors whitespace-nowrap">
                                        Tidak, Lanjut Pembayaran
                                    </button>
                                </div>
                            </div>
                        @else
                            <div class="space-y-2">
                                <p class="text-[11px] font-bold uppercase tracking-wider text-[#475569]">Pilih Nota PDF Periode yang Ingin Dicetak:</p>
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                                    @foreach($notaPrompt['notas'] as $itemNota)
                                        <a href="{{ $itemNota['url'] }}?format=pdf&download=1"
                                           download
                                           class="inline-flex items-center justify-center gap-1.5 px-3 py-2 rounded-xl bg-[#0F172A] hover:bg-[#1E293B] text-white text-xs font-bold shadow-xs transition-colors whitespace-nowrap">
                                            <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M6 9V2h12v7M6 18H4a2 2 0 01-2-2v-5a2 2 0 012-2h16a2 2 0 012 2v5a2 2 0 01-2 2h-2M6 14h12v8H6z"/>
                                            </svg>
                                            <span>Cetak PDF {{ $itemNota['periode'] }}</span>
                                        </a>
                                    @endforeach
                                </div>
                            </div>
                            <button type="button"
                                    @click="open = false"
                                    class="w-full inline-flex items-center justify-center px-4 py-2.5 rounded-xl bg-white hover:bg-[#F8FAFC] border border-[#CBD5E1] text-[#334155] text-xs font-bold cursor-pointer transition-colors whitespace-nowrap">
                                Tidak, Selesai &amp; Lanjut Pembayaran
                            </button>
                        @endif
                    </div>
                </div>
            </div>
        </template>
    @endif

</div>
@endsection
