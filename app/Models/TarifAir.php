<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TarifAir extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'blok_konsumsi',
        'batas_bawah',
        'batas_atas',
        'tarif_per_m3',
    ];

    public function tagihans()
    {
        return $this->hasMany(Tagihan::class, 'tarif_id');
    }
}
