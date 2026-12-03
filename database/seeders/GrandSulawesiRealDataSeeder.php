<?php

namespace Database\Seeders;

use App\Models\BlokHunian;
use App\Models\TarifAir;
use App\Models\UnitHunian;
use App\Models\User;
use App\Services\BatchProcessing\BatchTagihanService;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Spatie\Permission\Models\Role;

class GrandSulawesiRealDataSeeder extends Seeder
{
    /**
     * Daftar 13 blok resmi Perumahan Grand Sulawesi Parepare.
     *
     * @var array<int, array{nama_blok: string, keterangan_wilayah: string}>
     */
    private const REAL_BLOCKS = [
        ['nama_blok' => 'Blok A', 'keterangan_wilayah' => 'Perumahan Grand Sulawesi Parepare - Blok A'],
        ['nama_blok' => 'Blok B', 'keterangan_wilayah' => 'Perumahan Grand Sulawesi Parepare - Blok B'],
        ['nama_blok' => 'Blok C', 'keterangan_wilayah' => 'Perumahan Grand Sulawesi Parepare - Blok C'],
        ['nama_blok' => 'Blok D', 'keterangan_wilayah' => 'Perumahan Grand Sulawesi Parepare - Blok D'],
        ['nama_blok' => 'Blok E', 'keterangan_wilayah' => 'Perumahan Grand Sulawesi Parepare - Blok E'],
        ['nama_blok' => 'Blok F', 'keterangan_wilayah' => 'Perumahan Grand Sulawesi Parepare - Blok F'],
        ['nama_blok' => 'Blok G', 'keterangan_wilayah' => 'Perumahan Grand Sulawesi Parepare - Blok G'],
        ['nama_blok' => 'Blok H', 'keterangan_wilayah' => 'Perumahan Grand Sulawesi Parepare - Blok H'],
        ['nama_blok' => 'Blok I', 'keterangan_wilayah' => 'Perumahan Grand Sulawesi Parepare - Blok I'],
        ['nama_blok' => 'Blok J', 'keterangan_wilayah' => 'Perumahan Grand Sulawesi Parepare - Blok J'],
        ['nama_blok' => 'Blok K', 'keterangan_wilayah' => 'Perumahan Grand Sulawesi Parepare - Blok K'],
        ['nama_blok' => 'Blok L', 'keterangan_wilayah' => 'Perumahan Grand Sulawesi Parepare - Blok L'],
        ['nama_blok' => 'Ruko', 'keterangan_wilayah' => 'Area Ruko Perumahan Grand Sulawesi Parepare'],
    ];

    /**
     * Peta nama bulan Indonesia ke angka bulan (1-12).
     *
     * @var array<string, int>
     */
    private const BULAN_MAP = [
        'JANUARI' => 1,
        'FEBRUARI' => 2,
        'MARET' => 3,
        'APRIL' => 4,
        'MEI' => 5,
        'JUNI' => 6,
        'JULI' => 7,
        'AGUSTUS' => 8,
        'SEPTEMBER' => 9,
        'OKTOBER' => 10,
        'NOVEMBER' => 11,
        'DESEMBER' => 12,
    ];

