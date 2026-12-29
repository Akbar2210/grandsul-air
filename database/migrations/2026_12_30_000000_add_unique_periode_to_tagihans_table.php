<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $ganda = DB::table('tagihans')->select('unit_id', 'priode')->groupBy('unit_id', 'priode')->havingRaw('COUNT(*) > 1')->get();

        if ($ganda->isNotEmpty()) {
            throw new RuntimeException('Masih ada tagihan ganda (unit_id/periode): '.$ganda->map(fn ($g) => $g->unit_id.'/'.$g->priode)->implode(', '));
        }

        Schema::table('tagihans', function (Blueprint $table) {
            $table->unique(['unit_id', 'priode']);
        });
    }

    public function down(): void
    {
        Schema::table('tagihans', function (Blueprint $table) {
            // Foreign key unit_id butuh indeksnya sendiri sebelum indeks unik dilepas.
            $table->index('unit_id');
            $table->dropUnique(['unit_id', 'priode']);
        });
    }
};
