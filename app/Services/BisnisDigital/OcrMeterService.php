<?php

namespace App\Services\BisnisDigital;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Konsentrasi Bisnis Digital (Asdianto)
 * Fokus: Akuisisi Data Lapangan via OCR Google Cloud Vision API, Validasi GPS,
 * dan Evaluasi Anomali (Exception-Based Review).
 */
class OcrMeterService
{
    /**
     * Koordinat default pusat Perumahan Grand Sulawesi (-4.007468, 119.661131).
     */
    public const DEFAULT_LATITUDE = -4.007468;

    public const DEFAULT_LONGITUDE = 119.661131;

    /**
     * Radius toleransi maksimum lokasi petugas dari titik pusat kawasan (meter).
     */
    public const MAX_GPS_RADIUS_METERS = 700.0;

    /**
     * Ambang batas minimum confidence score OCR (%) agar tidak di-flag.
     */
    private const MIN_OCR_CONFIDENCE = 70.0;

    /**
     * Daftar lokasi default kawasan/demo resmi yang diizinkan saat unit belum memiliki koordinat spesifik.
     *
     * @var array<int, array{name: string, lat: float, lng: float, radius_meters: float}>
     */
    private const DEFAULT_GEOFENCE_LOCATIONS = [
        [
            'name' => 'Perumahan Grand Sulawesi Parepare',
            'lat' => self::DEFAULT_LATITUDE,
            'lng' => self::DEFAULT_LONGITUDE,
            'radius_meters' => self::MAX_GPS_RADIUS_METERS,
        ],
        [
            'name' => 'Kos Tini',
            'lat' => -4.030917,
            'lng' => 119.627453,
            'radius_meters' => self::MAX_GPS_RADIUS_METERS,
        ],
        [
            'name' => 'ITH Kampus 2',
            'lat' => -4.0275475,
            'lng' => 119.629935,
            'radius_meters' => self::MAX_GPS_RADIUS_METERS,
        ],
        [
            'name' => 'Putri Home Stay',
            'lat' => -4.0287875,
            'lng' => 119.6274844,
            'radius_meters' => self::MAX_GPS_RADIUS_METERS,
        ],
    ];

    /**
     * Mengambil konfigurasi domain lokasi (Geofence) area Perumahan Grand Sulawesi & titik resmi terdaftar.
     *
     * @return array{
     *     center_lat: float,
     *     center_lng: float,
     *     radius_meters: float,
     *     locations: array<int, array{name: string, lat: float, lng: float, radius_meters: float}>
     * }
     */
    public function getGeofenceConfig(): array
    {
        $centerLat = (float) config('services.geofence.center_lat', self::DEFAULT_LATITUDE);
        $centerLng = (float) config('services.geofence.center_lng', self::DEFAULT_LONGITUDE);
        $defaultRadius = (float) config('services.geofence.radius_meters', self::MAX_GPS_RADIUS_METERS);
        $configuredLocations = config('services.geofence.locations');

        $rawLocations = is_array($configuredLocations) && $configuredLocations !== []
            ? $configuredLocations
            : self::DEFAULT_GEOFENCE_LOCATIONS;

        $locations = [];
        foreach ($rawLocations as $loc) {
            if (! is_array($loc) || ! isset($loc['lat'], $loc['lng'])) {
                continue;
            }
            $locations[] = [
                'name' => (string) ($loc['name'] ?? 'Lokasi Terdaftar'),
                'lat' => (float) $loc['lat'],
                'lng' => (float) $loc['lng'],
                'radius_meters' => (float) (($loc['radius_meters'] ?? 0) > 0 ? $loc['radius_meters'] : $defaultRadius),
            ];
        }

        if ($locations === []) {
            $locations[] = [
                'name' => 'Perumahan Grand Sulawesi Parepare',
                'lat' => $centerLat,
                'lng' => $centerLng,
                'radius_meters' => $defaultRadius,
            ];
        }

        return [
            'center_lat' => $centerLat,
            'center_lng' => $centerLng,
            'radius_meters' => $defaultRadius,
            'locations' => $locations,
        ];
    }

