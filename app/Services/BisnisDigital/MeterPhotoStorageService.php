<?php

namespace App\Services\BisnisDigital;

use App\Models\BacaanMeter;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class MeterPhotoStorageService
{
    public const ARCHIVED_MARKER = 'archived_cleaned';

    /**
     * Penanda bawaan untuk data historis awal/seeder sebelum kamera aktif digunakan.
     *
     * @var array<int, string>
     */
    public const PLACEHOLDER_FILES = ['sample_meter.jpg', 'sample.jpg'];

    /**
     * Lama penyimpanan arsip foto valid & lunas dalam hitungan bulan.
     */
    public function getRetentionMonths(): int
    {
        return max(1, (int) config('services.meter_photo.retention_months', 6));
    }

    /**
     * Mengklasifikasikan kondisi foto pada bacaan meter agar view tidak menampilkan broken image.
     *
     * @return 'present'|'historical'|'archived'|'missing'
     */
    public function classifyPhotoState(?string $fotoMeter): string
    {
        $path = trim((string) $fotoMeter);

        if ($path === '' || in_array($path, self::PLACEHOLDER_FILES, true)) {
            return 'historical';
        }

        if ($path === self::ARCHIVED_MARKER) {
            return 'archived';
        }

        if ($this->photoFileExists($path)) {
            return 'present';
        }

        return 'missing';
    }

    /**
     * Menghasilkan URL publik foto hanya jika berkas fisiknya benar-benar tersedia.
     */
    public function resolvePublicUrl(?string $fotoMeter): ?string
    {
        if ($this->classifyPhotoState($fotoMeter) !== 'present') {
            return null;
        }

        return asset('storage/'.ltrim((string) $fotoMeter, '/'));
    }

    /**
     * Menyimpan foto unggahan ke disk publik tanpa salinan ganda jika symlink/junction aktif.
     */
    public function storeUploadedPhoto(UploadedFile $file): string
    {
        $fotoPath = $file->store('bacaan_meters', 'public');

        if (! $this->isPublicStorageLinked()) {
            try {
                $sourcePath = storage_path('app/public/'.$fotoPath);
                $destPath = public_path('storage/'.$fotoPath);

                if (file_exists($sourcePath)) {
                    @mkdir(dirname($destPath), 0755, true);
                    @copy($sourcePath, $destPath);
                }
            } catch (\Throwable) {
                // Tetap lanjut memakai disk public Laravel jika copy fallback gagal
            }
        }

        return $fotoPath;
    }

    /**
     * Menghapus berkas foto fisik secara aman apabila tidak lagi dirujuk oleh catatan lain.
     *
     * @return array{deleted: bool, bytes: int}
     */
    public function deletePhotoFiles(?string $fotoMeter, ?int $ignoreBacaanId = null): array
    {
        $path = ltrim(trim((string) $fotoMeter), '/');

        if ($path === '' || in_array($path, self::PLACEHOLDER_FILES, true) || $path === self::ARCHIVED_MARKER) {
            return ['deleted' => false, 'bytes' => 0];
        }

        $stillReferenced = BacaanMeter::query()
            ->where('foto_meter', $fotoMeter)
            ->when($ignoreBacaanId !== null, fn (Builder $query) => $query->where('id', '!=', $ignoreBacaanId))
            ->exists();

        if ($stillReferenced) {
            return ['deleted' => false, 'bytes' => 0];
        }

        $deleted = false;
        $bytes = 0;

        if (Storage::disk('public')->exists($path)) {
            try {
                $bytes += (int) Storage::disk('public')->size($path);
            } catch (\Throwable) {
            }

            if (Storage::disk('public')->delete($path)) {
                $deleted = true;
            }
        }

        $publicMirrorPath = public_path('storage/'.$path);
        if (! $this->isPublicStorageLinked() && is_file($publicMirrorPath)) {
            $bytes += (int) (@filesize($publicMirrorPath) ?: 0);
            if (@unlink($publicMirrorPath)) {
                $deleted = true;
            }
        }

        return ['deleted' => $deleted, 'bytes' => $bytes];
    }

    /**
     * Query foto arsip yang layak dibersihkan (> batas retensi bulan, status valid, tagihan lunas).
     *
     * @return Builder<BacaanMeter>
     */
    public function eligibleArchivedPhotosQuery(?Carbon $referenceDate = null): Builder
    {
        $cutoff = ($referenceDate ? $referenceDate->copy() : Carbon::now())
            ->startOfMonth()
            ->subMonths($this->getRetentionMonths());

        $cutoffPeriod = ($cutoff->year * 12) + $cutoff->month;

        return BacaanMeter::query()
            ->whereRaw('(tahun * 12 + bulan) < ?', [$cutoffPeriod])
            ->where('status_verifikasi', 'valid')
            ->whereNotNull('foto_meter')
            ->where('foto_meter', '!=', '')
            ->whereNotIn('foto_meter', array_merge(self::PLACEHOLDER_FILES, [self::ARCHIVED_MARKER]))
            ->whereHas('tagihan', function (Builder $query): void {
                $query->where('status_bayar', 'lunas');
            });
    }

    /**
     * Ringkasan status arsip foto untuk ditampilkan di panel Admin.
     *
     * @return array{retention_months: int, eligible_count: int, cutoff_label: string}
     */
    public function getArchiveSummary(?Carbon $referenceDate = null): array
    {
        $retentionMonths = $this->getRetentionMonths();
        $cutoff = ($referenceDate ? $referenceDate->copy() : Carbon::now())
            ->startOfMonth()
            ->subMonths($retentionMonths);

        return [
            'retention_months' => $retentionMonths,
            'eligible_count' => $this->eligibleArchivedPhotosQuery($referenceDate)->count(),
            'cutoff_label' => $cutoff->translatedFormat('F Y'),
        ];
    }

    /**
     * Membersihkan berkas foto arsip yang melewati masa retensi tanpa menghapus data angka meteran.
     *
     * @return array{retention_months: int, cleaned_records: int, deleted_files: int, reclaimed_bytes: int}
     */
    public function cleanupExpiredArchivePhotos(?Carbon $referenceDate = null): array
    {
        $cleanedRecords = 0;
        $deletedFiles = 0;
        $reclaimedBytes = 0;

        $this->eligibleArchivedPhotosQuery($referenceDate)
            ->orderBy('id')
            ->chunkById(100, function ($records) use (&$cleanedRecords, &$deletedFiles, &$reclaimedBytes): void {
                foreach ($records as $bacaan) {
                    $result = $this->deletePhotoFiles($bacaan->foto_meter, $bacaan->id);
                    if ($result['deleted']) {
                        $deletedFiles++;
                        $reclaimedBytes += $result['bytes'];
                    }

                    $bacaan->foto_meter = self::ARCHIVED_MARKER;
                    $bacaan->save();
                    $cleanedRecords++;
                }
            });

        return [
            'retention_months' => $this->getRetentionMonths(),
            'cleaned_records' => $cleanedRecords,
            'deleted_files' => $deletedFiles,
            'reclaimed_bytes' => $reclaimedBytes,
        ];
    }

    public function formatBytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 KB';
        }

        if ($bytes < 1024 * 1024) {
            return max(1, (int) round($bytes / 1024)).' KB';
        }

        return number_format($bytes / (1024 * 1024), 2, ',', '.').' MB';
    }

    private function photoFileExists(string $fotoMeter): bool
    {
        $path = ltrim($fotoMeter, '/');

        return Storage::disk('public')->exists($path) || is_file(public_path('storage/'.$path));
    }

    private function isPublicStorageLinked(): bool
    {
        $publicStorage = public_path('storage');
        if (is_link($publicStorage)) {
            return true;
        }

        $realPublic = @realpath($publicStorage);
        $realTarget = @realpath(storage_path('app/public'));

        return $realPublic !== false && $realTarget !== false && $realPublic === $realTarget;
    }
}