    public function run(): void
    {
        $csvPath = database_path('data/grand_sulawesi_2026.csv');
        if (! is_file($csvPath)) {
            throw new RuntimeException("Dataset CSV tidak ditemukan di: {$csvPath}");
        }

        // 1. Pastikan role, akun minimum, dan tarif air tetap utuh (tidak dihapus)
        $petugasId = $this->ensureCoreMasterRecords();

        // 2. Parse dataset real 2026 dari CSV sebelum mengubah tabel operasional
        $parsed = $this->parseCsvDataset($csvPath);

        // 3. Bersihkan data dummy operasional, lalu masukkan data real secara transaksional
        DB::transaction(function () use ($parsed, $petugasId): void {
            $this->clearOperationalTables();

            $now = Carbon::now();
            $blokIdByName = [];

            foreach (self::REAL_BLOCKS as $blockDef) {
                $blok = BlokHunian::create([
                    'nama_blok' => $blockDef['nama_blok'],
                    'keterangan_wilayah' => $blockDef['keterangan_wilayah'],
                ]);
                $blokIdByName[$blok->nama_blok] = $blok->id;
            }

            // Urutkan unit secara rapi per blok dan nomor rumah
            $unitRows = [];
            foreach ($parsed['units'] as $unit) {
                $blokId = $blokIdByName[$unit['blok']] ?? null;
                if ($blokId === null) {
                    continue;
                }

                $unitRows[] = [
                    'blok_id' => $blokId,
                    'nomor_rumah' => $unit['nomor_rumah'],
                    'nama_pemilik' => $unit['nama_pemilik'],
                    'nomor_wa' => '-',
                    'status_huni' => 'Dihuni',
                    'latitude' => null,
                    'longitude' => null,
                    'radius_toleransi' => 50,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($unitRows, 300) as $chunk) {
                DB::table('unit_hunians')->insert($chunk);
            }

            /** @var array<string, int> $unitIdByNomor */
            $unitIdByNomor = UnitHunian::query()
                ->pluck('id', 'nomor_rumah')
                ->all();

            $bacaanRows = [];
            foreach ($parsed['readings'] as $reading) {
                $unitId = $unitIdByNomor[$reading['nomor_rumah']] ?? null;
                if ($unitId === null) {
                    continue;
                }

                $recordedAt = Carbon::create($reading['tahun'], $reading['bulan'], 20, 9, 0, 0);

                $bacaanRows[] = [
                    'unit_id' => $unitId,
                    'user_id' => $petugasId,
                    'foto_meter' => 'sample_meter.jpg',
                    'bulan' => $reading['bulan'],
                    'tahun' => $reading['tahun'],
                    'angka_meter_bulanlalu' => $reading['angka_meter_bulanlalu'],
                    'angka_meter' => $reading['angka_meter'],
                    'latitude' => null,
                    'longitude' => null,
                    'status_verifikasi' => 'valid',
                    'gps_unverified' => false,
                    'confidence_score' => 100.0,
                    'is_ocr_corrected' => false,
                    'catatan_anomali' => null,
                    'alasan_penolakan' => null,
                    'created_at' => $recordedAt,
                    'updated_at' => $recordedAt,
                ];
            }

            foreach (array_chunk($bacaanRows, 500) as $chunk) {
                DB::table('bacaan_meters')->insert($chunk);
            }
        });

        // 4. Terbitkan tagihan belum lunas resmi untuk periode November 2026 & Desember 2026
        //    menggunakan mesin BatchTagihanService (tarif progresif + biaya admin Rp 11.000)
        /** @var BatchTagihanService $batchTagihanService */
        $batchTagihanService = app(BatchTagihanService::class);
        $batchNov = $batchTagihanService->executeBatchBilling('2026-11');
        $batchDes = $batchTagihanService->executeBatchBilling('2026-12');

        if ($this->command !== null) {
            $this->command->info(sprintf(
                'GrandSulawesiRealDataSeeder selesai: %d blok, %d unit hunian real, %d riwayat bacaan meter 2026, %d tagihan Nov 2026 + %d tagihan Des 2026 (belum lunas).',
                count(self::REAL_BLOCKS),
                count($parsed['units']),
                count($parsed['readings']),
                $batchNov['new_bills_count'],
                $batchDes['new_bills_count']
            ));
        }
    }

    /**
     * Pertahankan akun, role, dan tarif yang sudah ada; buat default jika tabel masih kosong.
     */
    private function ensureCoreMasterRecords(): int
    {
        $adminRole = Role::firstOrCreate(['name' => 'admin']);
        $petugasRole = Role::firstOrCreate(['name' => 'petugas']);

        if (User::count() === 0) {
            $admin = User::create([
                'name' => 'Admin Pengelola Air',
                'email' => 'admin@grandsul.web.id',
                'password' => Hash::make('password123'),
                'is_active' => true,
            ]);
            $admin->syncRoles([$adminRole]);

            $petugas = User::create([
                'name' => 'Petugas Lapangan',
                'email' => 'petugas1@grandsul.web.id',
                'password' => Hash::make('password123'),
                'zona_penugasan' => 'Semua Blok',
                'is_active' => true,
            ]);
            $petugas->syncRoles([$petugasRole]);
        }

        if (TarifAir::count() === 0) {
            TarifAir::firstOrCreate(
                ['blok_konsumsi' => '0 - 10 m³'],
                ['batas_bawah' => 0, 'batas_atas' => 10, 'tarif_per_m3' => 2000]
            );
            TarifAir::firstOrCreate(
                ['blok_konsumsi' => '11 - 20 m³'],
                ['batas_bawah' => 11, 'batas_atas' => 20, 'tarif_per_m3' => 3000]
            );
            TarifAir::firstOrCreate(
                ['blok_konsumsi' => '> 20 m³'],
                ['batas_bawah' => 21, 'batas_atas' => null, 'tarif_per_m3' => 5000]
            );
        }

        $petugasUser = User::role('petugas')->orderBy('id')->first()
            ?? User::orderBy('id')->first();

        if ($petugasUser === null) {
            throw new RuntimeException('Tidak ada user yang tersedia untuk dikaitkan dengan riwayat bacaan meter.');
        }

        return (int) $petugasUser->id;
    }

    /**
     * Hapus data operasional dummy tanpa menyentuh users, roles, permissions, dan tarif_airs.
     */
    private function clearOperationalTables(): void
    {
        $tables = [
            'digital_signatures',
            'pembayarans',
            'tagihans',
            'notifikasis',
            'bacaan_meters',
            'unit_hunians',
            'blok_hunians',
        ];

        foreach ($tables as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->delete();
            }
        }
    }