    /**
     * Mengambil daftar API key Gemini aktif secara berurutan (utama + cadangan 2, 3, dst).
     *
     * @return array<int, string>
     */
    public function getGeminiApiKeys(): array
    {
        $candidates = [
            (string) config('services.gemini.api_key', ''),
            (string) config('services.gemini.api_key_2', ''),
            (string) config('services.gemini.api_key_3', ''),
        ];

        $extra = config('services.gemini.api_keys', '');
        if (is_array($extra)) {
            foreach ($extra as $item) {
                $candidates[] = (string) $item;
            }
        } elseif (is_string($extra) && trim($extra) !== '') {
            foreach (explode(',', $extra) as $item) {
                $candidates[] = $item;
            }
        }

        $keys = [];
        foreach ($candidates as $candidate) {
            $trimmed = trim($candidate);
            if ($trimmed !== '' && ! in_array($trimmed, $keys, true)) {
                $keys[] = $trimmed;
            }
        }

        return $keys;
    }

    /**
     * Memeriksa apakah terdapat API Key AI (Gemini atau Google Vision) yang aktif.
     */
    public function hasActiveAiKey(): bool
    {
        return $this->getGeminiApiKeys() !== []
            || (string) config('services.google_vision.api_key', '') !== '';
    }

    /**
     * Mendapatkan nama provider AI yang sedang aktif.
     */
    public function getActiveAiProvider(): string
    {
        if ($this->getGeminiApiKeys() !== []) {
            return 'Gemini AI Vision';
        }
        if ((string) config('services.google_vision.api_key', '') !== '') {
            return 'Google Cloud Vision';
        }

        return 'Manual';
    }

