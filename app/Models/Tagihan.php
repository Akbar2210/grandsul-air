<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class Tagihan extends Model
{
    public const MIN_BULAN_DENDA = 2;

    public const NOMINAL_DENDA = 10000.0;

    protected $guarded = ['id'];

    /**
     * Hitung selisih bulan antara periode tagihan (YYYY-MM) dan tanggal referensi.
     */
    public static function hitungSelisihBulan(?string $priode, ?Carbon $asOf = null): int
    {
        if (! is_string($priode) || preg_match('/^\d{4}-\d{2}$/', $priode) !== 1) {
            return 0;
        }

        [$billYear, $billMonth] = array_map('intval', explode('-', $priode));
        $ref = ($asOf ?? Carbon::now())->copy();

        return max(0, (($ref->year - $billYear) * 12) + ($ref->month - $billMonth));
    }

    /**
     * Hitung nominal denda keterlambatan berdasarkan aturan 2 bulan tunggakan (Rp 10.000).
     * Contoh: tagihan bulan 10 belum dibayar -> di bulan 12 (selisih 2 bulan) denda Rp 10.000 berlaku.
     */
    public static function hitungDendaUntukPeriode(?string $priode, ?Carbon $asOf = null): float
    {
        return self::hitungSelisihBulan($priode, $asOf) >= self::MIN_BULAN_DENDA
            ? self::NOMINAL_DENDA
            : 0.0;
    }

    /**
     * Denda efektif untuk tagihan ini.
     * Jika sudah lunas, gunakan denda yang tercatat saat pelunasan.
     * Jika belum lunas, terapkan otomatis denda Rp 10.000 bila sudah menunggak >= 2 bulan.
     */
    public function getDendaEfektif(?Carbon $asOf = null): float
    {
        if ($this->status_bayar === 'lunas') {
            return (float) ($this->denda ?? 0);
        }

        return max((float) ($this->denda ?? 0), self::hitungDendaUntukPeriode($this->priode, $asOf));
    }

    /**
     * Total kewajiban tagihan (pokok + denda efektif).
     */
    public function getTotalKewajiban(?Carbon $asOf = null): float
    {
        return (float) $this->total_tagihan + $this->getDendaEfektif($asOf);
    }

    /**
     * Total nominal yang sudah dibayarkan dengan status Sukses pada tagihan ini.
     */
    public function getTotalTerbayar(): float
    {
        if ($this->relationLoaded('pembayarans')) {
            return (float) $this->pembayarans
                ->where('status_pembayaran', 'Sukses')
                ->sum('jumlah_bayar');
        }

        return (float) $this->pembayarans()
            ->where('status_pembayaran', 'Sukses')
            ->sum('jumlah_bayar');
    }

    /**
     * Sisa kewajiban yang masih harus dibayar untuk melunasi tagihan ini.
     */
    public function getSisaKewajiban(?Carbon $asOf = null): float
    {
        if ($this->status_bayar === 'lunas') {
            return 0.0;
        }

        return max(0.0, $this->getTotalKewajiban($asOf) - $this->getTotalTerbayar());
    }

    public function unit()
    {
        return $this->belongsTo(UnitHunian::class, 'unit_id');
    }

    public function bacaanMeter()
    {
        return $this->belongsTo(BacaanMeter::class, 'bacaan_meter_id');
    }

    public function tarif()
    {
        return $this->belongsTo(TarifAir::class, 'tarif_id');
    }

    public function pembayaran()
    {
        return $this->hasOne(Pembayaran::class, 'tagihan_id')->latestOfMany();
    }

    public function pembayarans()
    {
        return $this->hasMany(Pembayaran::class, 'tagihan_id');
    }

    public function digitalSignature()
    {
        return $this->hasOne(DigitalSignature::class, 'tagihan_id');
    }
}
