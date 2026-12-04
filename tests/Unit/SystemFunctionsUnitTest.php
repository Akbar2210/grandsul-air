<?php

namespace Tests\Unit;

use App\Models\Tagihan;
use App\Models\TarifAir;
use App\Models\UnitHunian;
use App\Services\BatchProcessing\BatchTagihanService;
use App\Services\BisnisDigital\MeterPhotoStorageService;
use App\Services\BisnisDigital\OcrMeterService;
use App\Services\CyberSecurity\RsaSignatureService;
use Carbon\Carbon;
use Database\Seeders\GrandSulawesiRealDataSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Tests\TestCase;

class SystemFunctionsUnitTest extends TestCase
{
    /**
     * 1. Tagihan::hitungSelisihBulan() -> assertSame()
     */
    public function test_hitung_selisih_bulan_returns_exact_integer_month_difference(): void
    {
        $referensi = Carbon::create(2026, 12, 4);

        $selisih = Tagihan::hitungSelisihBulan('2026-10', $referensi);

        $this->assertSame(2, $selisih);
    }

    /**
     * 2. Tagihan::hitungDendaUntukPeriode() -> assertEquals()
     */
    public function test_hitung_denda_untuk_periode_applies_ten_thousand_at_two_months_overdue(): void
    {
        $referensi = Carbon::create(2026, 12, 4);

        $denda = Tagihan::hitungDendaUntukPeriode('2026-10', $referensi);

        $this->assertEquals(10000.0, $denda);
    }

    /**
     * 3. Tagihan::getDendaEfektif() -> assertGreaterThan()
     */
    public function test_get_denda_efektif_is_greater_than_zero_for_overdue_unpaid_bill(): void
    {
        $tagihan = new Tagihan([
            'priode' => '2026-09',
            'total_tagihan' => 45000.0,
            'denda' => 0.0,
            'status_bayar' => 'belum_lunas',
        ]);
        $referensi = Carbon::create(2026, 12, 4);

        $dendaEfektif = $tagihan->getDendaEfektif($referensi);

        $this->assertGreaterThan(0.0, $dendaEfektif);
    }

    /**
     * 4. MeterPhotoStorageService::eligibleArchivedPhotosQuery() -> assertInstanceOf()
     */
    public function test_eligible_archived_photos_query_returns_eloquent_builder_instance(): void
    {
        $storageService = new MeterPhotoStorageService;
        $referensi = Carbon::create(2026, 12, 4);

        $query = $storageService->eligibleArchivedPhotosQuery($referensi);

        $this->assertInstanceOf(Builder::class, $query);
    }

    /**
     * 5. OcrMeterService::getGeminiApiKeys() -> assertEmpty()
     */
    public function test_get_gemini_api_keys_returns_empty_array_when_no_keys_configured(): void
    {
        config([
            'services.gemini.api_key' => '',
            'services.gemini.api_key_2' => '',
            'services.gemini.api_key_3' => '',
            'services.gemini.api_keys' => '',
        ]);
        $ocrService = new OcrMeterService;

        $keys = $ocrService->getGeminiApiKeys();

        $this->assertEmpty($keys);
    }

    /**
     * 6. BatchTagihanService::hitungTagihanProgresif() -> assertCount()
     */
    public function test_hitung_tagihan_progresif_breaks_volume_into_three_tariff_tiers(): void
    {
        $batchService = new BatchTagihanService(new RsaSignatureService);
        $tiers = new Collection([
            (new TarifAir)->forceFill(['id' => 1, 'blok_konsumsi' => '0 - 10 m³', 'batas_bawah' => 0, 'batas_atas' => 10, 'tarif_per_m3' => 2000]),
            (new TarifAir)->forceFill(['id' => 2, 'blok_konsumsi' => '11 - 20 m³', 'batas_bawah' => 11, 'batas_atas' => 20, 'tarif_per_m3' => 3000]),
            (new TarifAir)->forceFill(['id' => 3, 'blok_konsumsi' => '> 20 m³', 'batas_bawah' => 21, 'batas_atas' => null, 'tarif_per_m3' => 5000]),
        ]);

        $hasil = $batchService->hitungTagihanProgresif(25, $tiers);

        $this->assertCount(3, $hasil['rincian_blok']);
    }

