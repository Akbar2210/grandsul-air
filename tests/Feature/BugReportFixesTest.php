<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\BacaanMeter;
use App\Models\BlokHunian;
use App\Models\Pembayaran;
use App\Models\Tagihan;
use App\Models\TarifAir;
use App\Models\UnitHunian;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BugReportFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $petugas;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'petugas', 'guard_name' => 'web']);

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');

        $this->petugas = User::factory()->create(['is_active' => true]);
        $this->petugas->assignRole('petugas');
    }

    public function test_store_tarif_rejects_overlapping_volume_range(): void
    {
        TarifAir::create(['blok_konsumsi' => '0 - 10 m³', 'batas_bawah' => 0, 'batas_atas' => 10, 'tarif_per_m3' => 2000]);
        TarifAir::create(['blok_konsumsi' => '11 - 20 m³', 'batas_bawah' => 11, 'batas_atas' => 20, 'tarif_per_m3' => 3000]);
        TarifAir::create(['blok_konsumsi' => '> 20 m³', 'batas_bawah' => 21, 'batas_atas' => null, 'tarif_per_m3' => 5000]);

        $response = $this->actingAs($this->admin)->post(route('admin.master.tarif.store'), [
            'blok_konsumsi' => '5 - 15 m³',
            'batas_bawah' => 5,
            'batas_atas' => 15,
            'tarif_per_m3' => 2500,
        ]);

        $response->assertRedirect(route('admin.master', ['tab' => 'tarif']));
        $response->assertSessionHas('error');
        $this->assertStringContainsString('Rentang batas volume tidak boleh tumpang tindih', (string) session('error'));
        $this->assertDatabaseMissing('tarif_airs', ['blok_konsumsi' => '5 - 15 m³']);

        $openTierOverlap = $this->actingAs($this->admin)->post(route('admin.master.tarif.store'), [
            'blok_konsumsi' => '21 - 30 m³',
            'batas_bawah' => 21,
            'batas_atas' => 30,
            'tarif_per_m3' => 4500,
        ]);

        $openTierOverlap->assertRedirect(route('admin.master', ['tab' => 'tarif']));
        $openTierOverlap->assertSessionHas('error');
        $this->assertDatabaseMissing('tarif_airs', ['blok_konsumsi' => '21 - 30 m³']);
    }

    public function test_batch_tagihan_dispatches_queue_batch_and_exposes_progress_status(): void
    {
        TarifAir::create(['blok_konsumsi' => '0 - 10 m³', 'batas_bawah' => 0, 'batas_atas' => 10, 'tarif_per_m3' => 2000]);
        TarifAir::create(['blok_konsumsi' => '11 - 20 m³', 'batas_bawah' => 11, 'batas_atas' => 20, 'tarif_per_m3' => 3000]);
        TarifAir::create(['blok_konsumsi' => '> 20 m³', 'batas_bawah' => 21, 'batas_atas' => null, 'tarif_per_m3' => 5000]);

        $blok = BlokHunian::create(['nama_blok' => 'Blok A', 'keterangan' => 'Blok A']);
        $unit1 = UnitHunian::create([
            'blok_id' => $blok->id,
            'nomor_rumah' => 'A-01',
            'nama_pemilik' => 'Warga 1',
            'nomor_wa' => '081234567891',
            'status_huni' => 'Dihuni',
        ]);
        $unit2 = UnitHunian::create([
            'blok_id' => $blok->id,
            'nomor_rumah' => 'A-02',
            'nama_pemilik' => 'Warga 2',
            'nomor_wa' => '081234567892',
            'status_huni' => 'Dihuni',
        ]);

        BacaanMeter::create([
            'unit_id' => $unit1->id,
            'user_id' => $this->petugas->id,
            'bulan' => 12,
            'tahun' => 2026,
            'angka_meter_bulanlalu' => 100,
            'angka_meter' => 115,
            'status_verifikasi' => 'valid',
            'foto_meter' => 'sample_meter.jpg',
        ]);
        BacaanMeter::create([
            'unit_id' => $unit2->id,
            'user_id' => $this->petugas->id,
            'bulan' => 12,
            'tahun' => 2026,
            'angka_meter_bulanlalu' => 200,
            'angka_meter' => 210,
            'status_verifikasi' => 'valid',
            'foto_meter' => 'sample_meter.jpg',
        ]);

        $response = $this->actingAs($this->admin)->post(route('admin.tagihan.batch'), [
            'periode' => '2026-12',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('active_batch_id');
        $this->assertStringContainsString('Job batch berjalan di latar belakang (Laravel Queue)', (string) session('success'));

        $batchId = (string) session('active_batch_id');
        $statusResponse = $this->actingAs($this->admin)->getJson(route('admin.tagihan.batch-status', ['batchId' => $batchId]));

        $statusResponse->assertOk()
            ->assertJson([
                'found' => true,
                'progress' => 100,
                'processed_units' => 2,
                'total_units' => 2,
                'finished' => true,
            ]);

        $this->assertSame(2, Tagihan::where('priode', '2026-12')->count());
        $this->assertDatabaseHas('notifikasis', ['judul' => 'Batch Tagihan Massal Selesai']);

        // Re-running on same already-billed period rejects duplicates (TC_028)
        $dupResponse = $this->actingAs($this->admin)->post(route('admin.tagihan.batch'), [
            'periode' => '2026-12',
        ]);
        $dupResponse->assertSessionHas('error');
    }

    public function test_unpaid_nota_shows_white_preview_with_qr_but_blocks_pdf_print(): void
    {
        $tarif = TarifAir::create(['blok_konsumsi' => '0 - 10 m³', 'batas_bawah' => 0, 'batas_atas' => 10, 'tarif_per_m3' => 2000]);
        $blok = BlokHunian::create(['nama_blok' => 'Blok A', 'keterangan' => 'Blok A']);
        $unit = UnitHunian::create([
            'blok_id' => $blok->id,
            'nomor_rumah' => 'A-75',
            'nama_pemilik' => 'Warga A75',
            'nomor_wa' => '081234567890',
            'status_huni' => 'Dihuni',
        ]);
        $tagihan = Tagihan::create([
            'unit_id' => $unit->id,
            'tarif_id' => $tarif->id,
            'priode' => '2026-11',
            'volume_pemakaian' => 10,
            'denda' => 0,
            'biaya_admin' => 11000,
            'jumlah_tunggakan' => 0,
            'total_tagihan' => 31000,
            'status_bayar' => 'belum_lunas',
            'tgl_terbit' => '2026-11-01',
            'tgl_jatuh_tempo' => '2026-11-20',
        ]);

        $previewResponse = $this->actingAs($this->admin)->get(route('admin.tagihan.nota', $tagihan->id));

        $previewResponse->assertOk();
        $previewResponse->assertSee('BELUM DIBAYAR');
        $previewResponse->assertSee('Pratinjau Tagihan (Cetak aktif setelah lunas)');
        $previewResponse->assertSee('print-blocked-sheet');
        $previewResponse->assertSee('/verifikasi-nota');
        $previewResponse->assertDontSee('Cetak Langsung');
        $previewResponse->assertDontSee('Unduh PDF');

        $pdfResponse = $this->actingAs($this->admin)->get(route('admin.tagihan.nota', $tagihan->id).'?format=pdf');
        $pdfResponse->assertRedirect(route('admin.tagihan.nota', $tagihan->id));
        $pdfResponse->assertSessionHas('error', 'Tagihan belum dilunasi. Nota PDF hanya dapat dicetak setelah pembayaran lunas.');
    }

    public function test_store_pembayaran_supports_optional_transfer_proof_upload(): void
    {
        Storage::fake('public');

        $tarif = TarifAir::create(['blok_konsumsi' => '0 - 10 m³', 'batas_bawah' => 0, 'batas_atas' => 10, 'tarif_per_m3' => 2000]);
        $blok = BlokHunian::create(['nama_blok' => 'Blok C', 'keterangan' => 'Blok C']);
        $unit1 = UnitHunian::create([
            'blok_id' => $blok->id,
            'nomor_rumah' => 'C-77',
            'nama_pemilik' => 'Warga C77',
            'nomor_wa' => '081234567893',
            'status_huni' => 'Dihuni',
        ]);
        $unit2 = UnitHunian::create([
            'blok_id' => $blok->id,
            'nomor_rumah' => 'C-78',
            'nama_pemilik' => 'Warga C78',
            'nomor_wa' => '081234567894',
            'status_huni' => 'Dihuni',
        ]);

        $tagihanWithoutProof = Tagihan::create([
            'unit_id' => $unit1->id,
            'tarif_id' => $tarif->id,
            'priode' => '2026-12',
            'volume_pemakaian' => 10,
            'denda' => 0,
            'biaya_admin' => 11000,
            'jumlah_tunggakan' => 0,
            'total_tagihan' => 31000,
            'status_bayar' => 'belum_lunas',
            'tgl_terbit' => '2026-12-01',
            'tgl_jatuh_tempo' => '2026-12-20',
        ]);
        $tagihanWithProof = Tagihan::create([
            'unit_id' => $unit2->id,
            'tarif_id' => $tarif->id,
            'priode' => '2026-12',
            'volume_pemakaian' => 10,
            'denda' => 0,
            'biaya_admin' => 11000,
            'jumlah_tunggakan' => 0,
            'total_tagihan' => 31000,
            'status_bayar' => 'belum_lunas',
            'tgl_terbit' => '2026-12-01',
            'tgl_jatuh_tempo' => '2026-12-20',
        ]);

        // 1. Transfer tanpa bukti transfer (opsional) tetap berhasil
        $resNoFile = $this->actingAs($this->admin)->post(route('admin.pembayaran.store'), [
            'tagihan_id' => $tagihanWithoutProof->id,
            'jumlah_bayar' => 31000,
            'metode_bayar' => 'Transfer',
            'tgl_bayar' => '2026-12-14',
        ]);
        $resNoFile->assertRedirect(route('admin.pembayaran'));
        $pembayaranNoFile = Pembayaran::where('tagihan_id', $tagihanWithoutProof->id)->firstOrFail();
        $this->assertNull($pembayaranNoFile->bukti_transfer);
        $this->assertSame('lunas', $tagihanWithoutProof->fresh()->status_bayar);

        // 2. Transfer dengan bukti transfer JPG berhasil disimpan
        $file = UploadedFile::fake()->create('bukti_tf.jpg', 200, 'image/jpeg');
        $resWithFile = $this->actingAs($this->admin)->post(route('admin.pembayaran.store'), [
            'tagihan_id' => $tagihanWithProof->id,
            'jumlah_bayar' => 31000,
            'metode_bayar' => 'Transfer',
            'tgl_bayar' => '2026-12-14',
            'bukti_transfer' => $file,
        ]);
        $resWithFile->assertRedirect(route('admin.pembayaran'));
        $pembayaranWithFile = Pembayaran::where('tagihan_id', $tagihanWithProof->id)->firstOrFail();
        $this->assertNotNull($pembayaranWithFile->bukti_transfer);
        Storage::disk('public')->assertExists($pembayaranWithFile->bukti_transfer);
        $this->assertSame('lunas', $tagihanWithProof->fresh()->status_bayar);
    }

    public function test_forbidden_admin_access_by_petugas_is_logged_in_audit_logs(): void
    {
        $response = $this->actingAs($this->petugas)->get('/admin/master');

        $response->assertForbidden();

        $log = AuditLog::where('user_id', $this->petugas->id)->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('Percobaan akses ilegal (HTTP 403 Forbidden) ke /admin/master', $log->aktivitas);
    }

    public function test_verifikasi_nota_without_params_shows_invalid_message_and_retry_scanner_button(): void
    {
        $response = $this->get(route('verifikasi-nota'));

        $response->assertOk();
        $response->assertSee('NOTA TIDAK VALID / PALSU');
        $response->assertSee('Parameter URL QR tidak valid');
        $response->assertSee('Coba Periksa Lagi');
        $response->assertSee('qr-scanner-panel');
    }
}
