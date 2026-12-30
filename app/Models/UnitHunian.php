<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UnitHunian extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'latitude' => 'float',
        'longitude' => 'float',
        'radius_toleransi' => 'integer',
    ];

    public function blok()
    {
        return $this->belongsTo(BlokHunian::class, 'blok_id');
    }

    public function bacaanMeters()
    {
        return $this->hasMany(BacaanMeter::class, 'unit_id');
    }

    /**
     * Bacaan sah terakhir unit ini, yaitu patokan untuk pencatatan berikutnya.
     */
    public function bacaanTerakhir(): ?BacaanMeter
    {
        return BacaanMeter::patokanSebelum((int) $this->id, 9999, 1);
    }

    /**
     * Angka "bulan lalu" untuk pencatatan baru: 0 bila meter diganti setelah bacaan patokan.
     */
    public function angkaPatokan(?BacaanMeter $patokan): int
    {
        if (! $patokan || (int) $this->ganti_meter_bacaan_id === (int) $patokan->id) {
            return 0;
        }

        return (int) $patokan->angka_meter;
    }

    public function tagihans()
    {
        return $this->hasMany(Tagihan::class, 'unit_id');
    }

    public function notifikasis()
    {
        return $this->hasMany(Notifikasi::class, 'unit_id');
    }
}
