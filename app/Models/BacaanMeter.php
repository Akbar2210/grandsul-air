<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BacaanMeter extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'latitude' => 'float',
        'longitude' => 'float',
        'gps_unverified' => 'boolean',
        'is_ocr_corrected' => 'boolean',
        'confidence_score' => 'float',
    ];

    /**
     * Bacaan terakhir sebelum periode tertentu yang sah dijadikan patokan (bacaan ditolak diabaikan).
     */
    public static function patokanSebelum(int $unitId, int $tahun, int $bulan): ?self
    {
        return self::query()
            ->where('unit_id', $unitId)
            ->where('status_verifikasi', '!=', 'ditolak')
            ->whereRaw('(tahun * 12 + bulan) < ?', [$tahun * 12 + $bulan])
            ->orderByDesc('tahun')
            ->orderByDesc('bulan')
            ->first();
    }

    /**
     * Pemakaian (m³). Angka lalu 0 hanya dianggap stand awal bila unit belum punya bacaan sebelumnya.
     */
    public function pemakaian(): int
    {
        $lalu = (int) $this->angka_meter_bulanlalu;

        if ($lalu <= 0 && ! self::patokanSebelum((int) $this->unit_id, (int) $this->tahun, (int) $this->bulan)) {
            return 0;
        }

        return max(0, (int) $this->angka_meter - $lalu);
    }

    public function unit()
    {
        return $this->belongsTo(UnitHunian::class, 'unit_id');
    }

    public function petugas()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function tagihan()
    {
        return $this->hasOne(Tagihan::class, 'bacaan_meter_id');
    }
}