    /**
     * Parse CSV multi-bulan 2026 menjadi daftar unit unik dan riwayat bacaan meter bersih.
     *
     * @return array{
     *     units: array<string, array{blok: string, nomor_rumah: string, nama_pemilik: string}>,
     *     readings: array<int, array{nomor_rumah: string, tahun: int, bulan: int, angka_meter_bulanlalu: int, angka_meter: int}>
     * }
     */
    private function parseCsvDataset(string $csvPath): array
    {
        $handle = fopen($csvPath, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Gagal membuka file CSV: {$csvPath}");
        }

        $currentTahun = null;
        $currentBulan = null;

        /** @var array<string, array{blok: string, nomor_rumah: string, nama_pemilik: string}> $units */
        $units = [];

        /** @var array<string, array{nomor_rumah: string, tahun: int, bulan: int, angka_meter_bulanlalu: int, angka_meter: int}> $readingMap */
        $readingMap = [];

        while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
            $cols = array_map(static fn (?string $v): string => trim((string) $v), array_pad($row, 6, ''));
            $joinedUpper = strtoupper(implode(' ', $cols));

            if (preg_match('/PERIODE\s+BULAN\s+([A-Z]+)\s+(\d{4})/', $joinedUpper, $periodMatch) === 1) {
                $bulanName = $periodMatch[1];
                if (isset(self::BULAN_MAP[$bulanName])) {
                    $currentBulan = self::BULAN_MAP[$bulanName];
                    $currentTahun = (int) $periodMatch[2];
                }

                continue;
            }

            $namaPemilik = $cols[1];
            $rawNomorRumah = $cols[2];

            if ($namaPemilik === '' || $rawNomorRumah === '') {
                continue;
            }

            $upperNama = strtoupper($namaPemilik);
            $upperNomor = strtoupper($rawNomorRumah);
            if ($upperNama === 'NAMA USER' || $upperNomor === 'NO.RUMAH') {
                continue;
            }

            $normalized = self::normalizeNomorRumah($rawNomorRumah);
            if ($normalized === null) {
                continue;
            }

            $nomorRumah = $normalized['nomor_rumah'];
            $units[$nomorRumah] = [
                'blok' => $normalized['blok'],
                'nomor_rumah' => $nomorRumah,
                'nama_pemilik' => $namaPemilik,
            ];

            if ($currentTahun === null || $currentBulan === null) {
                continue;
            }

            $rawPrev = $cols[3];
            $rawCurr = $cols[4];

            if ($rawCurr === '' || ! is_numeric($rawCurr)) {
                continue;
            }

            $angkaLalu = ($rawPrev !== '' && is_numeric($rawPrev))
                ? max(0, (int) round((float) $rawPrev))
                : 0;
            $angkaKini = max(0, (int) round((float) $rawCurr));

            // Khusus Desember 2026: hanya simpan unit yang benar-benar sudah tercatat (stand bertambah).
            // Unit yang belum dicatat (stand sama dengan November) dibiarkan terbuka agar Petugas bisa pindai live.
            if ($currentTahun === 2026 && $currentBulan === 12 && $angkaKini <= $angkaLalu) {
                continue;
            }

            $readingKey = "{$currentTahun}-{$currentBulan}-{$nomorRumah}";
            $readingMap[$readingKey] = [
                'nomor_rumah' => $nomorRumah,
                'tahun' => $currentTahun,
                'bulan' => $currentBulan,
                'angka_meter_bulanlalu' => $angkaLalu,
                'angka_meter' => $angkaKini,
            ];
        }

        fclose($handle);

        return [
            'units' => $units,
            'readings' => array_values($readingMap),
        ];
    }

    /**
     * Normalisasi format nomor rumah (misal "A. 53", "A.53", "A. 30 A", "RUKO 2") ke format seragam.
     *
     * @return array{blok: string, nomor_rumah: string}|null
     */
    public static function normalizeNomorRumah(string $raw): ?array
    {
        $clean = strtoupper(trim((string) preg_replace('/\s+/', ' ', $raw)));

        if (preg_match('/^RUKO[\s.\-]*(\d+)\s*([A-Z]?)$/', $clean, $matches) === 1) {
            return [
                'blok' => 'Ruko',
                'nomor_rumah' => 'RUKO-'.$matches[1].$matches[2],
            ];
        }

        if (preg_match('/^([A-Z])[\s.\-]*(\d+)\s*([A-Z]?)$/', $clean, $matches) === 1) {
            $letter = $matches[1];
            $numInt = (int) $matches[2];
            $numFormatted = $numInt < 10 ? sprintf('%02d', $numInt) : (string) $numInt;

            return [
                'blok' => 'Blok '.$letter,
                'nomor_rumah' => $letter.'-'.$numFormatted.$matches[3],
            ];
        }

        return null;
    }
}
