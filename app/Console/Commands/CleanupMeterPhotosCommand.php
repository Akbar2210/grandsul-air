<?php

namespace App\Console\Commands;

use App\Services\BisnisDigital\MeterPhotoStorageService;
use Illuminate\Console\Command;

class CleanupMeterPhotosCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:cleanup-meter-photos {--dry-run : Tampilkan estimasi arsip yang memenuhi syarat tanpa menghapus berkas}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Membersihkan arsip foto meteran berstatus valid & lunas yang melewati batas retensi penyimpanan';

    /**
     * Execute the console command.
     */
    public function handle(MeterPhotoStorageService $photoStorage): int
    {
        $summary = $photoStorage->getArchiveSummary();

        if ($this->option('dry-run')) {
            $this->info("[Dry Run] Retensi aktif: {$summary['retention_months']} bulan (sebelum {$summary['cutoff_label']}).");
            $this->info("[Dry Run] Jumlah arsip foto valid & lunas siap dibersihkan: {$summary['eligible_count']} catatan.");

            return self::SUCCESS;
        }

        $result = $photoStorage->cleanupExpiredArchivePhotos();
        $freed = $photoStorage->formatBytes($result['reclaimed_bytes']);

        $this->info("Pembersihan arsip foto selesai (retensi {$result['retention_months']} bulan).");
        $this->line("- Catatan diperbarui : {$result['cleaned_records']}");
        $this->line("- Berkas foto dihapus: {$result['deleted_files']} ({$freed})");

        return self::SUCCESS;
    }
}
