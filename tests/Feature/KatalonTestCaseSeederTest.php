<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\BacaanMeter;
use App\Models\DigitalSignature;
use App\Models\Notifikasi;
use App\Models\Tagihan;
use App\Models\UnitHunian;
use App\Models\User;
use App\Services\CyberSecurity\QrVerificationService;
use Database\Seeders\KatalonTestCaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class KatalonTestCaseSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_katalon_seeder_seeds_all_test_case_datasets_idempotently(): void
    {
        $this->seed(KatalonTestCaseSeeder::class);
        $this->seed(KatalonTestCaseSeeder::class);

        // Akun login & RBAC (TC_001 - TC_006, TC_051, TC_054)
        $admin = User::query()->where('email', 'admin@grandsul.web.id')->firstOrFail();
        $petugas1 = User::query()->where('email', 'petugas1@grandsul.web.id')->firstOrFail();
        $petugas2 = User::query()->where('email', 'petugas2@grandsul.web.id')->firstOrFail();
        $rahmat = User::query()->where('email', 'rahmat@grandsul.web.id')->firstOrFail();

        $this->assertTrue($admin->hasRole('admin'));
        $this->assertTrue($petugas1->hasRole('petugas'));
        $this->assertTrue($petugas2->hasRole('petugas'));
        $this->assertTrue($rahmat->hasRole('petugas'));

        // Empty state notifikasi untuk petugas2 (TC_051) & unread untuk Admin (TC_049)
        $this->assertSame(0, Notifikasi::query()->where('user_id', $petugas2->id)->count());
        $this->assertGreaterThanOrEqual(2, Notifikasi::query()->where('user_id', $admin->id)->count());

        // Minimal 700 unit untuk Laporan Bulanan (TC_057 - TC_060) dan Desember 2027 kosong (TC_059)
        $this->assertGreaterThanOrEqual(700, UnitHunian::query()->count());
        $this->assertSame(0, Tagihan::query()->where('priode', '2027-12')->count());

        // Surat Peringatan Tunggakan (TC_040 - TC_044)
        $unitD14 = UnitHunian::query()->where('nomor_rumah', 'D-14')->firstOrFail();
        $unitA05 = UnitHunian::query()->where('nomor_rumah', 'A-05')->firstOrFail();
        $unitB11 = UnitHunian::query()->where('nomor_rumah', 'B-11')->firstOrFail();

        $this->assertGreaterThanOrEqual(5, Tagihan::query()->where('unit_id', $unitD14->id)->where('status_bayar', '!=', 'lunas')->count());
        $this->assertSame(2, Tagihan::query()->where('unit_id', $unitA05->id)->where('status_bayar', '!=', 'lunas')->count());
        $this->assertGreaterThanOrEqual(6, Tagihan::query()->where('unit_id', $unitB11->id)->where('status_bayar', '!=', 'lunas')->count());

        // Data Ter-flag Anomali (TC_020 - TC_025)
        foreach (['A-12', 'B-07', 'C-03', 'E-02'] as $unitCode) {
            $unit = UnitHunian::query()->where('nomor_rumah', $unitCode)->firstOrFail();
            $this->assertTrue(
                BacaanMeter::query()
                    ->where('unit_id', $unit->id)
                    ->where('status_verifikasi', 'ter_flag')
                    ->exists(),
                "Unit {$unitCode} harus memiliki bacaan berstatus ter_flag."
            );
        }

        // Nota Sah (E-73) & Nota Manipulasi DB (E-99) (TC_029 - TC_035)
        /** @var QrVerificationService $qrService */
        $qrService = app(QrVerificationService::class);

        $unitE73 = UnitHunian::query()->where('nomor_rumah', 'E-73')->firstOrFail();
        $tagihanE73 = Tagihan::query()->where('unit_id', $unitE73->id)->where('priode', '2026-11')->firstOrFail();
        $sigE73 = DigitalSignature::query()->where('tagihan_id', $tagihanE73->id)->firstOrFail();
        $resE73 = $qrService->verifyScannedReceipt($tagihanE73->id, $sigE73->hash_sha256, substr((string) $sigE73->digital_signature, 0, 32), 'tagihan', true);
        $this->assertTrue($resE73['is_authentic']);

        $unitE99 = UnitHunian::query()->where('nomor_rumah', 'E-99')->firstOrFail();
        $tagihanE99 = Tagihan::query()->where('unit_id', $unitE99->id)->where('priode', '2026-11')->firstOrFail();
        $sigE99 = DigitalSignature::query()->where('tagihan_id', $tagihanE99->id)->firstOrFail();
        $resE99 = $qrService->verifyScannedReceipt($tagihanE99->id, $sigE99->hash_sha256, substr((string) $sigE99->digital_signature, 0, 32), 'tagihan', true);
        $this->assertFalse($resE99['is_authentic']);

        // Unit Pembayaran (TC_037 - TC_039) & Cetak Nota Sebagian/Belum Lunas (TC_030 - TC_031)
        foreach (['A-75' => 'belum_lunas', 'F-74' => 'sebagian', 'B-76' => 'belum_lunas', 'C-77' => 'belum_lunas', 'D-78' => 'belum_lunas'] as $code => $expectedStatus) {
            $u = UnitHunian::query()->where('nomor_rumah', $code)->firstOrFail();
            $t = Tagihan::query()->where('unit_id', $u->id)->where('priode', '2026-11')->firstOrFail();
            $this->assertSame($expectedStatus, $t->status_bayar);
        }

        // Audit Log rentang 01-14 Okt 2026 milik Rahmat (TC_053 - TC_054)
        $this->assertTrue(
            AuditLog::query()
                ->where('user_id', $rahmat->id)
                ->where('ip_address', '103.28.12.46')
                ->exists()
        );
    }

    public function test_katalon_seeder_refuses_to_run_in_production_environment(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->expectException(RuntimeException::class);
        (new KatalonTestCaseSeeder)->run();
    }
}
