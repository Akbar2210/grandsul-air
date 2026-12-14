<?php

namespace Database\Seeders;

use App\Models\BacaanMeter;
use App\Models\BlokHunian;
use App\Models\Pembayaran;
use App\Models\Tagihan;
use App\Models\TarifAir;
use App\Models\UnitHunian;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

class PembayaranTestSeeder extends Seeder
{
    /**
     * Memulihkan / mereset HANYA data uji pembayaran TC_037 (B-76), TC_038 (C-77),
     * dan TC_039 (D-78) periode 2026-11 (Rp 35.000, status belum_lunas)
     * tanpa mengubah atau mengganggu data unit/objek lainnya.
     */
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('PembayaranTestSeeder hanya boleh dijalankan pada environment lokal/testing.');
        }

        $petugasId = User::query()->where('email', 'petugas1@grandsul.web.id')->value('id')
            ?? User::query()->value('id');
        $tarifId = TarifAir::query()->orderBy('id')->value('id') ?? 1;

        $targets = [
            ['blok' => 'Blok B', 'no' => 'B-76', 'nama' => 'Warga B 76', 'wa' => '081277000013'],
            ['blok' => 'Blok C', 'no' => 'C-77', 'nama' => 'Warga C 77', 'wa' => '081277000014'],
            ['blok' => 'Blok D', 'no' => 'D-78', 'nama' => 'Warga D 78', 'wa' => '081277000015'],
        ];

        foreach ($targets as $idx => $item) {
            $blok = BlokHunian::query()->firstOrCreate(
                ['nama_blok' => $item['blok']],
                ['keterangan_wilayah' => "Perumahan Grand Sulawesi Parepare - {$item['blok']}"]
            );

            $unit = UnitHunian::query()->firstOrCreate(
                ['nomor_rumah' => $item['no']],
                [
                    'blok_id' => $blok->id,
                    'nama_pemilik' => $item['nama'],
                    'nomor_wa' => $item['wa'],
                    'status_huni' => 'Dihuni',
                    'radius_toleransi' => 50,
                ]
            );

            $bacaan = BacaanMeter::query()->firstOrCreate(
                ['unit_id' => $unit->id, 'bulan' => 11, 'tahun' => 2026],
                [
                    'user_id' => $petugasId,
                    'foto_meter' => 'meter-photos/sample-meter-a12.jpg',
                    'angka_meter_bulanlalu' => 1530 + ($idx * 10),
                    'angka_meter' => 1545 + ($idx * 10),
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
                    'tarif_id' => $tarifId,
                    'volume_pemakaian' => 15,
                    'denda' => 0,
                    'biaya_admin' => 0,
                    'jumlah_tunggakan' => 0,
                    'total_tagihan' => 35000.00,
                    'status_bayar' => 'belum_lunas',
                    'tgl_terbit' => '2026-11-01',
                    'tgl_jatuh_tempo' => '2026-11-20',
                ]
            );

            Pembayaran::query()->where('tagihan_id', $tagihan->id)->delete();
        }

        if ($this->command !== null) {
            $this->command->info('PembayaranTestSeeder selesai: Unit B-76, C-77, dan D-78 (Nov 2026, Rp 35.000) dipulihkan ke Belum Lunas tanpa mengubah data lain.');
        }
    }
}
