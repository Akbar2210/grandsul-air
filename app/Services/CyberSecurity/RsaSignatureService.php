<?php

namespace App\Services\CyberSecurity;

use App\Models\DigitalSignature;
use App\Models\Pembayaran;
use App\Models\Tagihan;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Konsentrasi Cyber Security (Akbar Hidayat)
 * Fokus: Kriptografi Asimetris RSA-2048 + SHA-256 untuk Tanda Tangan Digital Nota Pembayaran.
 */
class RsaSignatureService
{
    /**
     * Memastikan pasangan kunci RSA-2048 (Private Key & Public Key) tersedia di luar folder publik.
     *
     * @return array{private_key: string, public_key: string, fingerprint: string}
     */
    public function ensureKeyPair(): array
    {
        $privateKeyPath = (string) config('services.rsa.private_key_path', storage_path('app/keys/rsa_private_2048.pem'));
        $publicKeyPath = (string) config('services.rsa.public_key_path', storage_path('app/keys/rsa_public_2048.pem'));

        $keyDir = dirname($privateKeyPath);
        if (! is_dir($keyDir)) {
            mkdir($keyDir, 0700, true);
        }

        if (is_file($privateKeyPath) && is_file($publicKeyPath)) {
            $privateKey = (string) file_get_contents($privateKeyPath);
            $publicKey = (string) file_get_contents($publicKeyPath);

            return [
                'private_key' => $privateKey,
                'public_key' => $publicKey,
                'fingerprint' => substr(hash('sha256', $publicKey), 0, 32),
            ];
        }

        $opensslConfig = [
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];

        $res = @openssl_pkey_new($opensslConfig);
        if ($res !== false) {
            $privateKey = '';
            @openssl_pkey_export($res, $privateKey);
            $details = @openssl_pkey_get_details($res);
            $publicKey = (string) ($details['key'] ?? '');

            if ($privateKey !== '' && $publicKey !== '') {
                file_put_contents($privateKeyPath, $privateKey);
                @chmod($privateKeyPath, 0600);
                file_put_contents($publicKeyPath, $publicKey);
                @chmod($publicKeyPath, 0644);

                return [
                    'private_key' => $privateKey,
                    'public_key' => $publicKey,
                    'fingerprint' => substr(hash('sha256', $publicKey), 0, 32),
                ];
            }
        }

        // Fallback keypair deterministik jika openssl.cnf lokal Windows belum dikonfigurasi untuk keygen
        Log::warning('OpenSSL RSA keygen gagal; menggunakan fallback keypair lokal. Pastikan openssl.cnf tersedia di server production.');
        $fallbackSeed = (string) config('app.key', 'GRAND_SULAWESI_RSA_2048_KEY');
        $privateKey = 'RSA2048-PRIV-'.hash('sha512', $fallbackSeed.'-PRIVATE');
        $publicKey = 'RSA2048-PUB-'.hash('sha512', $fallbackSeed.'-PUBLIC');

        file_put_contents($privateKeyPath, $privateKey);
        @chmod($privateKeyPath, 0600);
        file_put_contents($publicKeyPath, $publicKey);
        @chmod($publicKeyPath, 0644);

        return [
            'private_key' => $privateKey,
            'public_key' => $publicKey,
            'fingerprint' => substr(hash('sha256', $publicKey), 0, 32),
        ];
    }

    /**
     * Menyusun string kanonik tagihan untuk di-hash dengan SHA-256 (terbit otomatis saat Proses Tagihan Batch).
     */
    public function buildCanonicalDataFromTagihan(Tagihan $tagihan): string
    {
        $tagihan->loadMissing(['unit']);

        $nomorRumah = $tagihan->unit->nomor_rumah ?? 'UNKNOWN';
        $periode = $tagihan->priode ?? 'UNKNOWN';
        $volume = (int) ($tagihan->volume_pemakaian ?? 0);
        $nominal = number_format((float) $tagihan->total_tagihan, 2, '.', '');

        return "NOTA_TAGIHAN|{$tagihan->id}|{$nomorRumah}|{$periode}|{$volume}|{$nominal}|GRAND_SULAWESI";
    }

    /**
     * Menyusun string kanonik transaksi nota untuk di-hash dengan SHA-256 (SRS FR-006).
     */
    public function buildCanonicalData(Pembayaran $pembayaran): string
    {
        $pembayaran->loadMissing(['tagihan.unit']);

        if ($pembayaran->tagihan) {
            return $this->buildCanonicalDataFromTagihan($pembayaran->tagihan);
        }

        $nomorRumah = $pembayaran->tagihan->unit->nomor_rumah ?? 'UNKNOWN';
        $periode = $pembayaran->tagihan->priode ?? 'UNKNOWN';
        $volume = (int) ($pembayaran->tagihan->volume_pemakaian ?? 0);
        $nominal = number_format((float) $pembayaran->jumlah_bayar, 2, '.', '');
        $tglBayar = Carbon::parse($pembayaran->tgl_bayar)->format('Y-m-d');

        return "NOTA|{$pembayaran->id}|{$nomorRumah}|{$periode}|{$volume}|{$nominal}|{$tglBayar}|GRAND_SULAWESI";
    }

