<?php

namespace App\Services\BatchProcessing;

use App\Models\BacaanMeter;
use App\Models\Tagihan;
use App\Models\TarifAir;
use App\Models\UnitHunian;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class BatchTagihanService
{
    // Batas minimal tunggakan untuk diterbitkan surat resmi (4 bulan)
    public const MIN_BULAN_TUNGGAKAN = 4;

    // Nominal denda per tagihan yang menunggak >= 2 bulan sesuai aturan PT. Arista Jaya (Rp 10.000)
    public const DENDA_PER_BULAN = 10000;

    // Biaya beban / administrasi tetap per bulan (Rp 11.000)
    public const BIAYA_BEBAN_ADMIN = 11000;

    // ========================================================================
    // BAGIAN 1: EKSEKUSI PEMROSESAN TAGIHAN MASSAL (BATCH BILLING)
    // ========================================================================

    /**
     * Alur kerja metode batch: data yang sudah difoto dan divalidasi tidak langsung jadi nota satu per satu,
     * melainkan dikumpulkan di antrean (queue). Fungsi ini akan memproses semua antrean tersebut secara
     * serentak menggunakan bulk insert per chunk agar 700 unit selesai dalam hitungan detik tanpa timeout
     * sekaligus mencegah duplikasi tagihan pada periode yang sama.
     *
     * @return array{
     *     periode: string,
     *     already_processed: bool,
     *     existing_bills_count: int,
     *     processed_count: int,
     *     new_bills_count: int,
     *     nota_issued_count: int,
     *     surat_generated_count: int
     * }
     */
    public function executeBatchBilling(?string $periode = null): array
    {
        $targetPeriode = ($periode !== null && preg_match('/^\d{4}-\d{2}$/', $periode) === 1)
            ? $periode
            : now()->format('Y-m');

        [$targetYear, $targetMonth] = array_map('intval', explode('-', $targetPeriode));
        $periodeDate = Carbon::createFromDate($targetYear, $targetMonth, 1);

        // Cek unit yang sudah memiliki tagihan pada periode target (pencegahan duplikasi TC_028)
        $billedUnitIds = Tagihan::query()
            ->where('priode', $targetPeriode)
            ->pluck('unit_id')
            ->all();
        $existingBillsCount = count($billedUnitIds);

        // Langkah 1: Ambil seluruh bacaan meteran 'valid' pada periode target yang belum ditagihkan
        $bacaans = BacaanMeter::query()
            ->where('bulan', $targetMonth)
            ->where('tahun', $targetYear)
            ->where('status_verifikasi', 'valid')
            ->when(! empty($billedUnitIds), fn ($q) => $q->whereNotIn('unit_id', $billedUnitIds))
            ->orderBy('id')
            ->get()
            ->unique('unit_id')
            ->values();

        if ($bacaans->isEmpty() && $existingBillsCount > 0) {
            $suratList = $this->getDaftarSuratOtomatis();

            return [
                'periode' => $targetPeriode,
                'already_processed' => true,
                'existing_bills_count' => $existingBillsCount,
                'processed_count' => 0,
                'new_bills_count' => 0,
                'nota_issued_count' => $existingBillsCount,
                'surat_generated_count' => $suratList->count(),
            ];
        }

        // Langkah 2: Susun seluruh baris tagihan dengan rumus tarif progresif + biaya beban lalu bulk insert per chunk
        $now = now();
        $tglTerbit = $periodeDate->copy()->startOfMonth()->toDateString();
        $tglJatuhTempo = $periodeDate->copy()->day(20)->toDateString();
        $rowsToInsert = [];

        $tiers = $this->loadTarifTiers();

        foreach ($bacaans as $bacaan) {
            $volume = $bacaan->pemakaian();
            $kalkulasi = $this->hitungTagihanProgresif($volume, $tiers);

            $rowsToInsert[] = [
                'unit_id' => $bacaan->unit_id,
                'bacaan_meter_id' => $bacaan->id,
                'tarif_id' => $kalkulasi['tarif_utama_id'],
                'priode' => $targetPeriode,
                'volume_pemakaian' => $kalkulasi['volume_total'],
                'denda' => 0,
                'biaya_admin' => $kalkulasi['biaya_admin'],
                'jumlah_tunggakan' => 0,
                'total_tagihan' => $kalkulasi['total_tagihan'],
                'status_bayar' => 'belum_lunas',
                'tgl_terbit' => $tglTerbit,
                'tgl_jatuh_tempo' => $tglJatuhTempo,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $tagihanBaru = count($rowsToInsert);

        if ($tagihanBaru > 0) {
            DB::transaction(function () use ($rowsToInsert) {
                foreach (array_chunk($rowsToInsert, 250) as $chunk) {
                    Tagihan::query()->insertOrIgnore($chunk);
                }
            });
        }

        // Langkah 3: Otomatis mendeteksi warga yang menunggak >= 4 bulan untuk dibuatkan surat peringatan
        $suratList = $this->getDaftarSuratOtomatis();
        $totalPeriodeCount = Tagihan::query()->where('priode', $targetPeriode)->count();

        return [
            'periode' => $targetPeriode,
            'already_processed' => false,
            'existing_bills_count' => $existingBillsCount,
            'processed_count' => $bacaans->count(),
            'new_bills_count' => $tagihanBaru,
            'nota_issued_count' => $totalPeriodeCount,
            'surat_generated_count' => $suratList->count(),
        ];
    }

    /**
     * Ambil daftar ID bacaan meteran valid pada periode target yang belum memiliki tagihan.
     *
     * @return array{
     *     periode: string,
     *     existing_bills_count: int,
     *     pending_bacaan_ids: array<int, int>
     * }
     */
    public function getPendingBacaanIdsForPeriode(?string $periode = null): array
    {
        $targetPeriode = ($periode !== null && preg_match('/^\d{4}-\d{2}$/', $periode) === 1)
            ? $periode
            : now()->format('Y-m');

        [$targetYear, $targetMonth] = array_map('intval', explode('-', $targetPeriode));

        $billedUnitIds = Tagihan::query()
            ->where('priode', $targetPeriode)
            ->pluck('unit_id')
            ->all();

        $pendingBacaanIds = BacaanMeter::query()
            ->where('bulan', $targetMonth)
            ->where('tahun', $targetYear)
            ->where('status_verifikasi', 'valid')
            ->when(! empty($billedUnitIds), fn ($q) => $q->whereNotIn('unit_id', $billedUnitIds))
            ->orderBy('id')
            ->get(['id', 'unit_id'])
            ->unique('unit_id')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();

        return [
            'periode' => $targetPeriode,
            'existing_bills_count' => count($billedUnitIds),
            'pending_bacaan_ids' => $pendingBacaanIds,
        ];
    }

    /**
     * Memproses satu chunk ID bacaan meteran menjadi tagihan secara idempoten (untuk Laravel Queue Batch).
     *
     * @param  array<int, int>  $bacaanIds
     */
    public function processBacaanChunk(string $periode, array $bacaanIds): int
    {
        if (empty($bacaanIds) || preg_match('/^\d{4}-\d{2}$/', $periode) !== 1) {
            return 0;
        }

        [$targetYear, $targetMonth] = array_map('intval', explode('-', $periode));
        $periodeDate = Carbon::createFromDate($targetYear, $targetMonth, 1);

        $bacaans = BacaanMeter::query()
            ->whereIn('id', $bacaanIds)
            ->where('status_verifikasi', 'valid')
            ->orderBy('id')
            ->get()
            ->unique('unit_id')
            ->values();

        if ($bacaans->isEmpty()) {
            return 0;
        }

        $unitIds = $bacaans->pluck('unit_id')->all();
        $alreadyBilledUnitIds = Tagihan::query()
            ->where('priode', $periode)
            ->whereIn('unit_id', $unitIds)
            ->pluck('unit_id')
            ->all();

        $now = now();
        $tglTerbit = $periodeDate->copy()->startOfMonth()->toDateString();
        $tglJatuhTempo = $periodeDate->copy()->day(20)->toDateString();
        $tiers = $this->loadTarifTiers();
        $rowsToInsert = [];

        foreach ($bacaans as $bacaan) {
            if (in_array($bacaan->unit_id, $alreadyBilledUnitIds, true)) {
                continue;
            }

            $volume = $bacaan->pemakaian();
            $kalkulasi = $this->hitungTagihanProgresif($volume, $tiers);

            $rowsToInsert[] = [
                'unit_id' => $bacaan->unit_id,
                'bacaan_meter_id' => $bacaan->id,
                'tarif_id' => $kalkulasi['tarif_utama_id'],
                'priode' => $periode,
                'volume_pemakaian' => $kalkulasi['volume_total'],
                'denda' => 0,
                'biaya_admin' => $kalkulasi['biaya_admin'],
                'jumlah_tunggakan' => 0,
                'total_tagihan' => $kalkulasi['total_tagihan'],
                'status_bayar' => 'belum_lunas',
                'tgl_terbit' => $tglTerbit,
                'tgl_jatuh_tempo' => $tglJatuhTempo,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if (empty($rowsToInsert)) {
            return 0;
        }

        DB::transaction(function () use ($rowsToInsert): void {
            Tagihan::query()->insertOrIgnore($rowsToInsert);
        });

        return count($rowsToInsert);
    }

    /**
     * FUNGSI: Membuat tagihan untuk satu unit meteran tertentu.
     * PENJELASAN UNTUK SIDANG:
     * Digunakan saat ada data anomali (ter-flag) yang sudah selesai ditinjau dan divalidasi oleh Admin,
     * sehingga data tersebut bisa langsung diterbitkan tagihannya tanpa harus menunggu siklus batch baru.
     */
    public function generateSingleTagihan(BacaanMeter $bacaan, ?string $periode = null): ?Tagihan
    {
        $targetPeriode = ($periode !== null && preg_match('/^\d{4}-\d{2}$/', $periode) === 1)
            ? $periode
            : sprintf('%04d-%02d', (int) ($bacaan->tahun ?: now()->year), (int) ($bacaan->bulan ?: now()->month));

        [$targetYear, $targetMonth] = array_map('intval', explode('-', $targetPeriode));
        $periodeDate = Carbon::createFromDate($targetYear, $targetMonth, 1);

        // Cegah tagihan ganda untuk rumah yang sama di bulan yang sama
        $cekTagihan = Tagihan::where('unit_id', $bacaan->unit_id)->where('priode', $targetPeriode)->first();
        if ($cekTagihan) {
            // Catatan meter yang sama dikoreksi: perbarui tagihannya selama belum dibayar.
            if ((int) $cekTagihan->bacaan_meter_id === (int) $bacaan->id
                && $cekTagihan->status_bayar === 'belum_lunas'
                && (int) $cekTagihan->volume_pemakaian !== (int) $bacaan->pemakaian()
                && $cekTagihan->getTotalTerbayar() <= 0) {
                $ulang = $this->hitungTagihanProgresif($bacaan->pemakaian());
                $cekTagihan->update([
                    'tarif_id' => $ulang['tarif_utama_id'],
                    'volume_pemakaian' => $ulang['volume_total'],
                    'biaya_admin' => $ulang['biaya_admin'],
                    'total_tagihan' => $ulang['total_tagihan'],
                ]);
            }

            return $cekTagihan;
        }

        // Hitung pemakaian air: Stand Akhir Bulan Ini - Stand Awal Bulan Lalu
        $volume = $bacaan->pemakaian();

        // Hitung nominal menggunakan rumus tarif progresif bertingkat + biaya beban
        $kalkulasi = $this->hitungTagihanProgresif($volume);

        // Simpan data tagihan resmi ke database dengan status awal belum_lunas
        return Tagihan::createOrFirst([
            'unit_id' => $bacaan->unit_id,
            'priode' => $targetPeriode,
        ], [
            'bacaan_meter_id' => $bacaan->id,
            'tarif_id' => $kalkulasi['tarif_utama_id'],
            'volume_pemakaian' => $kalkulasi['volume_total'],
            'denda' => 0,
            'biaya_admin' => $kalkulasi['biaya_admin'],
            'jumlah_tunggakan' => 0,
            'total_tagihan' => $kalkulasi['total_tagihan'],
            'status_bayar' => 'belum_lunas',
            'tgl_terbit' => $periodeDate->copy()->startOfMonth()->toDateString(),
            'tgl_jatuh_tempo' => $periodeDate->copy()->day(20)->toDateString(),
        ]);
    }

    /**
     * Memperbarui angka meter (koreksi manual OCR oleh Admin) dan menghitung ulang nominal tagihan.
     */
    public function recalculateTagihanFromMeter(
        Tagihan $tagihan,
        int $angkaMeterBaru,
        ?int $angkaMeterLaluBaru = null,
        ?string $catatan = null
    ): Tagihan {
        $bacaan = $tagihan->bacaanMeter;

        if ($bacaan) {
            $angkaLalu = $angkaMeterLaluBaru ?? (int) $bacaan->angka_meter_bulanlalu;
            $bacaan->angka_meter_bulanlalu = $angkaLalu;
            $bacaan->angka_meter = $angkaMeterBaru;
            $bacaan->is_ocr_corrected = true;
            $bacaan->status_verifikasi = 'valid';
            if ($catatan !== null && trim($catatan) !== '') {
                $bacaan->catatan_anomali = 'Dikoreksi Admin: '.trim($catatan);
            }
            $bacaan->save();
        } else {
            $angkaLalu = $angkaMeterLaluBaru ?? 0;
        }

        $volume = $bacaan ? $bacaan->pemakaian() : max(0, $angkaMeterBaru - $angkaLalu);
        $kalkulasi = $this->hitungTagihanProgresif($volume);

        $tagihan->tarif_id = $kalkulasi['tarif_utama_id'];
        $tagihan->volume_pemakaian = $kalkulasi['volume_total'];
        $tagihan->biaya_admin = $kalkulasi['biaya_admin'];
        $tagihan->total_tagihan = $kalkulasi['total_tagihan'];

        // Sesuaikan status bila tagihan sudah pernah dicicil
        $terbayar = $tagihan->getTotalTerbayar();
        if ($terbayar > 0) {
            $denda = $tagihan->getDendaEfektif();
            $lunas = $terbayar >= (float) $tagihan->total_tagihan + $denda;
            $tagihan->status_bayar = $lunas ? 'lunas' : 'sebagian';
            if ($lunas) {
                $tagihan->denda = $denda;
            }
        }

        $tagihan->save();

        return $tagihan;
    }

    // ========================================================================
    // BAGIAN 2: KALKULASI TARIF PROGRESIF (Permendagri No. 71 Tahun 2016)
    // ========================================================================

    /**
     * Tier fallback apabila tabel tarif_airs kosong atau belum memiliki blok terbuka (batas_atas null).
     *
     * @var array<int, array{blok: string, batas_bawah: int, batas_atas: int|null, tarif_per_m3: float}>
     */
    private const DEFAULT_TARIF_TIERS = [
        ['blok' => '0 - 10 m³', 'batas_bawah' => 0, 'batas_atas' => 10, 'tarif_per_m3' => 5000.0],
        ['blok' => '11 - 20 m³', 'batas_bawah' => 11, 'batas_atas' => 20, 'tarif_per_m3' => 6000.0],
        ['blok' => '> 20 m³', 'batas_bawah' => 21, 'batas_atas' => null, 'tarif_per_m3' => 7000.0],
    ];

    /**
     * Menghitung total biaya air berdasarkan tarif progresif dinamis dari tabel tarif_airs + biaya beban.
     *
     * @param  Collection<int, TarifAir>|null  $tiers
     * @return array{
     *     volume_total: int,
     *     harga_air: float,
     *     biaya_admin: float,
     *     total_tagihan: float,
     *     tarif_utama_id: int,
     *     rincian_blok: array<int, array{blok: string, volume: int, tarif_per_m3: float, subtotal: float}>
     * }
     */
    public function hitungTagihanProgresif(int|float $volumePemakaian, ?Collection $tiers = null): array
    {
        $volume = max(0, (int) round($volumePemakaian));
        $activeTiers = $tiers ?? $this->loadTarifTiers();

        $normalizedTiers = $activeTiers
            ->map(function (TarifAir $tier): array {
                return [
                    'blok' => (string) $tier->blok_konsumsi,
                    'batas_bawah' => (int) $tier->batas_bawah,
                    'batas_atas' => $tier->batas_atas !== null ? (int) $tier->batas_atas : null,
                    'tarif_per_m3' => (float) $tier->tarif_per_m3,
                ];
            })
            ->values()
            ->all();

        $coveredUpTo = 0;
        $hasOpenEndedTier = false;
        $rincianBlok = [];
        $hargaAir = 0.0;

        if ($normalizedTiers !== []) {
            $primaryResult = $this->accumulateTierBreakdown($volume, $coveredUpTo, $normalizedTiers);
            $rincianBlok = $primaryResult['rincian_blok'];
            $hargaAir += $primaryResult['harga_air'];
            $hasOpenEndedTier = $primaryResult['has_open_ended'];
        }

        if (! $hasOpenEndedTier) {
            $fallbackResult = $this->accumulateTierBreakdown($volume, $coveredUpTo, self::DEFAULT_TARIF_TIERS, true);
            $rincianBlok = array_merge($rincianBlok, $fallbackResult['rincian_blok']);
            $hargaAir += $fallbackResult['harga_air'];
        }

        $biayaAdmin = (float) self::BIAYA_BEBAN_ADMIN;
        $totalTagihan = $hargaAir + $biayaAdmin;

        return [
            'volume_total' => $volume,
            'harga_air' => $hargaAir,
            'biaya_admin' => $biayaAdmin,
            'total_tagihan' => $totalTagihan,
            'tarif_utama_id' => $activeTiers->first()?->id,
            'rincian_blok' => $rincianBlok,
        ];
    }

    /**
     * Memuat seluruh tier tarif progresif terurut dari batas bawah terkecil.
     *
     * @return Collection<int, TarifAir>
     */
    private function loadTarifTiers(): Collection
    {
        return TarifAir::query()
            ->orderBy('batas_bawah')
            ->orderBy('id')
            ->get();
    }

    /**
     * Menghitung volume dan subtotal per blok secara bertingkat dari daftar tier terurut.
     *
     * @param  array<int, array{blok: string, batas_bawah: int, batas_atas: int|null, tarif_per_m3: float}>  $tiers
     * @return array{
     *     rincian_blok: array<int, array{blok: string, volume: int, tarif_per_m3: float, subtotal: float}>,
     *     harga_air: float,
     *     has_open_ended: bool
     * }
     */
    private function accumulateTierBreakdown(int $volume, int &$coveredUpTo, array $tiers, bool $skipCoveredFiniteTiers = false): array
    {
        $rincianBlok = [];
        $hargaAir = 0.0;
        $hasOpenEnded = false;

        foreach ($tiers as $tier) {
            $batasAtas = $tier['batas_atas'];
            if ($skipCoveredFiniteTiers && $batasAtas !== null && $batasAtas <= $coveredUpTo) {
                continue;
            }

            if ($batasAtas === null) {
                $tierVolume = max(0, $volume - $coveredUpTo);
                $coveredUpTo = max($coveredUpTo, $volume);
                $hasOpenEnded = true;
            } else {
                $effectiveUpper = max($coveredUpTo, $batasAtas);
                $tierVolume = max(0, min($volume, $effectiveUpper) - $coveredUpTo);
                $coveredUpTo = $effectiveUpper;
            }

            $rate = (float) $tier['tarif_per_m3'];
            $subtotal = $tierVolume * $rate;
            $hargaAir += $subtotal;

            $rincianBlok[] = [
                'blok' => $tier['blok'],
                'volume' => $tierVolume,
                'tarif_per_m3' => $rate,
                'subtotal' => $subtotal,
            ];
        }

        return [
            'rincian_blok' => $rincianBlok,
            'harga_air' => $hargaAir,
            'has_open_ended' => $hasOpenEnded,
        ];
    }

    // ========================================================================
    // BAGIAN 3: OTOMASI SURAT PENYAMPAIAN TUNGGAKAN (≥ 4 BULAN)
    // ========================================================================

    /**
     * FUNGSI: Mendeteksi seluruh unit rumah yang memiliki tunggakan air minimal 4 bulan.
     * PENJELASAN UNTUK SIDANG:
     * Sebagai pengganti WhatsApp Gateway, pengelola (PT. Arista Jaya) menggunakan Surat Penyampaian resmi.
     * Fungsi ini otomatis mencari data warga yang belum lunas, dan jika jumlah bulannya >= 4,
     * otomatis dibuatkan draf surat beserta kalkulasi dendanya.
     */
    public function getDaftarSuratOtomatis(): Collection
    {
        return Tagihan::with(['unit.blok', 'pembayarans'])
            ->where('status_bayar', '!=', 'lunas')
            ->orderBy('priode', 'asc')
            ->get()
            ->groupBy('unit_id')
            ->filter(fn ($tagihans) => $tagihans->first()?->unit !== null && $tagihans->count() >= self::MIN_BULAN_TUNGGAKAN)
            ->map(fn ($tagihans) => $this->buildSuratPayload($tagihans->first()->unit, $tagihans))
            ->sortByDesc('jumlah_bulan')
            ->values();
    }

    /**
     * FUNGSI: Mengambil rincian data surat tunggakan untuk satu unit rumah yang akan dicetak.
     */
    public function getSuratUntukUnit(int $unitId): ?array
    {
        $unit = UnitHunian::with('blok')->find($unitId);
        $tagihans = Tagihan::with('pembayarans')->where('unit_id', $unitId)->where('status_bayar', '!=', 'lunas')->orderBy('priode', 'asc')->get();

        return ($unit && $tagihans->count() >= self::MIN_BULAN_TUNGGAKAN)
            ? $this->buildSuratPayload($unit, $tagihans)
            : null;
    }

    /**
     * FUNGSI: Rekapitulasi jumlah surat tunggakan yang otomatis terbit setelah proses batch selesai.
     */
    public function generateSuratForArrears(): array
    {
        $daftar = $this->getDaftarSuratOtomatis();

        return [
            'generated_count' => $daftar->count(),
            'unit_numbers' => $daftar->pluck('nomor_rumah')->all(),
        ];
    }

    /**
     * FUNGSI BANTU: Menyusun struktur data resmi Surat Penyampaian PT. Arista Jaya.
     * Menghitung total pokok tunggakan + denda keterlambatan (Rp 10.000 per tagihan yang menunggak >= 2 bulan).
     */
    private function buildSuratPayload(UnitHunian $unit, Collection $tagihans): array
    {
        $now = now();
        $jumlahBulan = $tagihans->count();
        $totalPokok = (float) $tagihans->sum('total_tagihan');

        // Denda dihitung berdasarkan aturan keterlambatan >= 2 bulan (Rp 10.000 per tagihan yang kena denda)
        $bulanDenda = $tagihans->filter(fn (Tagihan $t): bool => $t->getDendaEfektif($now) > 0)->count();
        $totalDenda = (float) $tagihans->sum(fn (Tagihan $t): float => $t->getDendaEfektif($now));
        $totalTerbayar = (float) $tagihans->sum(fn (Tagihan $t): float => $t->getTotalTerbayar());
        $grandTotal = (float) $tagihans->sum(fn (Tagihan $t): float => $t->getSisaKewajiban($now));

        // Penomoran resmi surat developer: No. [ID]/J-DEV/GS/[Romawi Bulan]/[Tahun]
        $romawi = ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'][$now->month - 1] ?? 'XI';
        $nomorSurat = 'No. '.(490 + (int) $unit->id)."/J-DEV/GS/{$romawi}/{$now->year}";

        $firstPriode = (string) ($tagihans->first()->priode ?? '');
        $lastPriode = (string) ($tagihans->last()->priode ?? '');
        $periodeAwal = (preg_match('/^\d{4}-\d{2}$/', $firstPriode) === 1
            ? Carbon::createFromFormat('!Y-m', $firstPriode)
            : $now->copy()
        )->translatedFormat('F');
        $periodeAkhir = (preg_match('/^\d{4}-\d{2}$/', $lastPriode) === 1
            ? Carbon::createFromFormat('!Y-m', $lastPriode)
            : $now->copy()
        )->translatedFormat('F Y');

        return [
            'unit_id' => $unit->id,
            'nomor_rumah' => $unit->nomor_rumah,
            'nama_blok' => $unit->blok->nama_blok ?? 'Blok A',
            'nama_pemilik' => strtoupper($unit->nama_pemilik),
            'nomor_surat' => $nomorSurat,
            'jumlah_bulan' => $jumlahBulan,
            'periode_awal' => $periodeAwal,
            'periode_akhir' => $periodeAkhir,
            'periode_rentang' => "{$periodeAwal} s/d {$periodeAkhir}",
            'total_pemakaian' => $totalPokok,
            'jumlah_bulan_denda' => $bulanDenda,
            'denda_per_bulan' => self::DENDA_PER_BULAN,
            'total_denda' => $totalDenda,
            'total_terbayar' => $totalTerbayar,
            'grand_total' => $grandTotal,
            'batas_pembayaran' => $now->copy()->endOfMonth()->translatedFormat('d F Y'),
            'tanggal_surat' => $now->translatedFormat('d F Y'),
            'rincian_tagihan' => $tagihans,
        ];
    }
}
