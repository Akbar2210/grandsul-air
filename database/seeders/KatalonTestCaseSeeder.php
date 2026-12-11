<?php

namespace Database\Seeders;

use App\Models\BacaanMeter;
use App\Models\BlokHunian;
use App\Models\DigitalSignature;
use App\Models\Notifikasi;
use App\Models\Pembayaran;
use App\Models\Tagihan;
use App\Models\TarifAir;
use App\Models\UnitHunian;
use App\Models\User;
use App\Services\CyberSecurity\RsaSignatureService;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Spatie\Permission\Models\Role;

class KatalonTestCaseSeeder extends Seeder
{
    /**
     * Mengisi seluruh data uji lokal yang selaras dengan 61 Test Case Katalon (TC_001 s.d. TC_061)
     * dan Lampiran C SRS (DU-001 s.d. DU-048).
     *
     * Aman terhadap hosting: menolak dijalankan pada environment 'production'.
     */
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('KatalonTestCaseSeeder hanya boleh dijalankan pada environment lokal/testing, bukan production.');
        }

        $now = Carbon::now();
        $currentMonth = $now->month;
        $currentYear = $now->year;
        $prevMonthDate = $now->copy()->subMonth();

        // 1. Role & Akun Uji (TC_001 - TC_006, TC_045, TC_050 - TC_054)
        $adminRole = Role::firstOrCreate(['name' => 'admin']);
        $petugasRole = Role::firstOrCreate(['name' => 'petugas']);

        $admin = User::query()->updateOrCreate(
            ['email' => 'admin@grandsul.web.id'],
            [
                'name' => 'Admin Pengelola Air',
                'password' => Hash::make('password123'),
                'is_active' => true,
            ]
        );
        $admin->syncRoles([$adminRole]);

        $petugas1 = User::query()->updateOrCreate(
            ['email' => 'petugas1@grandsul.web.id'],
            [
                'name' => 'Hendra (Petugas Lapangan)',
                'password' => Hash::make('password123'),
                'is_active' => true,
            ]
        );
        $petugas1->syncRoles([$petugasRole]);

        $petugas2 = User::query()->updateOrCreate(
            ['email' => 'petugas2@grandsul.web.id'],
            [
                'name' => 'Petugas 2 (Uji Kosong)',
                'password' => Hash::make('password123'),
                'is_active' => true,
            ]
        );
        $petugas2->syncRoles([$petugasRole]);

        // 2. Blok Hunian A-F & Tarif Progresif Dasar (TC_013, TC_014, TC_026)
        $bloks = [];
        foreach (['A', 'B', 'C', 'D', 'E', 'F'] as $letter) {
            $bloks[$letter] = BlokHunian::query()->firstOrCreate(
                ['nama_blok' => 'Blok '.$letter],
                ['keterangan_wilayah' => 'Perumahan Grand Sulawesi Parepare - Blok '.$letter]
            );
        }

        $tarif1 = TarifAir::query()->firstOrCreate(
            ['blok_konsumsi' => '0 - 10 m³'],
            ['batas_bawah' => 0, 'batas_atas' => 10, 'tarif_per_m3' => 2000]
        );
        TarifAir::query()->firstOrCreate(
            ['blok_konsumsi' => '11 - 20 m³'],
            ['batas_bawah' => 11, 'batas_atas' => 20, 'tarif_per_m3' => 3000]
        );
        TarifAir::query()->firstOrCreate(
            ['blok_konsumsi' => '> 20 m³'],
            ['batas_bawah' => 21, 'batas_atas' => null, 'tarif_per_m3' => 5000]
        );

        // 3. Jalankan seeder modul spesifik dalam urutan aman (tidak saling menimpa)
        $this->call([
            SuratTunggakanTestSeeder::class,
            LaporanBulananTestSeeder::class,
            PetugasRiwayatTestSeeder::class,
            NotifikasiTestSeeder::class,
            AuditLogTestSeeder::class,
        ]);

        // 4. Pastikan Unit D-14 memiliki 5 bulan tunggakan (Jul-Nov 2026) sesuai DU-040 SRS
        $unitD14 = UnitHunian::query()->where('nomor_rumah', 'D-14')->first();
        if ($unitD14) {
            $bacaanJul = BacaanMeter::query()->updateOrCreate(
                ['unit_id' => $unitD14->id, 'bulan' => 7, 'tahun' => 2026],
                [
                    'user_id' => $petugas1->id,
                    'foto_meter' => 'meter-photos/sample-meter-tunggakan.jpg',
                    'angka_meter_bulanlalu' => 4085,
                    'angka_meter' => 4100,
                    'status_verifikasi' => 'valid',
                    'gps_unverified' => false,
                    'confidence_score' => 98.5,
                    'is_ocr_corrected' => false,
                ]
            );

            Tagihan::query()->updateOrCreate(
                ['unit_id' => $unitD14->id, 'priode' => '2026-07'],
                [
                    'bacaan_meter_id' => $bacaanJul->id,
                    'tarif_id' => $tarif1->id,
                    'volume_pemakaian' => 15,
                    'denda' => 10000.00,
                    'biaya_admin' => 11000.00,
                    'jumlah_tunggakan' => 0,
                    'total_tagihan' => 46000.00,
                    'status_bayar' => 'belum_lunas',
                    'tgl_terbit' => '2026-07-01',
                    'tgl_jatuh_tempo' => '2026-07-20',
                ]
            );
        }

        // 5. Data Uji Pindai OCR/GPS (TC_015 - TC_019) & Tinjau Data Ter-flag (TC_020 - TC_025)
        $this->seedOcrDanAnomaliUnits($bloks, $petugas1, $currentMonth, $currentYear, $prevMonthDate);

        // 6. Data Uji Cetak Nota Kriptografis (TC_029 - TC_032), Verifikasi QR (TC_033 - TC_036), & Pembayaran (TC_037 - TC_039)
        $notaSummary = $this->seedNotaDanPembayaranUnits($bloks, $petugas1, $tarif1, $now);

        // 7. Pastikan petugas2@grandsul.web.id memiliki tepat 0 notifikasi (TC_051 Empty State)
        Notifikasi::query()->where('user_id', $petugas2->id)->delete();

        // 8. Pastikan Unit A-05 pada 2026-10 memiliki nominal persis Rp43.000 (14 m³) untuk TC_026 & tetap 2 bulan tunggakan (TC_041/043)
        $unitA05 = UnitHunian::query()->where('nomor_rumah', 'A-05')->first();
        if ($unitA05) {
            Tagihan::query()->updateOrCreate(
                ['unit_id' => $unitA05->id, 'priode' => '2026-10'],
                [
                    'tarif_id' => $tarif1->id,
                    'volume_pemakaian' => 14,
                    'denda' => 0,
                    'biaya_admin' => 11000.00,
                    'jumlah_tunggakan' => 0,
                    'total_tagihan' => 43000.00,
                    'status_bayar' => 'belum_lunas',
                    'tgl_terbit' => '2026-10-01',
                    'tgl_jatuh_tempo' => '2026-10-20',
                ]
            );
        }

        if ($this->command !== null) {
            $this->command->info('KatalonTestCaseSeeder selesai: seluruh data uji lokal TC_001 s.d. TC_061 siap digunakan.');
            $this->command->info('  - Login Admin   : admin@grandsul.web.id / password123');
            $this->command->info('  - Login Petugas : petugas1@grandsul.web.id / password123 (Hendra)');
            $this->command->info('  - Empty Notif   : petugas2@grandsul.web.id / password123 (0 notifikasi)');
            $this->command->info("  - Nota Sah QR   : Unit E-73 (Tagihan ID #{$notaSummary['e73_id']}) -> {$notaSummary['e73_qr_url']}");
            $this->command->info("  - Nota Tamper   : Unit E-99 (Tagihan ID #{$notaSummary['e99_id']}) -> {$notaSummary['e99_qr_url']}");
            $this->command->info('  - Pembayaran    : B-76 (Tunai), C-77 (Transfer), D-78 (Sebagian), A-75 (Belum Lunas), F-74 (Sebagian)');
        }
    }

    /**
     * @param  array<string, BlokHunian>  $bloks
     */
    private function seedOcrDanAnomaliUnits(
        array $bloks,
        User $petugas1,
        int $currentMonth,
        int $currentYear,
        Carbon $prevMonthDate
    ): void {
        // Unit A-12 (TC_020 & TC_023 — Lonjakan pemakaian 1700 -> 1780 / +80 m³)
        $unitA12 = UnitHunian::query()->updateOrCreate(
            ['nomor_rumah' => 'A-12'],
            [
                'blok_id' => $bloks['A']->id,
                'nama_pemilik' => 'Budi Santoso',
                'nomor_wa' => '081234567890',
                'status_huni' => 'Dihuni',
                'latitude' => -4.007468,
                'longitude' => 119.661131,
                'radius_toleransi' => 50,
            ]
        );
        BacaanMeter::query()->updateOrCreate(
            ['unit_id' => $unitA12->id, 'bulan' => $currentMonth, 'tahun' => $currentYear],
            [
                'user_id' => $petugas1->id,
                'foto_meter' => 'meter-photos/sample-meter-a12.jpg',
                'angka_meter_bulanlalu' => 1700,
                'angka_meter' => 1780,
                'latitude' => -4.007468,
                'longitude' => 119.661131,
                'status_verifikasi' => 'ter_flag',
                'gps_unverified' => false,
                'confidence_score' => 71.0,
                'is_ocr_corrected' => false,
                'catatan_anomali' => 'Pemakaian melonjak (>200% rata-rata)',
                'alasan_penolakan' => null,
            ]
        );

        // Unit B-07 (TC_016 & DU-021 — OCR confidence rendah 67%)
        $unitB07 = UnitHunian::query()->updateOrCreate(
            ['nomor_rumah' => 'B-07'],
            [
                'blok_id' => $bloks['B']->id,
                'nama_pemilik' => 'Siti Aminah',
                'nomor_wa' => '081398765432',
                'status_huni' => 'Dihuni',
                'latitude' => -4.007512,
                'longitude' => 119.661245,
                'radius_toleransi' => 50,
            ]
        );
        BacaanMeter::query()->updateOrCreate(
            ['unit_id' => $unitB07->id, 'bulan' => $currentMonth, 'tahun' => $currentYear],
            [
                'user_id' => $petugas1->id,
                'foto_meter' => 'meter-photos/sample-meter-a03.jpg',
                'angka_meter_bulanlalu' => 1713,
                'angka_meter' => 1820,
                'latitude' => -4.007512,
                'longitude' => 119.661245,
                'status_verifikasi' => 'ter_flag',
                'gps_unverified' => false,
                'confidence_score' => 67.0,
                'is_ocr_corrected' => false,
                'catatan_anomali' => 'Foto miring/redup, OCR confidence rendah (67%)',
                'alasan_penolakan' => null,
            ]
        );

        // Unit C-03 (TC_021 & TC_024 — Meter mundur 1726 -> 1700 / -26 m³)
        $unitC03 = UnitHunian::query()->updateOrCreate(
            ['nomor_rumah' => 'C-03'],
            [
                'blok_id' => $bloks['C']->id,
                'nama_pemilik' => 'Andi Rahman',
                'nomor_wa' => '082144556677',
                'status_huni' => 'Dihuni',
                'latitude' => -4.007580,
                'longitude' => 119.661310,
                'radius_toleransi' => 50,
            ]
        );
        BacaanMeter::query()->updateOrCreate(
            ['unit_id' => $unitC03->id, 'bulan' => $currentMonth, 'tahun' => $currentYear],
            [
                'user_id' => $petugas1->id,
                'foto_meter' => 'meter-photos/sample-meter-a12.jpg',
                'angka_meter_bulanlalu' => 1726,
                'angka_meter' => 1700,
                'latitude' => -4.007580,
                'longitude' => 119.661310,
                'status_verifikasi' => 'ter_flag',
                'gps_unverified' => false,
                'confidence_score' => 63.0,
                'is_ocr_corrected' => false,
                'catatan_anomali' => 'Angka lebih kecil dari bulan lalu (-26 m³)',
                'alasan_penolakan' => null,
            ]
        );

        // Unit E-02 (TC_022 & TC_025 — Pemakaian 0 m³ pada unit aktif)
        $unitE02 = UnitHunian::query()->updateOrCreate(
            ['nomor_rumah' => 'E-02'],
            [
                'blok_id' => $bloks['E']->id,
                'nama_pemilik' => 'Yusuf Hakim',
                'nomor_wa' => '081234567806',
                'status_huni' => 'Dihuni',
                'latitude' => -4.007620,
                'longitude' => 119.661420,
                'radius_toleransi' => 50,
            ]
        );
        BacaanMeter::query()->updateOrCreate(
            ['unit_id' => $unitE02->id, 'bulan' => $currentMonth, 'tahun' => $currentYear],
            [
                'user_id' => $petugas1->id,
                'foto_meter' => 'meter-photos/sample-meter-a03.jpg',
                'angka_meter_bulanlalu' => 1550,
                'angka_meter' => 1550,
                'latitude' => -4.007620,
                'longitude' => 119.661420,
                'status_verifikasi' => 'ter_flag',
                'gps_unverified' => false,
                'confidence_score' => 88.0,
                'is_ocr_corrected' => false,
                'catatan_anomali' => 'Pemakaian nol pada unit hunian aktif',
                'alasan_penolakan' => null,
            ]
        );

        // Unit C-09 (TC_017 — Siap uji fallback input manual, belum dicatat bulan berjalan)
        $unitC09 = UnitHunian::query()->updateOrCreate(
            ['nomor_rumah' => 'C-09'],
            [
                'blok_id' => $bloks['C']->id,
                'nama_pemilik' => 'Warga C 09',
                'nomor_wa' => '081234567809',
                'status_huni' => 'Dihuni',
                'latitude' => -4.007468,
                'longitude' => 119.661131,
                'radius_toleransi' => 50,
            ]
        );
        BacaanMeter::query()->updateOrCreate(
            ['unit_id' => $unitC09->id, 'bulan' => $prevMonthDate->month, 'tahun' => $prevMonthDate->year],
            [
                'user_id' => $petugas1->id,
                'foto_meter' => 'meter-photos/sample-meter-a12.jpg',
                'angka_meter_bulanlalu' => 1685,
                'angka_meter' => 1700,
                'status_verifikasi' => 'valid',
                'gps_unverified' => false,
                'confidence_score' => 96.0,
                'is_ocr_corrected' => false,
            ]
        );
        BacaanMeter::query()
            ->where('unit_id', $unitC09->id)
            ->where('bulan', $currentMonth)
            ->where('tahun', $currentYear)
            ->delete();

        // Unit F-06 (TC_018 — Koordinat terkunci radius 50m, siap uji penolakan GPS > 50m)
        $unitF06 = UnitHunian::query()->updateOrCreate(
            ['nomor_rumah' => 'F-06'],
            [
                'blok_id' => $bloks['F']->id,
                'nama_pemilik' => 'Syamsul Bahri',
                'nomor_wa' => '081234567807',
                'status_huni' => 'Dihuni',
                'latitude' => -4.007468,
                'longitude' => 119.661131,
                'radius_toleransi' => 50,
            ]
        );
        BacaanMeter::query()->updateOrCreate(
            ['unit_id' => $unitF06->id, 'bulan' => $prevMonthDate->month, 'tahun' => $prevMonthDate->year],
            [
                'user_id' => $petugas1->id,
                'foto_meter' => 'meter-photos/sample-meter-a12.jpg',
                'angka_meter_bulanlalu' => 1405,
                'angka_meter' => 1420,
                'status_verifikasi' => 'valid',
                'gps_unverified' => false,
                'confidence_score' => 95.0,
                'is_ocr_corrected' => false,
            ]
        );
        BacaanMeter::query()
            ->where('unit_id', $unitF06->id)
            ->where('bulan', $currentMonth)
            ->where('tahun', $currentYear)
            ->delete();
    }

    /**
     * @param  array<string, BlokHunian>  $bloks
     * @return array{e73_id: int, e73_qr_url: string, e99_id: int, e99_qr_url: string}
     */
    private function seedNotaDanPembayaranUnits(
        array $bloks,
        User $petugas1,
        TarifAir $tarif1,
        Carbon $now
    ): array {
        /** @var RsaSignatureService $rsaService */
        $rsaService = app(RsaSignatureService::class);
        $baseUrl = rtrim((string) config('app.url', 'http://localhost:8000'), '/');

        $specs = [
            ['blok' => 'E', 'no' => 'E-73', 'nama' => 'Warga E 73', 'status' => 'lunas', 'paid' => 35000.00, 'metode' => 'Tunai'],
            ['blok' => 'A', 'no' => 'A-75', 'nama' => 'Warga A 75', 'status' => 'belum_lunas', 'paid' => 0.0, 'metode' => null],
            ['blok' => 'F', 'no' => 'F-74', 'nama' => 'Warga F 74', 'status' => 'sebagian', 'paid' => 10000.00, 'metode' => 'Tunai'],
            ['blok' => 'B', 'no' => 'B-76', 'nama' => 'Warga B 76', 'status' => 'belum_lunas', 'paid' => 0.0, 'metode' => null],
            ['blok' => 'C', 'no' => 'C-77', 'nama' => 'Warga C 77', 'status' => 'belum_lunas', 'paid' => 0.0, 'metode' => null],
            ['blok' => 'D', 'no' => 'D-78', 'nama' => 'Warga D 78', 'status' => 'belum_lunas', 'paid' => 0.0, 'metode' => null],
        ];

        $e73Id = 0;
        $e73QrUrl = '';

        foreach ($specs as $idx => $spec) {
            $unit = UnitHunian::query()->updateOrCreate(
                ['nomor_rumah' => $spec['no']],
                [
                    'blok_id' => $bloks[$spec['blok']]->id,
                    'nama_pemilik' => $spec['nama'],
                    'nomor_wa' => '0812770000'.str_pad((string) ($idx + 10), 2, '0', STR_PAD_LEFT),
                    'status_huni' => 'Dihuni',
                    'radius_toleransi' => 50,
                ]
            );

            $bacaan = BacaanMeter::query()->updateOrCreate(
                ['unit_id' => $unit->id, 'bulan' => 11, 'tahun' => 2026],
                [
                    'user_id' => $petugas1->id,
                    'foto_meter' => 'meter-photos/sample-meter-a12.jpg',
                    'angka_meter_bulanlalu' => 1500 + ($idx * 10),
                    'angka_meter' => 1515 + ($idx * 10),
                    'status_verifikasi' => 'valid',
                    'gps_unverified' => false,
                    'confidence_score' => 98.0,
                    'is_ocr_corrected' => false,
                ]
            );

            $tagihan = Tagihan::query()->updateOrCreate(
                ['unit_id' => $unit->id, 'priode' => '2026-11'],
                [
                    'bacaan_meter_id' => $bacaan->id,
                    'tarif_id' => $tarif1->id,
                    'volume_pemakaian' => 15,
                    'denda' => 0,
                    'biaya_admin' => 0,
                    'jumlah_tunggakan' => 0,
                    'total_tagihan' => 35000.00,
                    'status_bayar' => $spec['status'],
                    'tgl_terbit' => '2026-11-01',
                    'tgl_jatuh_tempo' => '2026-11-20',
                ]
            );

            if ($spec['paid'] > 0) {
                Pembayaran::query()->updateOrCreate(
                    ['tagihan_id' => $tagihan->id],
                    [
                        'jumlah_bayar' => $spec['paid'],
                        'metode_bayar' => $spec['metode'] ?? 'Tunai',
                        'tgl_bayar' => $now->copy()->subDays(2),
                        'status_pembayaran' => 'Sukses',
                    ]
                );
            } else {
                Pembayaran::query()->where('tagihan_id', $tagihan->id)->delete();
            }

            if ($spec['no'] === 'E-73') {
                // Terbitkan ulang signature RSA bersih agar sesuai nominal Rp35.000
                DigitalSignature::query()->where('tagihan_id', $tagihan->id)->delete();
                $sig = $rsaService->issueTagihanSignature($tagihan->fresh(), $baseUrl);
                $e73Id = (int) $tagihan->id;
                $e73QrUrl = $sig['qr_payload'];
            }
        }

        // Unit E-99 (TC_035 — Skenario D manipulasi nominal langsung di DB setelah tanda tangan RSA terbit)
        $unitE99 = UnitHunian::query()->updateOrCreate(
            ['nomor_rumah' => 'E-99'],
            [
                'blok_id' => $bloks['E']->id,
                'nama_pemilik' => 'Warga Uji Manipulasi E-99',
                'nomor_wa' => '081299000099',
                'status_huni' => 'Dihuni',
                'radius_toleransi' => 50,
            ]
        );

        $tagihanE99 = Tagihan::query()->updateOrCreate(
            ['unit_id' => $unitE99->id, 'priode' => '2026-11'],
            [
                'bacaan_meter_id' => null,
                'tarif_id' => $tarif1->id,
                'volume_pemakaian' => 24,
                'denda' => 0,
                'biaya_admin' => 11000.00,
                'jumlah_tunggakan' => 0,
                'total_tagihan' => 81000.00,
                'status_bayar' => 'lunas',
                'tgl_terbit' => '2026-11-01',
                'tgl_jatuh_tempo' => '2026-11-20',
            ]
        );

        Pembayaran::query()->updateOrCreate(
            ['tagihan_id' => $tagihanE99->id],
            [
                'jumlah_bayar' => 81000.00,
                'metode_bayar' => 'Tunai',
                'tgl_bayar' => $now->copy()->subDay(),
                'status_pembayaran' => 'Sukses',
            ]
        );

        DigitalSignature::query()->where('tagihan_id', $tagihanE99->id)->delete();
        $sigE99 = $rsaService->issueTagihanSignature($tagihanE99->fresh(), $baseUrl);

        // Simulasikan manipulasi nominal di DB (81000 -> 20000) tanpa re-sign agar QR verifikasi terdeteksi MERAH
        DB::table('tagihans')
            ->where('id', $tagihanE99->id)
            ->update(['total_tagihan' => 20000.00]);

        return [
            'e73_id' => $e73Id,
            'e73_qr_url' => $e73QrUrl,
            'e99_id' => (int) $tagihanE99->id,
            'e99_qr_url' => $sigE99['qr_payload'],
        ];
    }
}
