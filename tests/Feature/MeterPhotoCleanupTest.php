<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\BacaanMeter;
use App\Models\BlokHunian;
use App\Models\Tagihan;
use App\Models\TarifAir;
use App\Models\UnitHunian;
use App\Models\User;
use App\Services\BisnisDigital\MeterPhotoStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MeterPhotoCleanupTest extends TestCase
{
    use RefreshDatabase;

    private const SAMPLE_PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin']);
        Role::firstOrCreate(['name' => 'petugas']);
    }

    public function test_retaking_rejected_meter_photo_deletes_old_photo_file_automatically(): void
    {
        Storage::fake('public');

        $petugas = User::factory()->create();
        $petugas->assignRole('petugas');

        $blok = BlokHunian::query()->create(['nama_blok' => 'Blok A']);
        $unit = UnitHunian::query()->create([
            'blok_id' => $blok->id,
            'nomor_rumah' => 'A-01',
            'nama_pemilik' => 'Budi Santoso',
            'nomor_wa' => '081200000001',
            'status_huni' => 'Dihuni',
            'latitude' => -4.007468,
            'longitude' => 119.661131,
            'radius_toleransi' => 50,
        ]);

        $now = now();
        $lastMonth = $now->copy()->subMonth();

        BacaanMeter::query()->create([
            'unit_id' => $unit->id,
            'user_id' => $petugas->id,
            'foto_meter' => 'sample_meter.jpg',
            'bulan' => $lastMonth->month,
            'tahun' => $lastMonth->year,
            'angka_meter_bulanlalu' => 100,
            'angka_meter' => 120,
            'status_verifikasi' => 'valid',
            'confidence_score' => 95,
        ]);

        $oldPath = $this->fakePngFile('rejected_old.png')->store('bacaan_meters', 'public');
        Storage::disk('public')->assertExists($oldPath);

        $bacaan = BacaanMeter::query()->create([
            'unit_id' => $unit->id,
            'user_id' => $petugas->id,
            'foto_meter' => $oldPath,
            'bulan' => $now->month,
            'tahun' => $now->year,
            'angka_meter_bulanlalu' => 120,
            'angka_meter' => 132,
            'status_verifikasi' => 'ditolak',
            'alasan_penolakan' => 'Foto buram, silakan ulangi',
            'confidence_score' => 60,
        ]);

        $newPhoto = $this->fakePngFile('retake_clean.png');

        $response = $this->actingAs($petugas)->post(route('petugas.pindai.store'), [
            'unit_id' => $unit->id,
            'angka_meter' => 135,
            'foto_meter' => $newPhoto,
            'latitude' => -4.007468,
            'longitude' => 119.661131,
            'confidence_score' => 96,
            'is_ocr_corrected' => '0',
        ]);

        $response->assertRedirect();

        $bacaan->refresh();
        $this->assertNotSame($oldPath, $bacaan->foto_meter);
        $this->assertSame('valid', $bacaan->status_verifikasi);
        Storage::disk('public')->assertMissing($oldPath);
        Storage::disk('public')->assertExists($bacaan->foto_meter);
    }

    public function test_archive_cleanup_only_deletes_valid_lunas_photos_older_than_six_months(): void
    {
        Storage::fake('public');
        config()->set('services.meter_photo.retention_months', 6);

        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $petugas = User::factory()->create();
        $petugas->assignRole('petugas');

        $tarif = TarifAir::query()->create([
            'blok_konsumsi' => '0 - 10 m³',
            'batas_bawah' => 0,
            'batas_atas' => 10,
            'tarif_per_m3' => 2000,
        ]);
        $blok = BlokHunian::query()->create(['nama_blok' => 'Blok B']);

        $expiredDate = now()->startOfMonth()->subMonths(7);
        $recentDate = now()->startOfMonth()->subMonths(2);

        // 1. > 6 bulan, valid, lunas -> WAJIB DIBERSIHKAN
        $unitEligible = UnitHunian::query()->create([
            'blok_id' => $blok->id,
            'nomor_rumah' => 'B-01',
            'nama_pemilik' => 'Warga Arsip Lunas',
            'nomor_wa' => '081200000101',
            'status_huni' => 'Dihuni',
        ]);
        $eligiblePath = $this->fakePngFile('old_lunas.png')->store('bacaan_meters', 'public');
        $bacaanEligible = BacaanMeter::query()->create([
            'unit_id' => $unitEligible->id,
            'user_id' => $petugas->id,
            'foto_meter' => $eligiblePath,
            'bulan' => $expiredDate->month,
            'tahun' => $expiredDate->year,
            'angka_meter_bulanlalu' => 100,
            'angka_meter' => 112,
            'status_verifikasi' => 'valid',
            'confidence_score' => 95,
        ]);
        Tagihan::query()->create([
            'unit_id' => $unitEligible->id,
            'bacaan_meter_id' => $bacaanEligible->id,
            'tarif_id' => $tarif->id,
            'priode' => $expiredDate->format('Y-m'),
            'volume_pemakaian' => 12,
            'total_tagihan' => 37000,
            'status_bayar' => 'lunas',
            'tgl_terbit' => $expiredDate->copy()->startOfMonth(),
            'tgl_jatuh_tempo' => $expiredDate->copy()->addDays(20),
        ]);

        // 2. > 6 bulan, valid, BELUM LUNAS -> HARUS TETAP AMAN
        $unitUnpaid = UnitHunian::query()->create([
            'blok_id' => $blok->id,
            'nomor_rumah' => 'B-02',
            'nama_pemilik' => 'Warga Menunggak',
            'nomor_wa' => '081200000102',
            'status_huni' => 'Dihuni',
        ]);
        $unpaidPath = $this->fakePngFile('old_unpaid.png')->store('bacaan_meters', 'public');
        $bacaanUnpaid = BacaanMeter::query()->create([
            'unit_id' => $unitUnpaid->id,
            'user_id' => $petugas->id,
            'foto_meter' => $unpaidPath,
            'bulan' => $expiredDate->month,
            'tahun' => $expiredDate->year,
            'angka_meter_bulanlalu' => 50,
            'angka_meter' => 65,
            'status_verifikasi' => 'valid',
            'confidence_score' => 94,
        ]);
        Tagihan::query()->create([
            'unit_id' => $unitUnpaid->id,
            'bacaan_meter_id' => $bacaanUnpaid->id,
            'tarif_id' => $tarif->id,
            'priode' => $expiredDate->format('Y-m'),
            'volume_pemakaian' => 15,
            'total_tagihan' => 46000,
            'status_bayar' => 'belum_lunas',
            'tgl_terbit' => $expiredDate->copy()->startOfMonth(),
            'tgl_jatuh_tempo' => $expiredDate->copy()->addDays(20),
        ]);

        // 3. > 6 bulan, masih ter_flag -> HARUS TETAP AMAN
        $unitTerflag = UnitHunian::query()->create([
            'blok_id' => $blok->id,
            'nomor_rumah' => 'B-03',
            'nama_pemilik' => 'Warga Terflag',
            'nomor_wa' => '081200000103',
            'status_huni' => 'Dihuni',
        ]);
        $terflagPath = $this->fakePngFile('old_terflag.png')->store('bacaan_meters', 'public');
        BacaanMeter::query()->create([
            'unit_id' => $unitTerflag->id,
            'user_id' => $petugas->id,
            'foto_meter' => $terflagPath,
            'bulan' => $expiredDate->month,
            'tahun' => $expiredDate->year,
            'angka_meter_bulanlalu' => 10,
            'angka_meter' => 90,
            'status_verifikasi' => 'ter_flag',
            'confidence_score' => 65,
        ]);

        // 4. Baru 2 bulan lalu (valid + lunas) -> HARUS TETAP AMAN
        $unitRecent = UnitHunian::query()->create([
            'blok_id' => $blok->id,
            'nomor_rumah' => 'B-04',
            'nama_pemilik' => 'Warga Dua Bulan Lalu',
            'nomor_wa' => '081200000104',
            'status_huni' => 'Dihuni',
        ]);
        $recentPath = $this->fakePngFile('recent_lunas.png')->store('bacaan_meters', 'public');
        $bacaanRecent = BacaanMeter::query()->create([
            'unit_id' => $unitRecent->id,
            'user_id' => $petugas->id,
            'foto_meter' => $recentPath,
            'bulan' => $recentDate->month,
            'tahun' => $recentDate->year,
            'angka_meter_bulanlalu' => 200,
            'angka_meter' => 210,
            'status_verifikasi' => 'valid',
            'confidence_score' => 98,
        ]);
        Tagihan::query()->create([
            'unit_id' => $unitRecent->id,
            'bacaan_meter_id' => $bacaanRecent->id,
            'tarif_id' => $tarif->id,
            'priode' => $recentDate->format('Y-m'),
            'volume_pemakaian' => 10,
            'total_tagihan' => 31000,
            'status_bayar' => 'lunas',
            'tgl_terbit' => $recentDate->copy()->startOfMonth(),
            'tgl_jatuh_tempo' => $recentDate->copy()->addDays(20),
        ]);

        // 5. Data historis 2 bulan lalu tanpa foto (sample_meter.jpg) -> TAMPIL RAPI
        $unitHistoris = UnitHunian::query()->create([
            'blok_id' => $blok->id,
            'nomor_rumah' => 'B-05',
            'nama_pemilik' => 'Warga Historis',
            'nomor_wa' => '081200000105',
            'status_huni' => 'Dihuni',
        ]);
        $bacaanHistoris = BacaanMeter::query()->create([
            'unit_id' => $unitHistoris->id,
            'user_id' => $petugas->id,
            'foto_meter' => 'sample_meter.jpg',
            'bulan' => $recentDate->month,
            'tahun' => $recentDate->year,
            'angka_meter_bulanlalu' => 40,
            'angka_meter' => 50,
            'status_verifikasi' => 'valid',
            'confidence_score' => 95,
        ]);

        $this->actingAs($admin)->get(route('admin.master'))
            ->assertOk()
            ->assertSee('1 arsip siap dibersihkan');

        $this->artisan('app:cleanup-meter-photos --dry-run')->assertSuccessful();

        $this->actingAs($admin)
            ->post(route('admin.master.cleanup-photos'), ['tab' => 'unit'])
            ->assertRedirect(route('admin.master', ['tab' => 'unit']))
            ->assertSessionHas('success');

        $bacaanEligible->refresh();
        $this->assertSame(MeterPhotoStorageService::ARCHIVED_MARKER, $bacaanEligible->foto_meter);
        Storage::disk('public')->assertMissing($eligiblePath);

        Storage::disk('public')->assertExists($unpaidPath);
        Storage::disk('public')->assertExists($terflagPath);
        Storage::disk('public')->assertExists($recentPath);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $admin->id,
        ]);
        $this->assertStringContainsString(
            'Membersihkan arsip foto meteran',
            (string) AuditLog::query()->latest('id')->first()?->aktivitas
        );

        $this->actingAs($petugas)
            ->get(route('petugas.riwayat.show', $bacaanEligible->id))
            ->assertOk()
            ->assertSee('Foto arsip telah dibersihkan untuk efisiensi penyimpanan');

        $this->actingAs($petugas)
            ->get(route('petugas.riwayat.show', $bacaanHistoris->id))
            ->assertOk()
            ->assertSee('Data historis awal')
            ->assertDontSee('sample_meter.jpg');

        $this->actingAs($admin)->get(route('admin.terflag'))->assertOk();
    }

    public function test_valid_unit_cannot_be_re_uploaded_or_overwritten_in_same_month(): void
    {
        Storage::fake('public');

        $petugas = User::factory()->create();
        $petugas->assignRole('petugas');

        $blok = BlokHunian::query()->create(['nama_blok' => 'Blok F']);
        $unit = UnitHunian::query()->create([
            'blok_id' => $blok->id,
            'nomor_rumah' => 'F-20',
            'nama_pemilik' => 'Warga F 20',
            'nomor_wa' => '081200000220',
            'status_huni' => 'Dihuni',
            'latitude' => -4.007468,
            'longitude' => 119.661131,
            'radius_toleransi' => 50,
        ]);

        $now = now();
        $existingPath = $this->fakePngFile('already_valid.png')->store('bacaan_meters', 'public');

        $bacaan = BacaanMeter::query()->create([
            'unit_id' => $unit->id,
            'user_id' => $petugas->id,
            'foto_meter' => $existingPath,
            'bulan' => $now->month,
            'tahun' => $now->year,
            'angka_meter_bulanlalu' => 100,
            'angka_meter' => 115,
            'status_verifikasi' => 'valid',
            'confidence_score' => 97,
        ]);

        $response = $this->actingAs($petugas)
            ->from(route('petugas.pindai', ['blok_id' => $blok->id, 'unit_id' => $unit->id]))
            ->post(route('petugas.pindai.store'), [
                'unit_id' => $unit->id,
                'angka_meter' => 140,
                'foto_meter' => $this->fakePngFile('new_attempt.png'),
                'latitude' => -4.007468,
                'longitude' => 119.661131,
                'confidence_score' => 95,
                'is_ocr_corrected' => '0',
            ]);

        $response->assertRedirect(route('petugas.pindai', ['blok_id' => $blok->id, 'unit_id' => $unit->id]));
        $response->assertSessionHas('error');
        $this->assertStringContainsString('sudah tercatat pada bulan ini', (string) session('error'));

        $bacaan->refresh();
        $this->assertSame(115, (int) $bacaan->angka_meter);
        $this->assertSame($existingPath, $bacaan->foto_meter);
        Storage::disk('public')->assertExists($existingPath);
        $this->assertSame(1, BacaanMeter::query()->where('unit_id', $unit->id)->count());
    }

    private function fakePngFile(string $filename): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            $filename,
            (string) base64_decode(self::SAMPLE_PNG_BASE64, true)
        );
    }
}