    /**
     * 7. OcrMeterService::filterMeterDigits() -> assertNull()
     */
    public function test_filter_meter_digits_returns_null_when_ocr_text_has_no_numbers(): void
    {
        $ocrService = new OcrMeterService;

        $hasilDigit = $ocrService->filterMeterDigits('TIDAK TERBACA - KABUR');

        $this->assertNull($hasilDigit);
    }

    /**
     * 8. OcrMeterService::validateGpsLocation() -> assertTrue()
     */
    public function test_validate_gps_location_returns_true_when_officer_is_within_unit_radius(): void
    {
        $ocrService = new OcrMeterService;

        $hasilGps = $ocrService->validateGpsLocation(
            latPetugas: -4.007470,
            lngPetugas: 119.661135,
            latUnit: -4.007468,
            lngUnit: 119.661131,
            maxRadiusMeters: 50.0,
        );

        $this->assertTrue($hasilGps['is_valid']);
    }

    /**
     * 9. OcrMeterService::evaluateReadingAnomaly() -> assertArrayHasKey()
     */
    public function test_evaluate_reading_anomaly_includes_anomaly_note_key_when_meter_moves_backward(): void
    {
        $ocrService = new OcrMeterService;

        $hasilEvaluasi = $ocrService->evaluateReadingAnomaly(
            angkaBulanLalu: 1500.0,
            angkaSekarang: 1480.0,
            confidenceScore: 95.0,
            statusHuni: 'Dihuni',
        );

        $this->assertArrayHasKey('catatan_anomali', $hasilEvaluasi);
    }

    /**
     * 10. OcrMeterService::getGeofenceConfig() -> assertIsArray()
     */
    public function test_get_geofence_config_returns_array_structure(): void
    {
        $ocrService = new OcrMeterService;

        $config = $ocrService->getGeofenceConfig();

        $this->assertIsArray($config);
    }

    /**
     * 11. RsaSignatureService::buildCanonicalDataFromTagihan() -> assertStringStartsWith()
     */
    public function test_build_canonical_data_from_tagihan_starts_with_official_prefix(): void
    {
        $rsaService = new RsaSignatureService;
        $tagihan = (new Tagihan)->forceFill([
            'id' => 16,
            'priode' => '2026-12',
            'volume_pemakaian' => 24,
            'total_tagihan' => 81000.0,
        ]);
        $tagihan->setRelation('unit', new UnitHunian(['nomor_rumah' => 'A-16']));

        $canonical = $rsaService->buildCanonicalDataFromTagihan($tagihan);

        $this->assertStringStartsWith('NOTA_TAGIHAN|', $canonical);
    }

    /**
     * 12. RsaSignatureService::generateHashSha256() -> assertMatchesRegularExpression()
     */
    public function test_generate_hash_sha256_matches_64_lowercase_hex_format(): void
    {
        $rsaService = new RsaSignatureService;

        $digest = $rsaService->generateHashSha256('NOTA_TAGIHAN|16|A-16|2026-12|24|81000.00|GRAND_SULAWESI');

        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $digest);
    }

    /**
     * 13. RsaSignatureService::buildQrPayloadForTagihan() -> assertStringContainsString()
     */
    public function test_build_qr_payload_for_tagihan_contains_type_and_hash_query_params(): void
    {
        $rsaService = new RsaSignatureService;
        $hash = str_repeat('a', 64);

        $qrUrl = $rsaService->buildQrPayloadForTagihan(
            tagihanId: 16,
            hashSha256: $hash,
            signatureRsa: 'SIGNATURE_BASE64_SAMPLE_VALUE_1234567890',
            baseUrl: 'https://grandsul-air.web.id',
        );

        $this->assertStringContainsString("type=tagihan&hash={$hash}", $qrUrl);
    }

    /**
     * 14. RsaSignatureService::ensureKeyPair() -> assertFileExists()
     */
    public function test_ensure_key_pair_creates_rsa_public_key_file_on_disk(): void
    {
        $rsaService = new RsaSignatureService;
        $publicKeyPath = (string) config('services.rsa.public_key_path', storage_path('app/keys/rsa_public_2048.pem'));

        $rsaService->ensureKeyPair();

        $this->assertFileExists($publicKeyPath);
    }

    /**
     * 15. GrandSulawesiRealDataSeeder::normalizeNomorRumah() -> assertContains()
     */
    public function test_normalize_nomor_rumah_contains_standardized_unit_code(): void
    {
        $normalized = GrandSulawesiRealDataSeeder::normalizeNomorRumah('A. 30 A');

        $this->assertContains('A-30A', $normalized ?? []);
    }
}
