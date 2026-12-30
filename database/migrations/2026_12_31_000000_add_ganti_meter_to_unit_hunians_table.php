<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Bacaan terakhir di meter lama. Selama bacaan ini masih jadi patokan, angka bulan lalu dianggap 0.
     */
    public function up(): void
    {
        Schema::table('unit_hunians', function (Blueprint $table): void {
            $table->unsignedBigInteger('ganti_meter_bacaan_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('unit_hunians', function (Blueprint $table): void {
            $table->dropColumn('ganti_meter_bacaan_id');
        });
    }
};
