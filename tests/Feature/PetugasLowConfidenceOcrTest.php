<?php

namespace Tests\Feature;

use App\Models\BacaanMeter;
use App\Models\BlokHunian;
use App\Models\UnitHunian;
use App\Models\User;
use App\Services\BisnisDigital\OcrMeterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PetugasLowConfidenceOcrTest extends TestCase
{
    use RefreshDatabase;

    public function test_low_confidence_ocr_within_valid_gps_radius_saves_as_ter_flag(): void
    {
        Role::firstOrCreate(['name' => 'petugas']);

        $petugas = User::create([
            'name' => 'Hendra (Petugas Lapangan)',
            'email' => 'petugas1@grandsul.web.id',
            'password' => Hash::make('password'),
            'zona_penugasan' => 'Semua Blok (A, B, C, D, E, F)',
            'is_active' => true,
        ]);
        $petugas->assignRole('petugas');

        $blok = BlokHunian::create(['nama_blok' => 'Blok B']);
        $unit = UnitHunian::create([
            'blok_id' => $blok->id,
            'nomor_rumah' => 'B-07',
            'nama_pemilik' => 'Siti Aminah',
            'nomor_wa' => '081213376984',
            'status_huni' => 'Dihuni',
            'latitude' => -4.007468,
            'longitude' => 119.661131,
            'radius_toleransi' => 50,
        ]);

        // Bacaan bulan lalu (Oktober)
        $lastMonth = now()->subMonthNoOverflow();
        BacaanMeter::create([
            'unit_id' => $unit->id,
            'user_id' => $petugas->id,
            'foto_meter' => 'sample_meter.jpg',
            'bulan' => $lastMonth->month,
            'tahun' => $lastMonth->year,
            'angka_meter_bulanlalu' => 1780,
            'angka_meter' => 1800,
            'status_verifikasi' => 'valid',
            'confidence_score' => 96,
        ]);

        // Simulasikan lokasi petugas ~25 meter dari unit (-4.007468 + 0.000225 ≈ 25m)
        $response = $this->actingAs($petugas)->post(route('petugas.pindai.store'), [
            'unit_id' => $unit->id,
            'angka_meter' => 1820,
            'catatan' => 'Meteran tidak bisa difoto',
            'latitude' => -4.007243,
            'longitude' => 119.661131,
            'confidence_score' => 67,
            'is_ocr_corrected' => '0',
        ]);

        $response->assertRedirect();

        $bacaan = BacaanMeter::where('unit_id', $unit->id)
            ->where('bulan', now()->month)
            ->where('tahun', now()->year)
            ->first();

        $this->assertNotNull($bacaan);
        $this->assertEquals(1820, $bacaan->angka_meter);
        $this->assertEquals('ter_flag', $bacaan->status_verifikasi);
        $this->assertEquals(67.0, (float) $bacaan->confidence_score);
        $this->assertStringContainsString('OCR confidence rendah', (string) $bacaan->catatan_anomali);
    }

    public function test_low_confidence_ocr_on_first_reading_still_saves_as_ter_flag(): void
    {
        Role::firstOrCreate(['name' => 'petugas']);

        $petugas = User::create([
            'name' => 'Hendra (Petugas Lapangan)',
            'email' => 'petugas_first_'.time().'@grandsul.web.id',
            'password' => Hash::make('password'),
            'zona_penugasan' => 'Semua Blok (A, B, C, D, E, F)',
            'is_active' => true,
        ]);
        $petugas->assignRole('petugas');

        $blok = BlokHunian::create(['nama_blok' => 'Blok C']);
        $unit = UnitHunian::create([
            'blok_id' => $blok->id,
            'nomor_rumah' => 'C-01',
            'nama_pemilik' => 'Budi',
            'nomor_wa' => '081234567890',
            'status_huni' => 'Dihuni',
            'latitude' => -4.007468,
            'longitude' => 119.661131,
            'radius_toleransi' => 50,
        ]);

        $response = $this->actingAs($petugas)->post(route('petugas.pindai.store'), [
            'unit_id' => $unit->id,
            'angka_meter' => 12344,
            'catatan' => 'Meteran tidak bisa difoto',
            'latitude' => -4.007243,
            'longitude' => 119.661131,
            'confidence_score' => 67,
            'is_ocr_corrected' => '0',
        ]);

        $response->assertRedirect();

        $bacaan = BacaanMeter::where('unit_id', $unit->id)
            ->where('bulan', now()->month)
            ->where('tahun', now()->year)
            ->first();

        $this->assertNotNull($bacaan);
        $this->assertEquals('ter_flag', $bacaan->status_verifikasi);
        $this->assertStringContainsString('OCR confidence rendah', (string) $bacaan->catatan_anomali);
    }

    public function test_low_confidence_ocr_distorts_digits_to_reflect_blur_misread(): void
    {
        $service = new OcrMeterService;

        $misread = $service->simulateLowConfidenceOcrMisread(12344);
        $this->assertNotEquals(12344, $misread);
        $this->assertSame(12849, $misread);

        $misreadShort = $service->simulateLowConfidenceOcrMisread(1820);
        $this->assertNotEquals(1820, $misreadShort);
        $this->assertSame(1328, $misreadShort);
    }

    public function test_failed_ocr_zero_confidence_with_manual_input_saves_as_ter_flag(): void
    {
        Role::firstOrCreate(['name' => 'petugas']);

        $petugas = User::create([
            'name' => 'Hendra (Petugas Lapangan)',
            'email' => 'petugas_zero_'.time().'@grandsul.web.id',
            'password' => Hash::make('password'),
            'zona_penugasan' => 'Semua Blok (A, B, C, D, E, F)',
            'is_active' => true,
        ]);
        $petugas->assignRole('petugas');

        $blok = BlokHunian::create(['nama_blok' => 'Blok C']);
        $unit = UnitHunian::create([
            'blok_id' => $blok->id,
            'nomor_rumah' => 'C-09',
            'nama_pemilik' => 'Warga C 09',
            'nomor_wa' => '081286849812',
            'status_huni' => 'Dihuni',
            'latitude' => -4.03107348,
            'longitude' => 119.62739768,
            'radius_toleransi' => 500,
        ]);

        $lastMonth = now()->subMonthNoOverflow();
        BacaanMeter::create([
            'unit_id' => $unit->id,
            'user_id' => $petugas->id,
            'foto_meter' => 'sample_meter.jpg',
            'bulan' => $lastMonth->month,
            'tahun' => $lastMonth->year,
            'angka_meter_bulanlalu' => 1680,
            'angka_meter' => 1700,
            'status_verifikasi' => 'valid',
            'confidence_score' => 96,
        ]);

        $response = $this->actingAs($petugas)->post(route('petugas.pindai.store'), [
            'unit_id' => $unit->id,
            'angka_meter' => 1715,
            'catatan' => 'Meteran tidak bisa difoto',
            'latitude' => -4.03107348,
            'longitude' => 119.62739768,
            'confidence_score' => 0,
            'is_ocr_corrected' => '1',
        ]);

        $response->assertRedirect();

        $bacaan = BacaanMeter::where('unit_id', $unit->id)
            ->where('bulan', now()->month)
            ->where('tahun', now()->year)
            ->first();

        $this->assertNotNull($bacaan);
        $this->assertEquals(1715, $bacaan->angka_meter);
        $this->assertEquals('ter_flag', $bacaan->status_verifikasi);
        $this->assertEquals(0.0, (float) $bacaan->confidence_score);
        $this->assertStringContainsString('Confidence 0%', (string) $bacaan->catatan_anomali);
    }

    public function test_ocr_rotates_across_three_gemini_api_keys_when_primary_keys_hit_rate_limit(): void
    {
        Cache::flush();
        config()->set('services.gemini.api_key', 'key-satu');
        config()->set('services.gemini.api_key_2', 'key-dua');
        config()->set('services.gemini.api_key_3', 'key-tiga');
        config()->set('services.gemini.api_keys', null);
        config()->set('services.gemini.model', 'gemini-3.5-flash-lite');
        config()->set('services.gemini.fallback_model', 'gemini-3.5-flash');
        config()->set('services.google_vision.api_key', '');

        Http::fake(function ($request) {
            $apiKeyHeader = (string) ($request->header('x-goog-api-key')[0] ?? '');

            if ($apiKeyHeader === 'key-satu') {
                return Http::response(['error' => ['message' => 'Resource exhausted']], 429);
            }

            if ($apiKeyHeader === 'key-dua') {
                return Http::response(['error' => ['message' => 'Service unavailable']], 503);
            }

            if ($apiKeyHeader === 'key-tiga') {
                return Http::response([
                    'candidates' => [
                        [
                            'content' => [
                                'parts' => [
                                    ['text' => '{"digits":2150,"confidence":96,"raw_text":"2150"}'],
                                ],
                            ],
                        ],
                    ],
                ], 200);
            }

            return Http::response([], 500);
        });

        $service = new OcrMeterService;
        $result = $service->extractMeterFromImage(base64_encode('fake-jpg-binary'), true);

        $this->assertTrue($service->hasActiveAiKey());
        $this->assertSame('Gemini AI Vision', $service->getActiveAiProvider());
        $this->assertSame(['key-satu', 'key-dua', 'key-tiga'], $service->getGeminiApiKeys());
        $this->assertTrue($result['success']);
        $this->assertSame(2150, $result['suggested_digits']);
        $this->assertSame(96.0, $result['confidence_score']);
        $this->assertSame('gemini', $result['provider']);

        Http::assertSentCount(3);

        // Panggilan ke-2 selama cooldown harus melewati key-satu (429) dan langsung coba key-dua -> key-tiga (total +2 request)
        $secondResult = $service->extractMeterFromImage(base64_encode('fake-jpg-binary-2'), true);
        $this->assertTrue($secondResult['success']);
        $this->assertSame(2150, $secondResult['suggested_digits']);
        Http::assertSentCount(5);
    }

    public function test_ocr_returns_friendly_message_when_all_gemini_keys_hit_quota_limit(): void
    {
        Cache::flush();
        config()->set('services.gemini.api_key', 'limit-1');
        config()->set('services.gemini.api_key_2', 'limit-2');
        config()->set('services.gemini.api_key_3', 'limit-3');
        config()->set('services.gemini.api_keys', null);
        config()->set('services.gemini.model', 'gemini-3.5-flash-lite');
        config()->set('services.gemini.fallback_model', 'gemini-3.5-flash');
        config()->set('services.google_vision.api_key', '');

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'error' => ['message' => 'Quota exceeded'],
            ], 429),
        ]);

        $service = new OcrMeterService;
        $result = $service->extractMeterFromImage(base64_encode('fake-jpg-binary'), true);

        $this->assertFalse($result['success']);
        $this->assertNull($result['suggested_digits']);
        $this->assertSame(0.0, $result['confidence_score']);
        $this->assertStringContainsString('Kuota AI OCR sedang penuh', $result['message']);
        Http::assertSentCount(6);
    }

    public function test_ocr_supports_comma_separated_keys_and_stops_early_on_unreadable_photo(): void
    {
        Cache::flush();
        config()->set('services.gemini.api_key', '');
        config()->set('services.gemini.api_key_2', '');
        config()->set('services.gemini.api_key_3', '');
        config()->set('services.gemini.api_keys', 'key-a, key-b, key-c, key-a');
        config()->set('services.google_vision.api_key', '');

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                ['text' => '{"digits":null,"confidence":0,"raw_text":""}'],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $service = new OcrMeterService;
        $result = $service->extractMeterFromImage(base64_encode('unreadable-photo'), true);

        $this->assertSame(['key-a', 'key-b', 'key-c'], $service->getGeminiApiKeys());
        $this->assertFalse($result['success']);
        $this->assertNull($result['suggested_digits']);
        Http::assertSentCount(1);
    }
}
