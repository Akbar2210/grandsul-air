<?php

namespace Database\Seeders;

use App\Models\BlokHunian;
use App\Models\DigitalSignature;
use App\Models\Pembayaran;
use App\Models\Tagihan;
use App\Models\TarifAir;
use App\Models\UnitHunian;
use App\Services\BatchProcessing\BatchTagihanService;
use App\Services\CyberSecurity\RsaSignatureService;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class TunggakanDemoSeeder extends Seeder
{
    /**
     * Menambahkan 2 data unit contoh yang memiliki tunggakan multi-bulan (>= 4 bulan)
     * tanpa menghapus data unit, bacaan meter, tagihan, atau pembayaran yang sudah ada.
     */
    public function run(): void
    {
        $this->ensureTarifExists();

        $blokD = BlokHunian::firstOrCreate(
            ['nama_blok' => 'Blok D'],
            ['keterangan_wilayah' => 'Perumahan Grand Sulawesi Parepare - Blok D']
        );

        $blokB = BlokHunian::firstOrCreate(
            ['nama_blok' => 'Blok B'],
            ['keterangan_wilayah' => 'Perumahan Grand Sulawesi Parepare - Blok B']
        );

        /** @var BatchTagihanService $batchService */
        $batchService = app(BatchTagihanService::class);
        $asOf = Carbon::now();

        $datasets = [
            [
                'blok_id' => $blokD->id,
                'nomor_rumah' => 'D-14',
                'nama_pemilik' => 'Hasanuddin',
                'nomor_wa' => '081234567805',
                // 4 bulan tunggakan (Agustus, September, Oktober, November 2026)
                'tagihan' => [
                    ['priode' => '2026-08', 'volume' => 15],
                    ['priode' => '2026-09', 'volume' => 18],
                    ['priode' => '2026-10', 'volume' => 14],
                    ['priode' => '2026-11', 'volume' => 20],
                ],
            ],
            [
                'blok_id' => $blokB->id,
                'nomor_rumah' => 'B-11',
                'nama_pemilik' => 'Rina Wulandari',
                'nomor_wa' => '081234567811',
                // 5 bulan tunggakan (Juli, Agustus, September, Oktober, November 2026)
                'tagihan' => [
                    ['priode' => '2026-07', 'volume' => 12],
                    ['priode' => '2026-08', 'volume' => 16],
                    ['priode' => '2026-09', 'volume' => 22],
                    ['priode' => '2026-10', 'volume' => 19],
                    ['priode' => '2026-11', 'volume' => 17],
                ],
            ],
        ];

        $createdCount = 0;

        foreach ($datasets as $item) {
            $unit = UnitHunian::firstOrCreate(
                ['nomor_rumah' => $item['nomor_rumah']],
                [
                    'blok_id' => $item['blok_id'],
                    'nama_pemilik' => $item['nama_pemilik'],
                    'nomor_wa' => $item['nomor_wa'],
                    'status_huni' => 'Dihuni',
                    'radius_toleransi' => 50,
                ]
            );

            foreach ($item['tagihan'] as $billData) {
                $priode = $billData['priode'];
                $volume = (int) $billData['volume'];
                $periodeDate = Carbon::createFromFormat('Y-m', $priode);
                $kalkulasi = $batchService->hitungTagihanProgresif($volume);
                $denda = Tagihan::hitungDendaUntukPeriode($priode, $asOf);

                $tagihan = Tagihan::firstOrCreate(
                    [
                        'unit_id' => $unit->id,
                        'priode' => $priode,
                    ],
                    [
                        'bacaan_meter_id' => null,
                        'tarif_id' => $kalkulasi['tarif_utama_id'],
                        'volume_pemakaian' => $volume,
                        'denda' => $denda,
                        'biaya_admin' => $kalkulasi['biaya_admin'],
                        'jumlah_tunggakan' => 0,
                        'total_tagihan' => $kalkulasi['total_tagihan'],
                        'status_bayar' => 'belum_lunas',
                        'tgl_terbit' => $periodeDate->copy()->startOfMonth()->toDateString(),
                        'tgl_jatuh_tempo' => $periodeDate->copy()->day(20)->toDateString(),
                    ]
                );

                if ($tagihan->wasRecentlyCreated) {
                    $createdCount++;
                }
            }
        }

        $tamperedDemo = $this->seedTamperedNotaScenario($batchService);

        if ($this->command !== null) {
            $this->command->info("TunggakanDemoSeeder selesai: 2 unit menunggak siap (D-14 Hasanuddin 4 bulan, B-11 Rina Wulandari 5 bulan; {$createdCount} tagihan baru ditambahkan).");
            $this->command->warn('Skenario D (Oknum Internal Manipulasi DB 81.000 -> 20.000) siap pada Unit E-99:');
            $this->command->line(" - Tagihan ID     : {$tamperedDemo['tagihan_id']}");
            $this->command->line(" - Hash Asli (81k): {$tamperedDemo['original_hash']}");
            $this->command->line(" - URL Scan QR    : {$tamperedDemo['qr_url']}");
        }
    }

    /**
     * Skenario D: Nota sah Rp 81.000 ditandatangani RSA-2048, lalu nominal di DB dimanipulasi jadi Rp 20.000.
     *
     * @return array{tagihan_id: int, original_hash: string, qr_url: string}
     */
    private function seedTamperedNotaScenario(BatchTagihanService $batchService): array
    {
        $blokE = BlokHunian::firstOrCreate(
            ['nama_blok' => 'Blok E'],
            ['keterangan_wilayah' => 'Perumahan Grand Sulawesi Parepare - Blok E']
        );

        $unitE99 = UnitHunian::firstOrCreate(
            ['nomor_rumah' => 'E-99'],
            [
                'blok_id' => $blokE->id,
                'nama_pemilik' => 'Demo Manipulasi DB',
                'nomor_wa' => '081234567899',
                'status_huni' => 'Dihuni',
                'radius_toleransi' => 50,
            ]
        );

        $kalkulasi = $batchService->hitungTagihanProgresif(24);
        $nominalAsli = 81000.0;

        /** @var Tagihan $tagihan */
        $tagihan = Tagihan::updateOrCreate(
            [
                'unit_id' => $unitE99->id,
                'priode' => '2026-11',
            ],
            [
                'bacaan_meter_id' => null,
                'tarif_id' => $kalkulasi['tarif_utama_id'],
                'volume_pemakaian' => 24,
                'denda' => 0,
                'biaya_admin' => 11000,
                'jumlah_tunggakan' => 0,
                'total_tagihan' => $nominalAsli,
                'status_bayar' => 'lunas',
                'tgl_terbit' => '2026-11-01',
                'tgl_jatuh_tempo' => '2026-11-20',
            ]
        );

        Pembayaran::firstOrCreate(
            ['tagihan_id' => $tagihan->id],
            [
                'jumlah_bayar' => $nominalAsli,
                'metode_bayar' => 'Tunai',
                'tgl_bayar' => '2026-11-15',
                'status_pembayaran' => 'Sukses',
            ]
        );

        // Hapus signature lama agar penandatanganan ulang selalu berasal dari nominal asli Rp 81.000
        DigitalSignature::where('tagihan_id', $tagihan->id)->delete();

        /** @var RsaSignatureService $rsaService */
        $rsaService = app(RsaSignatureService::class);
        $signed = $rsaService->issueTagihanSignature($tagihan);

        // Simulasi aksi oknum internal: ubah total_tagihan langsung di database 81000 -> 20000 tanpa re-sign
        DB::table('tagihans')
            ->where('id', $tagihan->id)
            ->update(['total_tagihan' => 20000.0]);

        return [
            'tagihan_id' => (int) $tagihan->id,
            'original_hash' => $signed['hash_sha256'],
            'qr_url' => $signed['qr_payload'],
        ];
    }

    private function ensureTarifExists(): void
    {
        if (TarifAir::count() > 0) {
            return;
        }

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
}
