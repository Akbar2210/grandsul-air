<?php

namespace Tests\Feature;

use App\Models\BacaanMeter;
use App\Models\BlokHunian;
use App\Models\Tagihan;
use App\Models\TarifAir;
use App\Models\UnitHunian;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DirectBillingAndManualOcrTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $petugas;

    private UnitHunian $unit;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'petugas', 'guard_name' => 'web']);

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');

        $this->petugas = User::factory()->create(['is_active' => true]);
        $this->petugas->assignRole('petugas');

        TarifAir::create(['blok_konsumsi' => '0 - 10 m³', 'batas_bawah' => 0, 'batas_atas' => 10, 'tarif_per_m3' => 2000]);
        TarifAir::create(['blok_konsumsi' => '11 - 20 m³', 'batas_bawah' => 11, 'batas_atas' => 20, 'tarif_per_m3' => 3000]);
        TarifAir::create(['blok_konsumsi' => '> 20 m³', 'batas_bawah' => 21, 'batas_atas' => null, 'tarif_per_m3' => 5000]);

        $blok = BlokHunian::create(['nama_blok' => 'Blok A', 'keterangan_wilayah' => 'Blok A']);
        $this->unit = UnitHunian::create([
            'blok_id' => $blok->id,
            'nomor_rumah' => 'A-01',
            'nama_pemilik' => 'Budi Santoso',
            'nomor_wa' => '081234567890',
            'status_huni' => 'Dihuni',
        ]);
    }

    public function test_petugas_store_valid_reading_creates_tagihan_immediately(): void
    {
        $lastMonth = now()->copy()->subMonthNoOverflow();
        BacaanMeter::create([
            'unit_id' => $this->unit->id,
            'user_id' => $this->petugas->id,
            'foto_meter' => 'sample_meter.jpg',
            'bulan' => $lastMonth->month,
            'tahun' => $lastMonth->year,
            'angka_meter_bulanlalu' => 100,
            'angka_meter' => 100,
            'status_verifikasi' => 'valid',
        ]);

        $response = $this->actingAs($this->petugas)->post(route('petugas.pindai.store'), [
            'unit_id' => $this->unit->id,
            'angka_meter' => 112,
            'catatan' => 'Meteran tidak bisa difoto',
            'confidence_score' => 95,
            'latitude' => -4.007468,
            'longitude' => 119.661131,
        ]);

        $response->assertRedirect();

        $periode = now()->format('Y-m');
        $tagihan = Tagihan::where('unit_id', $this->unit->id)->where('priode', $periode)->first();
        $this->assertNotNull($tagihan);
        $this->assertSame(12, (int) $tagihan->volume_pemakaian);
        // 10*2000 + 2*3000 + 11000 admin = 37000
        $this->assertSame(37000.0, (float) $tagihan->total_tagihan);
    }

    public function test_admin_resolve_terflag_creates_tagihan_immediately(): void
    {
        $bacaan = BacaanMeter::create([
            'unit_id' => $this->unit->id,
            'user_id' => $this->petugas->id,
            'foto_meter' => 'sample_meter.jpg',
            'bulan' => now()->month,
            'tahun' => now()->year,
            'angka_meter_bulanlalu' => 200,
            'angka_meter' => 210,
            'status_verifikasi' => 'ter_flag',
            'confidence_score' => 55,
        ]);

        $response = $this->actingAs($this->admin)->post(route('admin.terflag.resolve', $bacaan->id), [
            'action' => 'edit',
            'angka_meter' => 215,
            'catatan' => 'Sesuai foto',
        ]);

        $response->assertRedirect(route('admin.terflag'));

        $periode = now()->format('Y-m');
        $tagihan = Tagihan::where('unit_id', $this->unit->id)->where('priode', $periode)->first();
        $this->assertNotNull($tagihan);
        $this->assertSame(15, (int) $tagihan->volume_pemakaian);
        // 10*2000 + 5*3000 + 11000 = 46000
        $this->assertSame(46000.0, (float) $tagihan->total_tagihan);
    }

    public function test_admin_can_manually_edit_meter_and_recalculate_tagihan(): void
    {
        $bacaan = BacaanMeter::create([
            'unit_id' => $this->unit->id,
            'user_id' => $this->petugas->id,
            'foto_meter' => 'sample_meter.jpg',
            'bulan' => now()->month,
            'tahun' => now()->year,
            'angka_meter_bulanlalu' => 50,
            'angka_meter' => 60,
            'status_verifikasi' => 'valid',
        ]);

        $tagihan = Tagihan::create([
            'unit_id' => $this->unit->id,
            'bacaan_meter_id' => $bacaan->id,
            'priode' => now()->format('Y-m'),
            'volume_pemakaian' => 10,
            'denda' => 0,
            'biaya_admin' => 11000,
            'jumlah_tunggakan' => 0,
            'total_tagihan' => 31000,
            'status_bayar' => 'belum_lunas',
            'tgl_terbit' => now()->startOfMonth()->toDateString(),
            'tgl_jatuh_tempo' => now()->day(20)->toDateString(),
        ]);

        $response = $this->actingAs($this->admin)->post(route('admin.tagihan.update-meter', $tagihan->id), [
            'angka_meter_bulanlalu' => 50,
            'angka_meter' => 65,
            'catatan' => 'Pelanggan datang bayar langsung',
        ]);

        $response->assertRedirect(route('admin.tagihan'));

        $tagihan->refresh();
        $bacaan->refresh();

        $this->assertSame(65, (int) $bacaan->angka_meter);
        $this->assertTrue((bool) $bacaan->is_ocr_corrected);
        $this->assertSame(15, (int) $tagihan->volume_pemakaian);
        $this->assertSame(46000.0, (float) $tagihan->total_tagihan);
    }

    public function test_tagihan_page_hides_batch_panel_and_nota_leaves_signature_blank(): void
    {
        $bacaan = BacaanMeter::create([
            'unit_id' => $this->unit->id,
            'user_id' => $this->petugas->id,
            'foto_meter' => 'sample_meter.jpg',
            'bulan' => now()->month,
            'tahun' => now()->year,
            'angka_meter_bulanlalu' => 50,
            'angka_meter' => 60,
            'status_verifikasi' => 'valid',
        ]);

        $tagihan = Tagihan::create([
            'unit_id' => $this->unit->id,
            'bacaan_meter_id' => $bacaan->id,
            'priode' => now()->format('Y-m'),
            'volume_pemakaian' => 10,
            'denda' => 0,
            'biaya_admin' => 11000,
            'jumlah_tunggakan' => 0,
            'total_tagihan' => 31000,
            'status_bayar' => 'belum_lunas',
            'tgl_terbit' => now()->startOfMonth()->toDateString(),
            'tgl_jatuh_tempo' => now()->day(20)->toDateString(),
        ]);

        $tagihanRes = $this->actingAs($this->admin)->get(route('admin.tagihan'));
        $tagihanRes->assertOk();
        $tagihanRes->assertDontSee('Proses Tagihan (Batch)');
        $tagihanRes->assertSee('Bukti Foto &amp; OCR', false);

        $notaRes = $this->actingAs($this->admin)->get(route('admin.tagihan.nota', $tagihan->id));
        $notaRes->assertOk();
        $notaRes->assertSee('Ttd.');
        $notaRes->assertDontSee('TTD DIGITAL RSA-2048');
    }

    public function test_admin_can_add_manual_tagihan_with_meter_stand_for_nota(): void
    {
        $response = $this->actingAs($this->admin)->post(route('admin.tagihan.manual.store'), [
            'unit_id' => $this->unit->id,
            'bulan' => (int) now()->month,
            'tahun' => (int) now()->year,
            'angka_meter_bulanlalu' => 1204,
            'angka_meter' => 1215,
            'tgl_jatuh_tempo' => now()->format('Y-m-25'),
            'catatan' => 'Belum tercatat petugas',
        ]);

        $response->assertRedirect(route('admin.tagihan'));

        $tagihan = Tagihan::with('bacaanMeter')
            ->where('unit_id', $this->unit->id)
            ->where('priode', now()->format('Y-m'))
            ->first();

        $this->assertNotNull($tagihan);
        $this->assertNotNull($tagihan->bacaanMeter);
        $this->assertSame(1204, (int) $tagihan->bacaanMeter->angka_meter_bulanlalu);
        $this->assertSame(1215, (int) $tagihan->bacaanMeter->angka_meter);
        $this->assertSame(11, (int) $tagihan->volume_pemakaian);
        // 10*2000 + 1*3000 + 11000 admin = 34000
        $this->assertSame(34000.0, (float) $tagihan->total_tagihan);

        $notaRes = $this->actingAs($this->admin)->get(route('admin.tagihan.nota', $tagihan->id));
        $notaRes->assertOk();
        $notaRes->assertSee('1,215');
        $notaRes->assertSee('1,204');
    }
}