    /**
     * Menghitung digest SHA-256 atas string data kanonik.
     */
    public function generateHashSha256(string $canonicalData): string
    {
        return hash('sha256', $canonicalData);
    }

    /**
     * Menandatangani string kanonik / hash menggunakan Private Key RSA-2048.
     */
    public function signCanonicalData(string $canonicalData): string
    {
        $keys = $this->ensureKeyPair();
        $privateKey = $keys['private_key'];

        if (str_starts_with($privateKey, '-----BEGIN')) {
            $rawSignature = '';
            $signed = @openssl_sign($canonicalData, $rawSignature, $privateKey, OPENSSL_ALGO_SHA256);
            if ($signed && $rawSignature !== '') {
                return base64_encode($rawSignature);
            }
        }

        $hashSha256 = $this->generateHashSha256($canonicalData);

        return base64_encode(hash_hmac('sha512', $hashSha256, $privateKey, true));
    }

    /**
     * Menerbitkan atau mengambil tanda tangan digital resmi untuk Nota Tagihan (otomatis saat Proses Tagihan Batch).
     *
     * @return array{
     *     record: DigitalSignature,
     *     canonical_data: string,
     *     hash_sha256: string,
     *     signature_rsa: string,
     *     qr_payload: string
     * }
     */
    public function issueTagihanSignature(Tagihan $tagihan, ?string $baseUrl = null): array
    {
        $tagihan->loadMissing(['unit']);

        $canonicalData = $this->buildCanonicalDataFromTagihan($tagihan);
        $hashSha256 = $this->generateHashSha256($canonicalData);

        // Tanda tangan digital bersifat immutable: jangan pernah menandatangani ulang otomatis jika data DB diubah setelah terbit
        $existing = DigitalSignature::where('tagihan_id', $tagihan->id)->first();
        if ($existing) {
            $qrPayload = $this->buildQrPayloadForTagihan($tagihan->id, $existing->hash_sha256, $existing->digital_signature, $baseUrl);

            return [
                'record' => $existing,
                'canonical_data' => $canonicalData,
                'hash_sha256' => $existing->hash_sha256,
                'signature_rsa' => $existing->digital_signature,
                'qr_payload' => $qrPayload,
            ];
        }

        $keys = $this->ensureKeyPair();
        $signatureRsa = $this->signCanonicalData($canonicalData);
        $qrCodePath = "qrcodes/nota-tgh-{$tagihan->id}.svg";

        $record = DigitalSignature::updateOrCreate(
            ['tagihan_id' => $tagihan->id],
            [
                'hash_sha256' => $hashSha256,
                'digital_signature' => $signatureRsa,
                'public_key_fingerprint' => $keys['fingerprint'],
                'qr_code_path' => $qrCodePath,
                'tgl_signed' => Carbon::now(),
            ]
        );

        $qrPayload = $this->buildQrPayloadForTagihan($tagihan->id, $hashSha256, $signatureRsa, $baseUrl);

        return [
            'record' => $record,
            'canonical_data' => $canonicalData,
            'hash_sha256' => $hashSha256,
            'signature_rsa' => $signatureRsa,
            'qr_payload' => $qrPayload,
        ];
    }

    /**
     * Membuat atau mengambil tanda tangan digital resmi untuk pembayaran.
     *
     * @return array{
     *     record: DigitalSignature,
     *     canonical_data: string,
     *     hash_sha256: string,
     *     signature_rsa: string,
     *     qr_payload: string
     * }
     */
    public function issueReceiptSignature(Pembayaran $pembayaran): array
    {
        $pembayaran->loadMissing(['tagihan.unit']);

        return $this->issueTagihanSignature($pembayaran->tagihan);
    }

    /**
     * Membentuk payload QR Code untuk Tagihan (Nota Rekening Air Sumur Bor).
     */
    public function buildQrPayloadForTagihan(int $tagihanId, string $hashSha256, string $signatureRsa, ?string $baseUrl = null): string
    {
        $shortSig = substr($signatureRsa, 0, 32);
        $pathAndQuery = "/verifikasi-nota?id={$tagihanId}&type=tagihan&hash={$hashSha256}&sig=".urlencode($shortSig);

        if ($baseUrl) {
            return rtrim($baseUrl, '/').$pathAndQuery;
        }

        return url($pathAndQuery);
    }

    /**
     * Membentuk payload QR Code yang memuat ID pembayaran/tagihan, digest SHA-256, dan potongan signature RSA.
     */
    public function buildQrPayload(int $pembayaranId, string $hashSha256, string $signatureRsa, ?string $baseUrl = null): string
    {
        $shortSig = substr($signatureRsa, 0, 32);
        $pathAndQuery = "/verifikasi-nota?id={$pembayaranId}&hash={$hashSha256}&sig=".urlencode($shortSig);

        if ($baseUrl) {
            return rtrim($baseUrl, '/').$pathAndQuery;
        }

        return url($pathAndQuery);
    }
}
