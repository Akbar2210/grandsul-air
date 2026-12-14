<?php

namespace App\Http\Controllers;

use App\Services\CyberSecurity\QrVerificationService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class VerifikasiNotaController extends Controller
{
    /**
     * Halaman publik hasil scan QR Code nota (tanpa login) untuk memverifikasi keaslian nota pembayaran.
     */
    public function __invoke(Request $request, QrVerificationService $qrVerificationService): View
    {
        $id = $request->query('id');
        $type = $request->query('type');
        $hash = $request->query('hash');
        $sig = $request->query('sig');

        $isValidParams = is_scalar($id)
            && ctype_digit((string) $id)
            && (int) $id > 0
            && is_string($hash)
            && preg_match('/^[a-f0-9]{64}$/i', $hash) === 1
            && is_string($sig)
            && strlen($sig) >= 16
            && strlen($sig) <= 64
            && ($type === null || (is_string($type) && strlen($type) <= 20));

        if (! $isValidParams) {
            return view('verifikasi-nota', [
                'result' => [
                    'is_authentic' => false,
                    'status_label' => 'NOTA TIDAK VALID / PALSU',
                    'reason' => 'Parameter URL QR tidak valid. Parameter verifikasi QR Code (hash SHA-256 dan tanda tangan RSA-2048) tidak lengkap atau tidak valid.',
                    'checks' => [
                        'terdaftar_di_sistem' => false,
                        'tanda_tangan_cocok' => false,
                        'integritas_hash_cocok' => false,
                    ],
                    'data_nota' => null,
                ],
            ]);
        }

        $result = $qrVerificationService->verifyScannedReceipt(
            (int) $id,
            $hash,
            $sig,
            is_string($type) ? $type : null,
            true
        );

        return view('verifikasi-nota', ['result' => $result]);
    }
}
