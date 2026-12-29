<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class PrivatkanBerkasCommand extends Command
{
    private const FOLDER = ['bacaan_meters', 'bukti_transfer', 'meter-photos'];

    protected $signature = 'app:privatkan-berkas';

    protected $description = 'Pindahkan foto meter dan bukti transfer dari folder publik ke folder privat';

    public function handle(): int
    {
        $publik = Storage::disk('public');
        $privat = Storage::disk('local');
        $dipindah = 0;
        $gagal = 0;

        foreach (self::FOLDER as $folder) {
            foreach ($publik->allFiles($folder) as $path) {
                // Berkas lama hanya dihapus setelah salinannya terbukti identik
                if (! $privat->exists($path)) {
                    $privat->put($path, $publik->get($path));
                }

                if ($privat->exists($path) && $privat->checksum($path) === $publik->checksum($path)) {
                    $publik->delete($path);
                    $dipindah++;
                } else {
                    $this->error("Tidak dipindah (isi berbeda atau gagal disalin): {$path}");
                    $gagal++;
                }
            }
        }

        $this->info("{$dipindah} berkas dipindah ke folder privat, {$gagal} gagal.");

        return $gagal === 0 ? self::SUCCESS : self::FAILURE;
    }
}