    /**
     * Mengompres citra foto meteran agar ukuran pengiriman ke AI ringan sekaligus menjaga
     * ketajaman seluruh digit roller meteran air.
     */
    public function optimizeImageForAi(string $binaryData): string
    {
        if (strlen($binaryData) < 600000) {
            return $binaryData;
        }

        try {
            if (! extension_loaded('gd')) {
                return $binaryData;
            }

            $src = @imagecreatefromstring($binaryData);
            if (! $src) {
                return $binaryData;
            }

            $w = imagesx($src);
            $h = imagesy($src);
            $maxDim = 1600;

            if ($w > $maxDim || $h > $maxDim) {
                if ($w > $h) {
                    $newW = $maxDim;
                    $newH = (int) round(($h * $maxDim) / $w);
                } else {
                    $newH = $maxDim;
                    $newW = (int) round(($w * $maxDim) / $h);
                }

                $dst = imagecreatetruecolor($newW, $newH);
                imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $w, $h);
                imagedestroy($src);
                $src = $dst;
            }

            ob_start();
            imagejpeg($src, null, 85);
            $compressed = ob_get_clean();
            imagedestroy($src);

            return $compressed ?: $binaryData;
        } catch (\Throwable) {
            return $binaryData;
        }
    }

    /**
     * Mengekstrak angka meteran dan confidence score dari berkas gambar
     * menggunakan Gemini AI Vision API (Free Tier) dengan fallback ke Google Cloud Vision atau manual.
     *
     * @return array{success: bool, suggested_digits: ?int, raw_text: string, confidence_score: float, provider: string, message: string}
     */
    public function extractMeterFromImage(string $imageBinaryOrBase64, bool $isBase64 = false): array
    {
        if (! $isBase64) {
            $imageBinaryOrBase64 = $this->optimizeImageForAi($imageBinaryOrBase64);
            $base64Image = base64_encode($imageBinaryOrBase64);
        } else {
            $base64Image = $imageBinaryOrBase64;
        }

        // 1. Prioritaskan Google Gemini AI Vision dengan rotasi multi API Key (utama -> cadangan 2 -> cadangan 3...)
        $geminiKeys = $this->getGeminiApiKeys();
        $geminiResult = null;

        if ($geminiKeys !== []) {
            $geminiResult = $this->extractViaGeminiWithRotation($base64Image, $geminiKeys);
            if ($geminiResult['success']) {
                return $geminiResult;
            }
        }

        // 2. Fallback ke Google Cloud Vision OCR jika dikonfigurasi
        $googleVisionKey = (string) config('services.google_vision.api_key', '');
        if ($googleVisionKey !== '') {
            $googleResult = $this->extractViaGoogleVision($base64Image, $googleVisionKey);
            if ($googleResult['success']) {
                return $googleResult;
            }
        }

        // 3. Fallback jika tidak ada API key atau keduanya gagal
        $message = $geminiKeys !== []
            ? ($geminiResult['message'] ?? 'AI Gemini gagal membaca meteran. Silakan input manual.')
            : 'API Key AI Gemini belum diatur di file .env (GEMINI_API_KEY). Silakan masukkan angka meteran secara manual.';

        return [
            'success' => false,
            'suggested_digits' => null,
            'raw_text' => '',
            'confidence_score' => 0.0,
            'provider' => $geminiKeys !== [] ? 'gemini' : ($googleVisionKey !== '' ? 'google_vision' : 'none'),
            'message' => $message,
        ];
    }

    /**
     * Mengekstrak angka meteran menggunakan Google Gemini AI Vision (Multimodal AI).
     *
     * @return array{success: bool, suggested_digits: ?int, raw_text: string, confidence_score: float, provider: string, message: string}
     */
    public function extractViaGeminiVision(string $base64Image, string $apiKey, ?string $fallbackModel = null): array
    {
        return $this->extractViaGeminiWithRotation($base64Image, [$apiKey], $fallbackModel);
    }

    /**
     * Menjalankan pembacaan Gemini AI Vision dengan rotasi multi API Key dan fallback model.
     *
     * @param  array<int, string>  $apiKeys
     * @return array{success: bool, suggested_digits: ?int, raw_text: string, confidence_score: float, provider: string, message: string}
     */
    private function extractViaGeminiWithRotation(string $base64Image, array $apiKeys, ?string $overrideModel = null): array
    {
        $models = $this->getGeminiModels($overrideModel);
        $lastFailure = [
            'success' => false,
            'suggested_digits' => null,
            'raw_text' => '',
            'confidence_score' => 0.0,
            'provider' => 'gemini',
            'message' => 'OCR gagal membaca angka, silakan input manual',
        ];

        $mulai = microtime(true);

        foreach ($models as $model) {
            foreach ($this->prioritizeAvailableKeys($apiKeys, $model) as $entry) {
                // Batasi total waktu tunggu agar petugas tidak menunggu semua cadangan saat jaringan buruk
                if (microtime(true) - $mulai > 30) {
                    return $lastFailure;
                }
                $attempt = $this->requestGeminiVisionOnce($base64Image, $entry['key'], $model);
                $lastFailure = $attempt['result'];

                if ($attempt['result']['success'] || $attempt['unreadable']) {
                    return $attempt['result'];
                }

                $this->markKeyCooldown($entry['key'], $model, $attempt['http_status']);

                Log::warning('Gemini OCR beralih ke cadangan karena percobaan gagal.', [
                    'key_slot' => $entry['slot'],
                    'model' => $model,
                    'http_status' => $attempt['http_status'],
                    'error_detail' => $attempt['error_detail'],
                ]);

                // Model tidak ditemukan (404) berlaku untuk semua key: langsung lanjut ke model cadangan
                if ($attempt['http_status'] === 404) {
                    break;
                }
            }
        }

        return $lastFailure;
    }

    /**
     * Mengurutkan API key agar key sehat dicoba lebih dulu sebelum key yang sedang cooldown.
     *
     * @param  array<int, string>  $apiKeys
     * @return array<int, array{slot: int, key: string}>
     */
    private function prioritizeAvailableKeys(array $apiKeys, string $model): array
    {
        $ready = [];
        $cooledDown = [];

        foreach ($apiKeys as $index => $apiKey) {
            $entry = ['slot' => $index + 1, 'key' => $apiKey];
            if ($this->isKeyInCooldown($apiKey, $model)) {
                $cooledDown[] = $entry;
            } else {
                $ready[] = $entry;
            }
        }

        return array_merge($ready, $cooledDown);
    }

    private function isKeyInCooldown(string $apiKey, string $model): bool
    {
        try {
            return Cache::has($this->geminiCooldownCacheKey($apiKey, $model));
        } catch (\Throwable) {
            return false;
        }
    }

    private function markKeyCooldown(string $apiKey, string $model, ?int $httpStatus): void
    {
        $seconds = match ($httpStatus) {
            429 => 60,
            401, 403 => 300,
            default => 0,
        };

        if ($seconds <= 0) {
            return;
        }

        try {
            Cache::put($this->geminiCooldownCacheKey($apiKey, $model), true, $seconds);
        } catch (\Throwable) {
            // Abaikan error cache agar alur OCR cadangan tetap berjalan
        }
    }

    private function geminiCooldownCacheKey(string $apiKey, string $model): string
    {
        return 'ocr_gemini_cooldown_'.sha1($model.'|'.$apiKey);
    }

    /**
     * Mengambil daftar model Gemini secara berurutan (primer lalu model cadangan).
     *
     * @return array<int, string>
     */
    private function getGeminiModels(?string $overrideModel = null): array
    {
        $primary = trim((string) ($overrideModel ?: config('services.gemini.model', 'gemini-3.5-flash-lite')));
        $fallback = trim((string) config('services.gemini.fallback_model', 'gemini-3.5-flash'));

        $models = [];
        foreach ([$primary, $fallback] as $model) {
            if ($model !== '' && ! in_array($model, $models, true)) {
                $models[] = $model;
            }
        }

        return $models !== [] ? $models : ['gemini-3.5-flash-lite'];
    }

    /**
     * Melakukan satu kali request OCR ke endpoint Gemini API untuk pasangan key & model tertentu.
     *
     * @return array{
     *     result: array{success: bool, suggested_digits: ?int, raw_text: string, confidence_score: float, provider: string, message: string},
     *     http_status: ?int,
     *     unreadable: bool,
     *     error_detail: ?string
     * }
     */
    private function requestGeminiVisionOnce(string $base64Image, string $apiKey, string $model): array
    {
        $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent";

        $prompt = "Baca stand meter air pada foto.\n".
            "Jendela roller biasanya berisi 5 kotak berlatar HITAM (m³, inilah stand meter), dan sering langsung disambung kotak/angka MERAH di kanannya (liter, BUKAN stand meter). Perhatikan warna latar tiap kotak. Abaikan jarum dial, nomor seri, dan semua teks atau angka lain di luar jendela. Jika foto tidak memuat meteran, anggap angka utama yang paling besar sebagai kotak hitam.\n".
            "Tulis isi tiap kotak satu per satu dari kiri ke kanan: \"kotak\" hanya kotak hitam termasuk nol di depan, \"merah\" kotak merah (kosongkan bila tidak ada). Jangan menambah, mengulang, atau melewatkan digit. Roller yang berada di antara dua angka: ambil angka yang akan ditinggalkan (yang lebih kecil; antara 9 dan 0 ambil 9). Perhatikan pasangan mirip: 3/8, 5/6, 1/7, 0/8, 6/8. Kotak yang tidak bisa dipastikan ditulis \"?\".\n".
            "\"digits\" adalah bilangan dari \"kotak\" saja. confidence (0-100): semua digit jelas = 85-98; ada digit yang meragukan = 50-68; tidak ada angka terbaca = digits null & confidence 0.\n".
            'Balas JSON murni: {"kotak":["0","0","7","2","4"],"merah":["3","1","5"],"digits":724,"confidence":95}';

        $generationConfig = [
            'temperature' => 0,
            'maxOutputTokens' => 256,
            'response_mime_type' => 'application/json',
        ];

        if (str_contains($model, '3.')) {
            $generationConfig['thinkingConfig'] = ['thinkingLevel' => 'minimal'];
        } elseif (str_contains($model, '2.5')) {
            $generationConfig['thinkingConfig'] = ['thinkingBudget' => 0];
        }

        try {
            $response = Http::connectTimeout(3)
                ->timeout(12)
                ->withHeaders([
                    'x-goog-api-key' => $apiKey,
                ])
                ->withOptions([
                    'force_ip_resolve' => 'v4',
                ])
                ->post($endpoint, [
                    'contents' => [
                        [
                            'parts' => [
                                ['text' => $prompt],
                                [
                                    'inline_data' => [
                                        'mime_type' => 'image/jpeg',
                                        'data' => $base64Image,
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'generationConfig' => $generationConfig,
                ]);

            if (! $response->successful()) {
                $status = $response->status();
                $errBody = $response->json();
                $errMsg = (string) data_get($errBody, 'error.message', 'Gagal menghubungi Gemini API');

                return [
                    'result' => [
                        'success' => false,
                        'suggested_digits' => null,
                        'raw_text' => '',
                        'confidence_score' => 0.0,
                        'provider' => 'gemini',
                        'message' => $this->friendlyGeminiErrorMessage($status),
                    ],
                    'http_status' => $status,
                    'unreadable' => false,
                    'error_detail' => "HTTP {$status}: {$errMsg}",
                ];
            }

            $payload = $response->json();
            $textResponse = (string) data_get($payload, 'candidates.0.content.parts.0.text', '');

            // Bersihkan jika ada bungkus markdown ```json
            $cleaned = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($textResponse));
            $data = json_decode($cleaned, true);

            if (! is_array($data)) {
                $fallbackDigits = $this->filterMeterDigits($textResponse);
                if ($fallbackDigits !== null) {
                    return [
                        'result' => [
                            'success' => true,
                            'suggested_digits' => $fallbackDigits,
                            'raw_text' => (string) $fallbackDigits,
                            // Jawaban AI rusak/terpotong: angkanya belum bisa dipercaya, wajib dicek.
                            'confidence_score' => 50.0,
                            'provider' => 'gemini',
                            'message' => 'Angka berhasil dideteksi.',
                        ],
                        'http_status' => 200,
                        'unreadable' => false,
                        'error_detail' => null,
                    ];
                }
            }

            if (! is_array($data) || ! isset($data['digits']) || $data['digits'] === null || (isset($data['confidence']) && (float) $data['confidence'] <= 0)) {
                return [
                    'result' => [
                        'success' => false,
                        'suggested_digits' => null,
                        'raw_text' => (string) ($data['raw_text'] ?? $textResponse),
                        'confidence_score' => 0.0,
                        'provider' => 'gemini',
                        'message' => 'OCR gagal membaca angka, silakan input manual',
                    ],
                    'http_status' => 200,
                    'unreadable' => true,
                    'error_detail' => null,
                ];
            }

            $digits = (int) $data['digits'];
            $confidence = isset($data['confidence']) ? (float) $data['confidence'] : 95.0;

            // Cek silang: angka dirakit ulang dari tiap kotak roller. Bila berbeda atau ada
            // kotak yang ragu, confidence diturunkan agar wajib dicek manusia.
            if (is_array($data['kotak'] ?? null) && $data['kotak'] !== []) {
                $rangkaian = implode('', array_map(fn ($k): string => trim((string) $k), $data['kotak']));
                if (! ctype_digit($rangkaian)) {
                    $confidence = min($confidence, 50.0);
                } elseif ((int) $rangkaian !== $digits) {
                    $digits = (int) $rangkaian;
                    $confidence = min($confidence, 60.0);
                }
            }
            // Stand meter rumah tangga maksimal 5 digit; lebih dari itu biasanya angka merah ikut terbaca.
            if ($digits > 99999) {
                $confidence = min($confidence, 60.0);
            }

            $message = 'Angka meteran berhasil dideteksi.';

            if ($confidence > 0 && $confidence < self::MIN_OCR_CONFIDENCE) {
                $message = 'Foto blur/redup/miring — pastikan angka meteran sesuai fisik (akan ditandai Ter-flag jika tidak dikoreksi).';
            }

            return [
                'result' => [
                    'success' => true,
                    'suggested_digits' => $digits,
                    'raw_text' => (string) $digits,
                    'confidence_score' => round($confidence, 2),
                    'provider' => 'gemini',
                    'message' => $message,
                ],
                'http_status' => 200,
                'unreadable' => false,
                'error_detail' => null,
            ];
        } catch (\Throwable $e) {
            $sanitizedError = (string) preg_replace('/([?&]key=)[^&\s]+/i', '$1[REDACTED]', $e->getMessage());

            return [
                'result' => [
                    'success' => false,
                    'suggested_digits' => null,
                    'raw_text' => '',
                    'confidence_score' => 0.0,
                    'provider' => 'gemini',
                    'message' => 'Koneksi ke layanan AI OCR sedang terkendala, silakan input angka meteran secara manual.',
                ],
                'http_status' => null,
                'unreadable' => false,
                'error_detail' => $sanitizedError,
            ];
        }
    }

    private function friendlyGeminiErrorMessage(?int $httpStatus): string
    {
        return match ($httpStatus) {
            429 => 'Kuota AI OCR sedang penuh di semua key cadangan, silakan input angka meteran secara manual.',
            401, 403 => 'Akses API key AI OCR ditolak, silakan input angka meteran secara manual.',
            default => 'Layanan AI OCR sementara tidak tersedia, silakan input angka meteran secara manual.',
        };
    }

    /**
     * Mensimulasikan kesalahan pembacaan digit khas OCR saat kualitas gambar buruk/blur (< 70%)
     * dengan menukar 1-2 digit terakhir ke angka yang mirip secara visual.
     */
    public function simulateLowConfidenceOcrMisread(int $digits): int
    {
        $confusionMap = [
            '0' => '8',
            '1' => '7',
            '2' => '7',
            '3' => '8',
            '4' => '9',
            '5' => '6',
            '6' => '5',
            '7' => '1',
            '8' => '3',
            '9' => '4',
        ];

        $chars = str_split((string) max(0, $digits));
        $len = count($chars);

        if ($len === 0) {
            return $digits;
        }

        // Ubah 1-2 digit di bagian belakang agar tampak seperti salah baca akibat blur
        $positionsToAlter = $len >= 4 ? [$len - 1, $len - 3] : [$len - 1];
        foreach ($positionsToAlter as $pos) {
            $ch = $chars[$pos];
            $chars[$pos] = $confusionMap[$ch] ?? '8';
        }

        return (int) implode('', $chars);
    }

    /**
     * Mengekstrak angka meteran menggunakan Google Cloud Vision (OCR Tradisional).
     *
     * @return array{success: bool, suggested_digits: ?int, raw_text: string, confidence_score: float, provider: string, message: string}
     */
    public function extractViaGoogleVision(string $base64Image, string $apiKey): array
    {
        $endpoint = (string) config('services.google_vision.endpoint', 'https://vision.googleapis.com/v1/images:annotate');

        try {
            $response = Http::connectTimeout(4)
                ->timeout(12)
                ->withHeaders([
                    'x-goog-api-key' => $apiKey,
                ])
                ->post($endpoint, [
                    'requests' => [
                        [
                            'image' => ['content' => $base64Image],
                            'features' => [
                                ['type' => 'TEXT_DETECTION', 'maxResults' => 5],
                            ],
                        ],
                    ],
                ]);

            if (! $response->successful()) {
                return [
                    'success' => false,
                    'suggested_digits' => null,
                    'raw_text' => '',
                    'confidence_score' => 0.0,
                    'provider' => 'google_vision',
                    'message' => 'Layanan Google Cloud Vision tidak dapat dijangkau. Silakan input manual.',
                ];
            }

            $payload = $response->json();
            $rawText = (string) data_get($payload, 'responses.0.fullTextAnnotation.text', data_get($payload, 'responses.0.textAnnotations.0.description', ''));
            $confidence = (float) data_get($payload, 'responses.0.fullTextAnnotation.pages.0.confidence', 0.95) * 100;

            $digits = $this->filterMeterDigits($rawText);

            if ($digits === null) {
                return [
                    'success' => false,
                    'suggested_digits' => null,
                    'raw_text' => $rawText,
                    'confidence_score' => round($confidence, 2),
                    'provider' => 'google_vision',
                    'message' => 'OCR gagal membaca deretan angka pada foto meteran. Silakan ketik manual.',
                ];
            }

            return [
                'success' => true,
                'suggested_digits' => $digits,
                'raw_text' => trim($rawText),
                'confidence_score' => round($confidence, 2),
                'provider' => 'google_vision',
                'message' => 'Angka meteran berhasil diekstraksi oleh Google Cloud Vision OCR.',
            ];
        } catch (\Throwable) {
            return [
                'success' => false,
                'suggested_digits' => null,
                'raw_text' => '',
                'confidence_score' => 0.0,
                'provider' => 'google_vision',
                'message' => 'Terjadi kendala jaringan saat menghubungi Google Cloud Vision. Silakan input manual.',
            ];
        }
    }

    /**
     * Menyaring teks mentah hasil OCR menggunakan regex untuk mengambil angka stand meteran.
     */
    public function filterMeterDigits(string $rawText): ?int
    {
        if (preg_match('/\b(\d{1,7})\b/', $rawText, $matches) === 1) {
            return (int) $matches[1];
        }

        $digitsOnly = preg_replace('/\D+/', '', $rawText);
        if ($digitsOnly !== null && $digitsOnly !== '') {
            return (int) $digitsOnly;
        }

        return null;
    }

    /**
     * Menghitung jarak koordinat GPS petugas terhadap titik unit hunian (atau pusat kawasan) menggunakan rumus Haversine.
     *
     * @return array{is_valid: bool, is_unit_locked: bool, gps_unverified: bool, distance_meters: float, message: string}
     */
    public function validateGpsLocation(
        ?float $latPetugas,
        ?float $lngPetugas,
        ?float $latUnit = null,
        ?float $lngUnit = null,
        ?float $maxRadiusMeters = null
    ): array {
        if ($latPetugas === null || $lngPetugas === null) {
            return [
                'is_valid' => false,
                'is_unit_locked' => false,
                'gps_unverified' => false,
                'distance_meters' => 0.0,
                'message' => 'Peringatan Lokasi: GPS perangkat wajib diaktifkan untuk dapat memotret meteran.',
            ];
        }

        $earthRadius = 6371000.0;
        $hasUnitCoord = ($latUnit !== null && $lngUnit !== null);

        if ($hasUnitCoord) {
            // Validasi presisi unit hunian (default 50 meter)
            $targetLat = (float) $latUnit;
            $targetLng = (float) $lngUnit;
            $maxRadius = $maxRadiusMeters !== null && $maxRadiusMeters > 0 ? (float) $maxRadiusMeters : 50.0;
            $distance = $this->calculateHaversineMeters($latPetugas, $lngPetugas, $targetLat, $targetLng);

            if ($distance <= $maxRadius) {
                return [
                    'is_valid' => true,
                    'is_unit_locked' => true,
                    'gps_unverified' => false,
                    'distance_meters' => $distance,
                    'message' => "Lokasi GPS sesuai ({$distance} m dari unit, batas toleransi {$maxRadius} m).",
                ];
            }

            // Jika petugas berada di salah satu lokasi resmi lain yang berbeda area dengan koordinat unit, tetap izinkan
            $geofence = $this->getGeofenceConfig();
            foreach ($geofence['locations'] as $loc) {
                $locLat = (float) $loc['lat'];
                $locLng = (float) $loc['lng'];
                $locRadius = (float) ($loc['radius_meters'] > 0 ? $loc['radius_meters'] : self::MAX_GPS_RADIUS_METERS);
                $unitToLocDist = $this->calculateHaversineMeters($targetLat, $targetLng, $locLat, $locLng);
                $petugasToLocDist = $this->calculateHaversineMeters($latPetugas, $lngPetugas, $locLat, $locLng);

                if ($unitToLocDist > $locRadius && $petugasToLocDist <= $locRadius) {
                    return [
                        'is_valid' => true,
                        'is_unit_locked' => false,
                        'gps_unverified' => false,
                        'distance_meters' => $petugasToLocDist,
                        'message' => "Lokasi GPS sesuai ({$petugasToLocDist} m dari {$loc['name']}, batas toleransi {$locRadius} m).",
                    ];
                }
            }

            return [
                'is_valid' => false,
                'is_unit_locked' => true,
                'gps_unverified' => false,
                'distance_meters' => $distance,
                'message' => "Lokasi tidak sesuai / di luar radius unit: Anda berjarak {$distance} m dari unit rumah ini (radius toleransi maksimal {$maxRadius} m).",
            ];
        }

        // Unit tanpa koordinat acuan spesifik: valid jika berada di dalam salah satu lokasi resmi terdaftar
        $geofence = $this->getGeofenceConfig();
        $nearestMatch = null;
        $nearestAny = null;

        foreach ($geofence['locations'] as $loc) {
            $targetLat = (float) $loc['lat'];
            $targetLng = (float) $loc['lng'];
            $locRadius = (float) ($loc['radius_meters'] > 0 ? $loc['radius_meters'] : self::MAX_GPS_RADIUS_METERS);
            $distance = $this->calculateHaversineMeters($latPetugas, $lngPetugas, $targetLat, $targetLng);

            if ($nearestAny === null || $distance < $nearestAny['distance']) {
                $nearestAny = [
                    'name' => $loc['name'],
                    'radius' => $locRadius,
                    'distance' => $distance,
                ];
            }

            if ($distance <= $locRadius && ($nearestMatch === null || $distance < $nearestMatch['distance'])) {
                $nearestMatch = [
                    'name' => $loc['name'],
                    'radius' => $locRadius,
                    'distance' => $distance,
                ];
            }
        }

        if ($nearestMatch !== null) {
            return [
                'is_valid' => true,
                'is_unit_locked' => false,
                'gps_unverified' => false,
                'distance_meters' => $nearestMatch['distance'],
                'message' => "Lokasi GPS sesuai ({$nearestMatch['distance']} m dari {$nearestMatch['name']}, batas toleransi {$nearestMatch['radius']} m).",
            ];
        }

        $fallbackDistance = $nearestAny['distance'] ?? 0.0;
        $fallbackName = $nearestAny['name'] ?? 'Perumahan Grand Sulawesi Parepare';
        $fallbackRadius = $nearestAny['radius'] ?? self::MAX_GPS_RADIUS_METERS;

        return [
            'is_valid' => false,
            'is_unit_locked' => false,
            'gps_unverified' => false,
            'distance_meters' => $fallbackDistance,
            'message' => "Lokasi tidak sesuai / di luar radius kawasan Grand Sulawesi: Anda berjarak {$fallbackDistance} m dari titik terdekat ({$fallbackName}, radius toleransi maksimal {$fallbackRadius} m).",
        ];
    }

    /**
     * Menghitung jarak dua koordinat dalam satuan meter menggunakan rumus Haversine.
     */
    private function calculateHaversineMeters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadius = 6371000.0;
        $dLat = deg2rad($lat1 - $lat2);
        $dLng = deg2rad($lng1 - $lng2);

        $a = sin($dLat / 2) * sin($dLat / 2)
            + cos(deg2rad($lat2)) * cos(deg2rad($lat1))
            * sin($dLng / 2) * sin($dLng / 2);

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return round($earthRadius * $c, 2);
    }

    /**
     * Mengevaluasi aturan deteksi anomali otomatis (Exception-Based Review) sesuai SRS FR-004 & Lampiran C:
     * 1. Angka meter baru lebih kecil dari bulan lalu (meter mundur).
     * 2. Confidence score OCR < 70% (dilewati jika petugas sudah memverifikasi/mengoreksi angka fisik).
     * 3. Pemakaian bernilai 0 m³ pada unit hunian aktif (Dihuni) (dilewati jika pencatatan perdana).
     * 4. Lonjakan pemakaian drastis (> 200% rata-rata normal atau > 50 m³).
     *
     * @return array{status_verifikasi: string, catatan_anomali: ?string, pemakaian: float}
     */
    public function evaluateReadingAnomaly(
        float $angkaBulanLalu,
        float $angkaSekarang,
        ?float $confidenceScore = null,
        string $statusHuni = 'Dihuni',
        float $rataRataNormal = 20.0,
        bool $isOcrCorrected = false,
        bool $isFirstReading = false
    ): array {
        // Jika OCR gagal total membaca foto (Confidence 0%), wajib ditandai untuk verifikasi Admin meski diinput manual
        if ($confidenceScore !== null && $confidenceScore <= 0.0) {
            $pemakaianFallback = $isFirstReading ? 0.0 : ($angkaSekarang - $angkaBulanLalu);

            return [
                'status_verifikasi' => 'ter_flag',
                'catatan_anomali' => 'OCR gagal membaca foto (Confidence 0%), input manual perlu tinjauan Admin',
                'pemakaian' => $pemakaianFallback,
            ];
        }

        // Rule OCR confidence rendah berlaku untuk semua bacaan (termasuk pencatatan perdana) jika belum dikoreksi manual
        if (! $isOcrCorrected && $confidenceScore !== null && $confidenceScore < self::MIN_OCR_CONFIDENCE) {
            $pemakaianFallback = $isFirstReading ? 0.0 : ($angkaSekarang - $angkaBulanLalu);

            return [
                'status_verifikasi' => 'ter_flag',
                'catatan_anomali' => "Foto miring/redup, OCR confidence rendah ({$confidenceScore}%)",
                'pemakaian' => $pemakaianFallback,
            ];
        }

        // Jika pencatatan perdana (stand awal / belum ada riwayat bulan lalu)
        if ($isFirstReading) {
            return [
                'status_verifikasi' => 'valid',
                'catatan_anomali' => null,
                'pemakaian' => 0.0,
            ];
        }

        $pemakaian = $angkaSekarang - $angkaBulanLalu;

        if ($pemakaian < 0) {
            return [
                'status_verifikasi' => 'ter_flag',
                'catatan_anomali' => "Angka lebih kecil dari bulan lalu ({$pemakaian} m³)",
                'pemakaian' => $pemakaian,
            ];
        }

        if ($pemakaian == 0.0 && $statusHuni === 'Dihuni') {
            return [
                'status_verifikasi' => 'ter_flag',
                'catatan_anomali' => 'Pemakaian nol pada unit hunian aktif',
                'pemakaian' => 0.0,
            ];
        }

        $batasLonjakan = max($rataRataNormal * 2.0, 50.0);
        if ($pemakaian > $batasLonjakan) {
            return [
                'status_verifikasi' => 'ter_flag',
                'catatan_anomali' => 'Pemakaian melonjak (>200% rata-rata)',
                'pemakaian' => $pemakaian,
            ];
        }

        return [
            'status_verifikasi' => 'valid',
            'catatan_anomali' => null,
            'pemakaian' => $pemakaian,
        ];
    }
}
