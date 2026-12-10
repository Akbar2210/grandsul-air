<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\BlokHunian;
use App\Models\DigitalSignature;
use App\Models\Pembayaran;
use App\Models\Tagihan;
use App\Models\TarifAir;
use App\Models\UnitHunian;
use App\Models\User;
use App\Services\CyberSecurity\QrVerificationService;
use Carbon\Carbon;
use Database\Seeders\TunggakanDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TunggakanManualDanDendaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin']);
        Role::firstOrCreate(['name' => 'petugas']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_admin_can_add_manual_historical_arrears_with_automatic_two_month_fine_and_rejects_duplicate(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 3, 10, 0, 0));

        $admin = $this->createUserWithRole('admin');
        $unit = $this->createUnitWithTarif('A-12', 'Hendra Wijaya');

        // 1. Tambah tunggakan manual bulan 10 (di bulan 12 -> selisih 2 bulan -> otomatis denda Rp 10.000)
        $response = $this->actingAs($admin)->post(route('admin.tagihan.manual.store'), [
            'unit_id' => $unit->id,
            'bulan' => 10,
            'tahun' => 2026,
            'volume_pemakaian' => 12,
            'total_tagihan' => 50000,
        ]);

        $response->assertRedirect(route('admin.tagihan'));
        $response->assertSessionHas('success');

        $manualOct = Tagihan::query()
            ->where('unit_id', $unit->id)
            ->where('priode', '2026-10')
            ->first();

        $this->assertNotNull($manualOct);
        $this->assertNull($manualOct->bacaan_meter_id);
        $this->assertEquals(50000.0, (float) $manualOct->total_tagihan);
        $this->assertEquals(10000.0, (float) $manualOct->denda);
        $this->assertSame('belum_lunas', $manualOct->status_bayar);

        // 2. Tambah tunggakan manual bulan 11 tanpa nominal -> hitung otomatis dari volume 14 m³ (Rp 43.000), denda Rp 0
        $novResponse = $this->actingAs($admin)->post(route('admin.tagihan.manual.store'), [
            'unit_id' => $unit->id,
            'bulan' => 11,
            'tahun' => 2026,
            'volume_pemakaian' => 14,
            'total_tagihan' => '',
        ]);

        $novResponse->assertRedirect(route('admin.tagihan'));
        $manualNov = Tagihan::query()
            ->where('unit_id', $unit->id)
            ->where('priode', '2026-11')
            ->first();

        $this->assertNotNull($manualNov);
        $this->assertEquals(43000.0, (float) $manualNov->total_tagihan);
        $this->assertEquals(0.0, (float) $manualNov->denda);

        // 3. Duplikasi periode yang sama untuk unit yang sama harus ditolak
        $duplicateResponse = $this->actingAs($admin)->post(route('admin.tagihan.manual.store'), [
            'unit_id' => $unit->id,
            'bulan' => 10,
            'tahun' => 2026,
            'total_tagihan' => 50000,
        ]);

        $duplicateResponse->assertSessionHas('error');
        $this->assertSame(1, Tagihan::query()->where('unit_id', $unit->id)->where('priode', '2026-10')->count());

        // 4. Halaman tagihan & cetak nota tetap dapat dibuka untuk tagihan manual (bacaan_meter_id null)
        $this->actingAs($admin)->get(route('admin.tagihan'))
            ->assertOk()
            ->assertSee('Manual')
            ->assertSee('Denda Rp 10.000');

        $this->actingAs($admin)->get(route('admin.tagihan.nota', $manualOct->id))
            ->assertOk()
            ->assertSee('Rp 10.000')
            ->assertSee('Rp 60.000');

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $admin->id,
        ]);
    }

    public function test_two_month_late_fine_rule_applies_at_exact_two_month_threshold_including_year_boundary(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 3, 10, 0, 0));

        $unit = $this->createUnitWithTarif('B-03', 'Rahmat Hidayat');
        $billOct = $this->createUnpaidBill($unit, '2026-10', 40000);
        $billNov = $this->createUnpaidBill($unit, '2026-11', 45000);
        $billDec = $this->createUnpaidBill($unit, '2026-12', 35000);

        // Di Desember 2026: bulan 10 (selisih 2) kena denda Rp 10.000; bulan 11 & 12 belum kena denda
        $this->assertEquals(10000.0, $billOct->getDendaEfektif());
        $this->assertEquals(50000.0, $billOct->getTotalKewajiban());
        $this->assertEquals(0.0, $billNov->getDendaEfektif());
        $this->assertEquals(0.0, $billDec->getDendaEfektif());

        // Masuk Januari 2027: bulan 11 kini selisih 2 bulan (lintas tahun) -> denda Rp 10.000 berlaku
        Carbon::setTestNow(Carbon::create(2027, 1, 5, 10, 0, 0));

        $this->assertEquals(10000.0, $billNov->getDendaEfektif());
        $this->assertEquals(55000.0, $billNov->getTotalKewajiban());
        $this->assertEquals(0.0, $billDec->getDendaEfektif());
    }

    public function test_resident_with_three_unpaid_months_can_pay_only_one_month_and_leave_others_unpaid(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 3, 10, 0, 0));

        $admin = $this->createUserWithRole('admin');
        $unit = $this->createUnitWithTarif('A-05', 'Nur Hidayah');

        $billOct = $this->createUnpaidBill($unit, '2026-10', 40000); // + denda 10.000 = 50.000
        $billNov = $this->createUnpaidBill($unit, '2026-11', 45000); // denda 0
        $billDec = $this->createUnpaidBill($unit, '2026-12', 35000); // denda 0

        $this->actingAs($admin)
            ->get(route('admin.pembayaran', ['tagihan_id' => $billOct->id]))
            ->assertOk()
            ->assertSee('3 Bulan')
            ->assertSee('Denda Rp 10.000');

        // Bayar bulan 10 hanya pokoknya (Rp 40.000) -> status harus 'sebagian' karena belum termasuk denda Rp 10.000
        $partialResponse = $this->actingAs($admin)->post(route('admin.pembayaran.store'), [
            'tagihan_ids' => [$billOct->id],
            'jumlah_bayar' => 40000,
            'metode_bayar' => 'Tunai',
            'tgl_bayar' => '2026-12-03',
        ]);

        $partialResponse->assertSessionHas('pembayaran_success');
        $billOct->refresh();
        $this->assertSame('sebagian', $billOct->status_bayar);
        $this->assertEquals(10000.0, (float) $billOct->denda);

        // Lunasi sisa denda Rp 10.000 untuk bulan 10 -> hanya bulan 10 yang lunas, bulan 11 & 12 tetap belum_lunas
        $settleResponse = $this->actingAs($admin)->post(route('admin.pembayaran.store'), [
            'tagihan_ids' => [$billOct->id],
            'jumlah_bayar' => 10000,
            'metode_bayar' => 'Tunai',
            'tgl_bayar' => '2026-12-03',
        ]);

        $settleResponse->assertSessionHas('pembayaran_success');

        $this->assertSame('lunas', $billOct->fresh()->status_bayar);
        $this->assertSame('belum_lunas', $billNov->fresh()->status_bayar);
        $this->assertSame('belum_lunas', $billDec->fresh()->status_bayar);
    }

    public function test_resident_with_three_unpaid_months_can_pay_all_months_at_once_including_fine(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 3, 10, 0, 0));

        $admin = $this->createUserWithRole('admin');
        $unit = $this->createUnitWithTarif('C-08', 'Budi Santoso');

        $billOct = $this->createUnpaidBill($unit, '2026-10', 40000); // + denda 10.000 = 50.000
        $billNov = $this->createUnpaidBill($unit, '2026-11', 45000); // = 45.000
        $billDec = $this->createUnpaidBill($unit, '2026-12', 35000); // = 35.000
        // Total sekaligus = 130.000

        // Jika nominal kurang dari total wajib (tidak menyertakan denda), sistem menolak pembayaran sekaligus
        $insufficientResponse = $this->actingAs($admin)->post(route('admin.pembayaran.store'), [
            'tagihan_ids' => [$billOct->id, $billNov->id, $billDec->id],
            'jumlah_bayar' => 120000,
            'metode_bayar' => 'Transfer',
            'tgl_bayar' => '2026-12-03',
        ]);

        $insufficientResponse->assertSessionHasErrors('jumlah_bayar');
        $this->assertSame('belum_lunas', $billOct->fresh()->status_bayar);
        $this->assertSame(0, Pembayaran::query()->count());

        // Bayar sekaligus penuh Rp 130.000
        $fullResponse = $this->actingAs($admin)->post(route('admin.pembayaran.store'), [
            'tagihan_ids' => [$billOct->id, $billNov->id, $billDec->id],
            'jumlah_bayar' => 130000,
            'metode_bayar' => 'Transfer',
            'tgl_bayar' => '2026-12-03',
        ]);

        $fullResponse->assertRedirect(route('admin.pembayaran'));
        $fullResponse->assertSessionHas('pembayaran_success');

        $this->assertSame('lunas', $billOct->fresh()->status_bayar);
        $this->assertEquals(10000.0, (float) $billOct->fresh()->denda);
        $this->assertSame('lunas', $billNov->fresh()->status_bayar);
        $this->assertEquals(0.0, (float) $billNov->fresh()->denda);
        $this->assertSame('lunas', $billDec->fresh()->status_bayar);
        $this->assertEquals(0.0, (float) $billDec->fresh()->denda);

        $this->assertSame(3, Pembayaran::query()->count());
        $this->assertEquals(50000.0, (float) Pembayaran::query()->where('tagihan_id', $billOct->id)->value('jumlah_bayar'));
        $this->assertEquals(45000.0, (float) Pembayaran::query()->where('tagihan_id', $billNov->id)->value('jumlah_bayar'));
        $this->assertEquals(35000.0, (float) Pembayaran::query()->where('tagihan_id', $billDec->id)->value('jumlah_bayar'));

        $this->assertStringContainsString(
            'sekaligus 3 bulan',
            (string) AuditLog::query()->latest('id')->value('aktivitas')
        );
    }

    public function test_petugas_cannot_access_manual_arrears_endpoint(): void
    {
        $petugas = $this->createUserWithRole('petugas');
        $unit = $this->createUnitWithTarif('D-01', 'Siti Rahma');

        $this->actingAs($petugas)
            ->post(route('admin.tagihan.manual.store'), [
                'unit_id' => $unit->id,
                'bulan' => 10,
                'tahun' => 2026,
                'total_tagihan' => 45000,
            ])
            ->assertForbidden();
    }

    public function test_tunggakan_demo_seeder_adds_two_overdue_units_idempotently(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 4, 12, 0, 0));

        $this->seed(TunggakanDemoSeeder::class);
        $this->seed(TunggakanDemoSeeder::class);

        $unitD14 = UnitHunian::where('nomor_rumah', 'D-14')->firstOrFail();
        $unitB11 = UnitHunian::where('nomor_rumah', 'B-11')->firstOrFail();

        $this->assertSame(4, Tagihan::where('unit_id', $unitD14->id)->where('status_bayar', 'belum_lunas')->count());
        $this->assertSame(5, Tagihan::where('unit_id', $unitB11->id)->where('status_bayar', 'belum_lunas')->count());

        $billOctD14 = Tagihan::where('unit_id', $unitD14->id)->where('priode', '2026-10')->firstOrFail();
        $billNovD14 = Tagihan::where('unit_id', $unitD14->id)->where('priode', '2026-11')->firstOrFail();

        $this->assertEquals(10000.0, (float) $billOctD14->denda);
        $this->assertEquals(0.0, (float) $billNovD14->denda);

        // Verifikasi Skenario D (Unit E-99: nominal diubah di DB 81.000 -> 20.000 setelah ditandatangani)
        $unitE99 = UnitHunian::where('nomor_rumah', 'E-99')->firstOrFail();
        $tamperedBill = Tagihan::where('unit_id', $unitE99->id)->where('priode', '2026-11')->firstOrFail();
        $storedSig = DigitalSignature::where('tagihan_id', $tamperedBill->id)->firstOrFail();

        $this->assertEquals(20000.0, (float) $tamperedBill->total_tagihan);

        $qrResult = app(QrVerificationService::class)->verifyScannedReceipt(
            id: $tamperedBill->id,
            scannedHash: $storedSig->hash_sha256,
            scannedSignaturePrefix: substr($storedSig->digital_signature, 0, 32),
            type: 'tagihan',
            requireSignaturePrefix: true,
        );

        $this->assertFalse($qrResult['is_authentic']);
        $this->assertTrue($qrResult['checks']['terdaftar_di_sistem']);
        $this->assertFalse($qrResult['checks']['tanda_tangan_cocok']);
        $this->assertFalse($qrResult['checks']['integritas_hash_cocok']);

        $scanResponse = $this->get(route('verifikasi-nota', [
            'id' => $tamperedBill->id,
            'type' => 'tagihan',
            'hash' => $storedSig->hash_sha256,
            'sig' => substr($storedSig->digital_signature, 0, 32),
        ]));
        $scanResponse->assertOk();
        $scanResponse->assertSee('NOTA TIDAK VALID / PALSU / DIMANIPULASI');
        $scanResponse->assertDontSee('images/ttd-pengelola.png');

        // Verifikasi Skenario D (Unit E-99: nominal diubah di DB 81.000 -> 20.000 setelah ditandatangani)
        $unitE99 = UnitHunian::where('nomor_rumah', 'E-99')->firstOrFail();
        $tamperedBill = Tagihan::where('unit_id', $unitE99->id)->where('priode', '2026-11')->firstOrFail();
        $storedSig = DigitalSignature::where('tagihan_id', $tamperedBill->id)->firstOrFail();

        $this->assertEquals(20000.0, (float) $tamperedBill->total_tagihan);

        $qrResult = app(QrVerificationService::class)->verifyScannedReceipt(
            id: $tamperedBill->id,
            scannedHash: $storedSig->hash_sha256,
            scannedSignaturePrefix: substr($storedSig->digital_signature, 0, 32),
            type: 'tagihan',
            requireSignaturePrefix: true,
        );

        $this->assertFalse($qrResult['is_authentic']);
        $this->assertTrue($qrResult['checks']['terdaftar_di_sistem']);
        $this->assertFalse($qrResult['checks']['tanda_tangan_cocok']);
        $this->assertFalse($qrResult['checks']['integritas_hash_cocok']);

        $scanResponse = $this->get(route('verifikasi-nota', [
            'id' => $tamperedBill->id,
            'type' => 'tagihan',
            'hash' => $storedSig->hash_sha256,
            'sig' => substr($storedSig->digital_signature, 0, 32),
        ]));
        $scanResponse->assertOk();
        $scanResponse->assertSee('NOTA TIDAK VALID / PALSU / DIMANIPULASI');
        $scanResponse->assertDontSee('images/ttd-pengelola.png');

        // Membuka Cetak Nota ulang TIDAK boleh menandatangani ulang nominal hasil manipulasi (20.000)
        $admin = $this->createUserWithRole('admin');
        $pembayaranE99 = Pembayaran::where('tagihan_id', $tamperedBill->id)->firstOrFail();
        $notaResponse = $this->actingAs($admin)->get(route('admin.nota.cetak', $pembayaranE99->id));
        $notaResponse->assertOk();

        $this->assertSame($storedSig->hash_sha256, $storedSig->fresh()->hash_sha256);
    }

    private function createUserWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function createUnitWithTarif(string $nomorRumah, string $namaPemilik): UnitHunian
    {
        $blok = BlokHunian::query()->firstOrCreate(['nama_blok' => 'Blok A']);
        TarifAir::query()->firstOrCreate(
            ['blok_konsumsi' => '0 - 10 m³'],
            ['batas_bawah' => 0, 'batas_atas' => 10, 'tarif_per_m3' => 2000]
        );

        return UnitHunian::query()->create([
            'blok_id' => $blok->id,
            'nomor_rumah' => $nomorRumah,
            'nama_pemilik' => $namaPemilik,
            'nomor_wa' => '081200000010',
            'status_huni' => 'Dihuni',
            'radius_toleransi' => 50,
        ]);
    }

    private function createUnpaidBill(UnitHunian $unit, string $priode, float $totalTagihan): Tagihan
    {
        $tarifId = TarifAir::query()->value('id');

        return Tagihan::query()->create([
            'unit_id' => $unit->id,
            'bacaan_meter_id' => null,
            'tarif_id' => $tarifId,
            'priode' => $priode,
            'volume_pemakaian' => 14,
            'denda' => 0,
            'biaya_admin' => 11000,
            'jumlah_tunggakan' => 0,
            'total_tagihan' => $totalTagihan,
            'status_bayar' => 'belum_lunas',
            'tgl_terbit' => "{$priode}-01",
            'tgl_jatuh_tempo' => "{$priode}-20",
        ]);
    }
}
