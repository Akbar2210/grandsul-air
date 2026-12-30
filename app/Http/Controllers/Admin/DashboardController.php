<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessBatchTagihanChunkJob;
use App\Models\AuditLog;
use App\Models\BacaanMeter;
use App\Models\BlokHunian;
use App\Models\Notifikasi;
use App\Models\Pembayaran;
use App\Models\Tagihan;
use App\Models\TarifAir;
use App\Models\UnitHunian;
use App\Models\User;
use App\Services\BatchProcessing\BatchTagihanService;
use App\Services\BisnisDigital\MeterPhotoStorageService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Bus\Batch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class DashboardController extends Controller
{
    /**
     * 1. Dashboard Utama Admin
     */
    public function index()
    {
        $now = Carbon::now();
        $currentMonth = $now->month;
        $currentYear = $now->year;
        $periodeStr = $now->translatedFormat('F Y');

        $totalUnit = UnitHunian::count();
        $unitAktif = UnitHunian::where('status_huni', 'Dihuni')->count();
        $persenAktif = $totalUnit > 0 ? round(($unitAktif / $totalUnit) * 100) : 0;

        $totalTerflag = BacaanMeter::where('status_verifikasi', 'ter_flag')->count();

        // Total pembacaan valid yang sudah terverifikasi masuk bulan ini
        $totalBacaanBulanIni = BacaanMeter::where('bulan', $currentMonth)
            ->where('tahun', $currentYear)
            ->where('status_verifikasi', 'valid')
            ->distinct('unit_id')
            ->count('unit_id');
        $progresPembacaan = $totalUnit > 0 ? round(($totalBacaanBulanIni / $totalUnit) * 100) : 0;

        $totalTagihanCount = Tagihan::count();
        $tagihanLunasCount = Tagihan::where('status_bayar', 'lunas')->count();
        $tagihanBelumLunasCount = Tagihan::where('status_bayar', '!=', 'lunas')->count();

        $nominalBelumLunas = (float) Tagihan::where('status_bayar', '!=', 'lunas')->sum('total_tagihan');
        $totalNilaiTagihan = (float) Tagihan::sum('total_tagihan');
        $totalNilaiLunas = (float) Tagihan::where('status_bayar', 'lunas')->sum('total_tagihan');

        $donutDenom = $tagihanLunasCount + $tagihanBelumLunasCount + $totalTerflag;
        $persenLunas = $donutDenom > 0 ? round(($tagihanLunasCount / $donutDenom) * 100) : 0;
        $persenBelumLunas = $donutDenom > 0 ? round(($tagihanBelumLunasCount / $donutDenom) * 100) : 0;
        $persenTerflag = $donutDenom > 0 ? max(0, 100 - $persenLunas - $persenBelumLunas) : 0;
        $efisiensiKoleksi = $totalNilaiTagihan > 0 ? round(($totalNilaiLunas / $totalNilaiTagihan) * 100, 1) : 0.0;

        // Data tren pemakaian air real 12 bulan (Jan - Des) tahun berjalan
        $monthNames = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

        $tagihanPerBulan = Tagihan::query()
            ->where('priode', 'like', $currentYear.'-%')
            ->selectRaw('priode, SUM(volume_pemakaian) as total_volume')
            ->groupBy('priode')
            ->pluck('total_volume', 'priode');

        $bacaanPerBulan = BacaanMeter::query()
            ->where('tahun', $currentYear)
            ->where('status_verifikasi', 'valid')
            ->selectRaw('bulan, SUM(GREATEST(0, angka_meter - angka_meter_bulanlalu)) as total_volume')
            ->groupBy('bulan')
            ->pluck('total_volume', 'bulan');

        $trendPemakaian = [];
        for ($m = 1; $m <= 12; $m++) {
            $priodeKey = sprintf('%04d-%02d', $currentYear, $m);
            $vol = $tagihanPerBulan->has($priodeKey)
                ? (int) $tagihanPerBulan->get($priodeKey)
                : (int) ($bacaanPerBulan->get($m) ?? 0);

            $trendPemakaian[] = [
                'bulan_num' => $m,
                'bulan' => $monthNames[$m - 1],
                'volume' => $vol,
                'is_current' => $m === $currentMonth,
                'has_data' => $vol > 0,
            ];
        }

        $maxTrendVolume = max(array_column($trendPemakaian, 'volume'));
        $chartYMax = $maxTrendVolume > 0 ? max(2000, (int) ceil($maxTrendVolume / 2000) * 2000) : 10000;

        $volumeBulanIni = $trendPemakaian[$currentMonth - 1]['volume'] ?? 0;
        $totalVolumeTahunIni = array_sum(array_column($trendPemakaian, 'volume'));
        $filledVolumes = array_values(array_filter(array_column($trendPemakaian, 'volume'), fn (int $v) => $v > 0));
        $rataRataBulanan = count($filledVolumes) > 0 ? round(array_sum($filledVolumes) / count($filledVolumes), 1) : 0.0;

        $dataTerflag = BacaanMeter::with(['unit.blok', 'petugas'])
            ->where('status_verifikasi', 'ter_flag')
            ->latest()
            ->take(6)
            ->get();

        $recentTagihans = Tagihan::with(['unit.blok', 'bacaanMeter'])
            ->latest()
            ->take(6)
            ->get();

        $batchStatus = [
            'total_target' => $totalUnit,
            'completed' => $totalTagihanCount,
            'percent' => round(($totalTagihanCount / max(1, $totalUnit)) * 100),
            'berhasil' => $totalTagihanCount,
            'gagal' => 0,
            'waktu_proses' => '1 mnt 12 dtk',
            'wa_terkirim' => 41,
        ];

        return view('admin.dashboard', compact(
            'totalUnit',
            'unitAktif',
            'persenAktif',
            'totalBacaanBulanIni',
            'progresPembacaan',
            'totalTerflag',
            'totalTagihanCount',
            'tagihanLunasCount',
            'tagihanBelumLunasCount',
            'persenLunas',
            'persenBelumLunas',
            'persenTerflag',
            'nominalBelumLunas',
            'totalNilaiTagihan',
            'efisiensiKoleksi',
            'volumeBulanIni',
            'totalVolumeTahunIni',
            'rataRataBulanan',
            'trendPemakaian',
            'chartYMax',
            'currentMonth',
            'currentYear',
            'dataTerflag',
            'recentTagihans',
            'batchStatus',
            'periodeStr'
        ));
    }

    /**
     * 2. Tinjau Data Ter-flag (Exception-based review)
     * Sesuai SRS Page 9 & Lampiran B (b)
     */
    public function terflag(Request $request, MeterPhotoStorageService $photoStorage)
    {
        $now = Carbon::now();
        $periodeStr = $now->translatedFormat('F Y');

        $query = BacaanMeter::with(['unit.blok', 'petugas'])
            ->where('status_verifikasi', 'ter_flag')
            ->orderBy('id', 'desc');

        $terflagList = $query->get();

        // Ambil item yang sedang dibuka di panel kanan (default item pertama)
        $selectedId = $request->get('id');
        $selected = null;

        if ($selectedId) {
            $selected = BacaanMeter::with(['unit.blok', 'petugas'])->find($selectedId);
        }

        if (! $selected && $terflagList->isNotEmpty()) {
            $selected = $terflagList->first();
        }

        $totalTerflagCount = $terflagList->count();
        $totalUnit = UnitHunian::count() ?: 140;
        $validBacaanCount = BacaanMeter::where('status_verifikasi', 'valid')->count();
        $selectedPhotoUrl = $selected ? $photoStorage->resolvePublicUrl($selected->foto_meter) : null;
        $selectedPhotoState = $selected ? $photoStorage->classifyPhotoState($selected->foto_meter) : null;

        return view('admin.terflag', compact(
            'terflagList',
            'selected',
            'selectedPhotoUrl',
            'selectedPhotoState',
            'periodeStr',
            'totalTerflagCount',
            'totalUnit',
            'validBacaanCount'
        ));
    }

    /**
     * Aksi Validasi / Perbaikan / Penolakan Data Ter-flag
     */
    public function resolveTerflag(Request $request, $id, BatchTagihanService $batchTagihanService)
    {
        $request->validate([
            'action' => ['required', 'in:validate,edit,reject,ganti_meter'],
            'angka_meter' => ['required_if:action,edit', 'nullable', 'numeric', 'min:0', 'max:9999999'],
            'catatan' => ['nullable', 'string', 'max:500'],
        ]);

        $bacaan = BacaanMeter::with('unit')->findOrFail($id);
        $action = $request->input('action'); // validate | edit | reject | ganti_meter
        $user = Auth::user();

        if ($action === 'validate') {
            $bacaan->status_verifikasi = 'valid';
            $bacaan->save();

            $periodeBacaan = sprintf('%04d-%02d', (int) ($bacaan->tahun ?: now()->year), (int) ($bacaan->bulan ?: now()->month));
            $batchTagihanService->generateSingleTagihan($bacaan, $periodeBacaan);

            Notifikasi::create([
                'unit_id' => $bacaan->unit_id,
                'judul' => 'Data Ter-flag Divalidasi & Tagihan Terbit',
                'pesan' => "Unit {$bacaan->unit->nomor_rumah} ({$bacaan->unit->nama_pemilik}) telah divalidasi oleh admin ({$bacaan->angka_meter} m³). Tagihan otomatis diterbitkan.",
                'tipe' => 'valid',
                'link' => route('admin.tagihan'),
                'status_terkirim' => true,
                'is_read' => false,
                'tgl_kirim' => Carbon::now(),
            ]);

            AuditLog::create([
                'user_id' => $user->id,
                'aktivitas' => "Memvalidasi data meter unit {$bacaan->unit->nomor_rumah} (Stand: {$bacaan->angka_meter} m³) dan menerbitkan tagihan otomatis",
                'ip_address' => $request->ip(),
                'timestamp' => Carbon::now(),
            ]);

            return redirect()->route('admin.terflag')->with('success', "Data meter Unit {$bacaan->unit->nomor_rumah} berhasil divalidasi dan tagihan otomatis diterbitkan.");
        }

        if ($action === 'ganti_meter') {
            $standLama = (int) $bacaan->angka_meter_bulanlalu;

            if ((int) $bacaan->angka_meter >= $standLama) {
                return redirect()->route('admin.terflag', ['id' => $bacaan->id])
                    ->withErrors(['action' => 'Pilihan "Meter diganti" hanya untuk angka meter yang lebih kecil dari bulan lalu.']);
            }

            // Meter baru mulai dari 0, jadi pemakaian = angka di meter baru.
            $bacaan->angka_meter_bulanlalu = 0;
            $bacaan->status_verifikasi = 'valid';
            $bacaan->catatan_anomali = trim("Meter diganti (angka meter lama: {$standLama}). ".$request->input('catatan'));
            $bacaan->save();

            $periodeBacaan = sprintf('%04d-%02d', (int) ($bacaan->tahun ?: now()->year), (int) ($bacaan->bulan ?: now()->month));
            $batchTagihanService->generateSingleTagihan($bacaan, $periodeBacaan);

            Notifikasi::create([
                'unit_id' => $bacaan->unit_id,
                'judul' => 'Meter Diganti & Tagihan Terbit',
                'pesan' => "Unit {$bacaan->unit->nomor_rumah} ({$bacaan->unit->nama_pemilik}) memakai meter baru. Pemakaian dihitung dari 0 sampai {$bacaan->angka_meter} m³. Tagihan otomatis diterbitkan.",
                'tipe' => 'valid',
                'link' => route('admin.tagihan'),
                'status_terkirim' => true,
                'is_read' => false,
                'tgl_kirim' => Carbon::now(),
            ]);

            AuditLog::create([
                'user_id' => $user->id,
                'aktivitas' => "Mencatat pergantian meter unit {$bacaan->unit->nomor_rumah} (meter lama: {$standLama}, meter baru: {$bacaan->angka_meter} m³) dan menerbitkan tagihan otomatis",
                'ip_address' => $request->ip(),
                'timestamp' => Carbon::now(),
            ]);

            return redirect()->route('admin.terflag')->with('success', "Pergantian meter Unit {$bacaan->unit->nomor_rumah} disimpan. Pemakaian {$bacaan->angka_meter} m³ dan tagihan otomatis diterbitkan.");
        }

        if ($action === 'edit') {
            $angkaBaru = (float) $request->input('angka_meter');
            $catatan = $request->input('catatan');

            $angkaLama = $bacaan->angka_meter;
            $bacaan->angka_meter = $angkaBaru;
            $bacaan->is_ocr_corrected = true;
            $bacaan->status_verifikasi = 'valid';
            $bacaan->catatan_anomali = 'Dikoreksi Admin: '.$catatan;
            $bacaan->save();

            $periodeBacaan = sprintf('%04d-%02d', (int) ($bacaan->tahun ?: now()->year), (int) ($bacaan->bulan ?: now()->month));
            $batchTagihanService->generateSingleTagihan($bacaan, $periodeBacaan);

            Notifikasi::create([
                'unit_id' => $bacaan->unit_id,
                'judul' => 'Data Ter-flag Dikoreksi & Tagihan Terbit',
                'pesan' => "Unit {$bacaan->unit->nomor_rumah} dikoreksi dari {$angkaLama} m³ menjadi {$angkaBaru} m³. Tagihan otomatis diterbitkan.",
                'tipe' => 'valid',
                'link' => route('admin.tagihan'),
                'status_terkirim' => true,
                'is_read' => false,
                'tgl_kirim' => Carbon::now(),
            ]);

            AuditLog::create([
                'user_id' => $user->id,
                'aktivitas' => "Mengoreksi angka meter unit {$bacaan->unit->nomor_rumah} dari {$angkaLama} m³ menjadi {$angkaBaru} m³ dan menerbitkan tagihan otomatis",
                'ip_address' => $request->ip(),
                'timestamp' => Carbon::now(),
            ]);

            return redirect()->route('admin.terflag')->with('success', "Koreksi angka meter Unit {$bacaan->unit->nomor_rumah} berhasil disimpan dan tagihan otomatis diterbitkan.");
        }

        if ($action === 'reject') {
            $alasan = $request->input('catatan', 'Foto tidak jelas/blur');
            $bacaan->status_verifikasi = 'ditolak';
            $bacaan->alasan_penolakan = $alasan;
            $bacaan->catatan_anomali = 'Ditolak Admin: '.$alasan;
            $bacaan->save();

            // Notifikasi ke petugas lapangan pemilik bacaan
            Notifikasi::create([
                'user_id' => $bacaan->user_id,
                'unit_id' => $bacaan->unit_id,
                'judul' => "Pembacaan unit {$bacaan->unit->nomor_rumah} ditolak",
                'pesan' => "Alasan penolakan: {$alasan}. Silakan lakukan foto ulang atau koreksi angka meteran Unit {$bacaan->unit->nomor_rumah} ({$bacaan->unit->nama_pemilik}).",
                'tipe' => 'flag',
                'link' => route('petugas.pindai', ['unit_id' => $bacaan->unit_id, 'blok_id' => $bacaan->unit->blok_id]),
                'status_terkirim' => true,
                'is_read' => false,
                'tgl_kirim' => Carbon::now(),
            ]);

            AuditLog::create([
                'user_id' => $user->id,
                'aktivitas' => "Menolak pembacaan meter unit {$bacaan->unit->nomor_rumah} dengan alasan: {$alasan}",
                'ip_address' => $request->ip(),
                'timestamp' => Carbon::now(),
            ]);

            return redirect()->route('admin.terflag')->with('success', "Pembacaan meter Unit {$bacaan->unit->nomor_rumah} ditolak. Petugas diminta melakukan pemindaian ulang.");
        }

        return redirect()->route('admin.terflag');
    }

    /**
     * Bangun daftar opsi dropdown periode (YYYY-MM => Label Bulan Tahun).
     *
     * @param  array<int, string>  $extraPeriods
     * @return array<string, string>
     */
    // Bulan pertama yang ditagih lewat sistem. Bacaan sebelumnya hanya dipakai sebagai stand awal.
    private const PERIODE_TAGIHAN_PERTAMA = '2026-12';

    /**
     * Periode yang punya bacaan valid tetapi tagihannya belum terbit.
     *
     * @return array<string, array{label: string, jumlah: int}>
     */
    private function periodeBelumDitagih(BatchTagihanService $batchTagihanService): array
    {
        [$tahun, $bulan] = array_map('intval', explode('-', self::PERIODE_TAGIHAN_PERTAMA));

        $periods = BacaanMeter::query()
            ->where('status_verifikasi', 'valid')
            ->whereRaw('(tahun * 12 + bulan) >= ?', [$tahun * 12 + $bulan])
            ->select('tahun', 'bulan')
            ->distinct()
            ->orderByDesc('tahun')
            ->orderByDesc('bulan')
            ->get();

        $options = [];
        foreach ($periods as $p) {
            $priode = sprintf('%04d-%02d', (int) $p->tahun, (int) $p->bulan);
            $jumlah = count($batchTagihanService->getPendingBacaanIdsForPeriode($priode)['pending_bacaan_ids']);
            if ($jumlah > 0) {
                $options[$priode] = [
                    'label' => Carbon::createFromFormat('!Y-m', $priode)->translatedFormat('F Y'),
                    'jumlah' => $jumlah,
                ];
            }
        }

        return $options;
    }

    private function buildPeriodeOptions(array $extraPeriods = []): array
    {
        $now = Carbon::now();
        $keys = [];
        for ($m = 1; $m <= 12; $m++) {
            $keys[] = sprintf('%04d-%02d', $now->year, $m);
        }
        foreach ($extraPeriods as $p) {
            if (preg_match('/^\d{4}-\d{2}$/', (string) $p) === 1) {
                $keys[] = (string) $p;
            }
        }
        $keys = array_values(array_unique($keys));
        rsort($keys);

        $options = [];
        foreach ($keys as $ym) {
            [$y, $m] = explode('-', $ym);
            $options[$ym] = Carbon::createFromDate((int) $y, (int) $m, 1)->translatedFormat('F Y');
        }

        return $options;
    }

    /**
     * 3. Tagihan & Batch Processing
     * Sesuai SRS Page 10 & Lampiran B (c)
     */
    public function tagihan(Request $request, MeterPhotoStorageService $photoStorage, BatchTagihanService $batchTagihanService)
    {
        $now = Carbon::now();
        $periodeStr = $now->translatedFormat('F Y');
        $bloks = BlokHunian::orderBy('nama_blok')->get();

        $selectedPeriode = (string) $request->get('periode', '');
        $selectedBlok = $request->get('blok');
        $selectedStatus = $request->get('status');
        $search = trim((string) $request->get('search', ''));

        $existingPeriods = Tagihan::query()
            ->where('status_bayar', '!=', 'lunas')
            ->distinct()
            ->pluck('priode')
            ->all();
        $periodeOptions = $this->buildPeriodeOptions($existingPeriods);

        $query = Tagihan::with(['unit.blok', 'bacaanMeter', 'pembayarans'])
            ->where('status_bayar', '!=', 'lunas')
            ->when($selectedPeriode !== '', function ($q) use ($selectedPeriode) {
                $q->where('priode', $selectedPeriode);
            })
            ->when($selectedBlok, function ($q) use ($selectedBlok) {
                $q->whereHas('unit', function ($u) use ($selectedBlok) {
                    $u->where('blok_id', $selectedBlok);
                });
            })
            ->when($selectedStatus, function ($q) use ($selectedStatus) {
                $q->where('status_bayar', $selectedStatus);
            })
            ->when($search !== '', function ($q) use ($search) {
                $q->whereHas('unit', function ($u) use ($search) {
                    $u->where(function ($sub) use ($search) {
                        $sub->where('nomor_rumah', 'like', "%{$search}%")
                            ->orWhere('nama_pemilik', 'like', "%{$search}%");
                    });
                });
            })
            ->latest('id');

        $tagihans = $query->paginate(12)->withQueryString();

        $totalTerflagCount = BacaanMeter::where('status_verifikasi', 'ter_flag')->count();
        $totalTargetUnit = max(1, UnitHunian::count());

        $activeBatchPeriode = ($selectedPeriode !== '' && preg_match('/^\d{4}-\d{2}$/', $selectedPeriode) === 1)
            ? $selectedPeriode
            : $now->format('Y-m');
        [$batchYear, $batchMonth] = array_map('intval', explode('-', $activeBatchPeriode));

        $billedIdsInPeriode = Tagihan::query()
            ->where('priode', $activeBatchPeriode)
            ->pluck('unit_id')
            ->all();
        $currentTagihanCount = count($billedIdsInPeriode);

        // Data pembacaan valid pada periode terpilih yang siap diproses menjadi tagihan
        $pendingBacaanIds = BacaanMeter::query()
            ->where('bulan', $batchMonth)
            ->where('tahun', $batchYear)
            ->where('status_verifikasi', 'valid')
            ->when(! empty($billedIdsInPeriode), fn ($q) => $q->whereNotIn('unit_id', $billedIdsInPeriode))
            ->orderBy('id')
            ->get(['id', 'unit_id'])
            ->unique('unit_id')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();

        $unbilledCount = count($pendingBacaanIds);

        // Persentase progress bar antrean batch: kosong (0%) saat tidak ada antrean, terisi proporsional saat ada data valid siap diproses
        $queuePercent = $unbilledCount > 0
            ? min(100, max(5, round(($unbilledCount / $totalTargetUnit) * 100)))
            : 0;

        // Status Pemrosesan Antrean
        $workerStatus = $unbilledCount > 0
            ? "Antrean Siap ({$unbilledCount} unit siap diproses)"
            : 'Selesai (Antrean Kosong)';

        $batchInfo = [
            'periode' => $activeBatchPeriode,
            'total_target' => $totalTargetUnit,
            'processed' => $currentTagihanCount,
            'unbilled_count' => $unbilledCount,
            'pending_ids' => $pendingBacaanIds,
            'sisa_target' => max(0, $totalTargetUnit - $currentTagihanCount),
            'status' => $workerStatus,
            'percent' => $queuePercent,
            'success_count' => $currentTagihanCount,
            'failed_count' => 0,
            'duration' => '< 1 dtk',
        ];

        $allUnits = UnitHunian::with('blok')
            ->orderBy('nomor_rumah')
            ->get();

        $tarifTiers = TarifAir::query()
            ->orderBy('batas_bawah')
            ->orderBy('id')
            ->get(['blok_konsumsi', 'batas_bawah', 'batas_atas', 'tarif_per_m3']);

        $photoUrls = [];
        foreach ($tagihans as $item) {
            $photoUrls[$item->id] = $item->bacaanMeter
                ? $photoStorage->resolvePublicUrl($item->bacaanMeter->foto_meter)
                : null;
        }

        $periodeBelumDitagih = $this->periodeBelumDitagih($batchTagihanService);

        return view('admin.tagihan', compact(
            'periodeBelumDitagih',
            'tagihans',
            'photoUrls',
            'bloks',
            'allUnits',
            'tarifTiers',
            'periodeStr',
            'periodeOptions',
            'selectedPeriode',
            'selectedBlok',
            'selectedStatus',
            'search',
            'batchInfo',
            'totalTerflagCount'
        ));
    }

    /**
     * Koreksi Manual Angka Meter / Hasil OCR oleh Admin pada Halaman Tagihan
     */
    public function updateTagihanMeter(
        Request $request,
        int $id,
        BatchTagihanService $batchTagihanService
    ) {
        $validated = $request->validate([
            'angka_meter' => ['required', 'integer', 'min:0', 'max:9999999'],
            'angka_meter_bulanlalu' => ['nullable', 'integer', 'min:0', 'max:9999999'],
            'catatan' => ['nullable', 'string', 'max:500'],
        ], [
            'angka_meter.required' => 'Angka meter bulan ini wajib diisi.',
            'angka_meter.integer' => 'Angka meter harus berupa bilangan bulat.',
        ]);

        $tagihan = Tagihan::with(['unit', 'bacaanMeter'])->findOrFail($id);

        if ($tagihan->status_bayar === 'lunas') {
            return redirect()
                ->route('admin.tagihan')
                ->with('error', 'Tagihan yang sudah lunas tidak dapat diubah angka meternya.');
        }

        $angkaLaluInput = isset($validated['angka_meter_bulanlalu'])
            ? (int) $validated['angka_meter_bulanlalu']
            : null;

        if ($angkaLaluInput !== null && (int) $validated['angka_meter'] < $angkaLaluInput) {
            return redirect()
                ->route('admin.tagihan')
                ->with('error', 'Angka meter bulan ini tidak boleh lebih kecil dari stand bulan lalu.');
        }

        $angkaLama = $tagihan->bacaanMeter?->angka_meter ?? $tagihan->volume_pemakaian;
        $updated = $batchTagihanService->recalculateTagihanFromMeter(
            $tagihan,
            (int) $validated['angka_meter'],
            $angkaLaluInput,
            $validated['catatan'] ?? null
        );

        AuditLog::create([
            'user_id' => Auth::id(),
            'aktivitas' => "Mengoreksi manual angka meter Unit {$tagihan->unit->nomor_rumah} dari {$angkaLama} menjadi {$validated['angka_meter']} m³ (Pemakaian: {$updated->volume_pemakaian} m³, Total: Rp ".number_format((float) $updated->total_tagihan, 0, ',', '.').')',
            'ip_address' => $request->ip(),
            'timestamp' => Carbon::now(),
        ]);

        return redirect()
            ->route('admin.tagihan')
            ->with('success', "Angka meter Unit {$tagihan->unit->nomor_rumah} berhasil diperbarui ({$updated->volume_pemakaian} m³ • Rp ".number_format((float) $updated->total_tagihan, 0, ',', '.').').');
    }

    /**
     * Input Manual Tagihan / Tunggakan oleh Admin untuk unit yang belum tercatat sistem
     */
    public function storeTagihanManual(Request $request, BatchTagihanService $batchTagihanService)
    {
        $validated = $request->validate([
            'unit_id' => ['required', 'integer', 'exists:unit_hunians,id'],
            'bulan' => ['required', 'integer', 'between:1,12'],
            'tahun' => ['required', 'integer', 'between:2020,2099'],
            'angka_meter_bulanlalu' => ['nullable', 'integer', 'min:0', 'max:9999999'],
            'angka_meter' => ['nullable', 'integer', 'min:0', 'max:9999999'],
            'volume_pemakaian' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'total_tagihan' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'denda' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'tgl_jatuh_tempo' => ['nullable', 'date'],
            'catatan' => ['nullable', 'string', 'max:500'],
        ], [
            'unit_id.required' => 'Unit hunian wajib dipilih.',
            'unit_id.exists' => 'Unit hunian tidak ditemukan.',
            'bulan.required' => 'Bulan periode tagihan wajib dipilih.',
            'bulan.between' => 'Bulan periode harus antara 1 sampai 12.',
            'tahun.required' => 'Tahun periode tagihan wajib diisi.',
        ]);

        $unit = UnitHunian::with('blok')->findOrFail((int) $validated['unit_id']);
        $tahun = (int) $validated['tahun'];
        $bulan = (int) $validated['bulan'];
        $priode = sprintf('%04d-%02d', $tahun, $bulan);
        $periodeDate = Carbon::createFromDate($tahun, $bulan, 1);
        $periodeLabel = $periodeDate->translatedFormat('F Y');

        $alreadyExists = Tagihan::query()
            ->where('unit_id', $unit->id)
            ->where('priode', $priode)
            ->exists();

        if ($alreadyExists) {
            return redirect()
                ->back()
                ->withInput()
                ->with('error', "Tagihan untuk Unit {$unit->nomor_rumah} pada periode {$periodeLabel} sudah ada di sistem.");
        }

        $hasStandMeter = $request->filled('angka_meter');
        $angkaLalu = $request->filled('angka_meter_bulanlalu') ? (int) $validated['angka_meter_bulanlalu'] : 0;
        $angkaSekarang = $hasStandMeter ? (int) $validated['angka_meter'] : null;

        if ($hasStandMeter && $angkaSekarang < $angkaLalu) {
            return redirect()
                ->back()
                ->withInput()
                ->withErrors([
                    'angka_meter' => 'Stand bulan ini tidak boleh lebih kecil dari stand bulan lalu.',
                ]);
        }

        $hasManualNominal = $request->filled('total_tagihan') && (float) $validated['total_tagihan'] > 0;
        $hasVolume = $request->filled('volume_pemakaian') && (int) $validated['volume_pemakaian'] >= 0;

        if (! $hasManualNominal && ! $hasVolume && ! $hasStandMeter) {
            return redirect()
                ->back()
                ->withInput()
                ->withErrors([
                    'total_tagihan' => 'Isi stand meter, volume pemakaian (m³), atau nominal tagihan pokok (Rp).',
                ]);
        }

        // Tagihan manual tidak boleh menimpa catatan meter petugas pada bulan yang sama.
        if ($hasStandMeter && BacaanMeter::where('unit_id', $unit->id)->where('bulan', $bulan)->where('tahun', $tahun)->where('status_verifikasi', '!=', 'ditolak')->exists()) {
            return redirect()
                ->back()
                ->withInput()
                ->withErrors([
                    'angka_meter' => "Periode {$periodeLabel} sudah punya catatan meter. Kosongkan stand meter, cukup isi volume atau nominal.",
                ]);
        }

        if ($hasVolume) {
            $volume = (int) $validated['volume_pemakaian'];
        } elseif ($hasStandMeter) {
            $volume = max(0, $angkaSekarang - $angkaLalu);
        } else {
            $volume = 0;
        }

        $defaultTarifId = TarifAir::query()->orderBy('batas_bawah')->orderBy('id')->value('id');

        if ($hasManualNominal) {
            $totalTagihan = (float) $validated['total_tagihan'];
            $biayaAdmin = 0.0;
            $tarifId = $defaultTarifId;
        } else {
            $kalkulasi = $batchTagihanService->hitungTagihanProgresif($volume);
            $totalTagihan = (float) $kalkulasi['total_tagihan'];
            $biayaAdmin = (float) $kalkulasi['biaya_admin'];
            $tarifId = TarifAir::query()->whereKey($kalkulasi['tarif_utama_id'])->exists()
                ? (int) $kalkulasi['tarif_utama_id']
                : $defaultTarifId;
        }

        $bacaanId = null;
        // Catatan meter hanya dibuat bila stand meter asli diisi; volume saja bukan angka meter.
        if ($hasStandMeter) {
            $bacaan = BacaanMeter::updateOrCreate(
                [
                    'unit_id' => $unit->id,
                    'bulan' => $bulan,
                    'tahun' => $tahun,
                ],
                [
                    'user_id' => Auth::id(),
                    'foto_meter' => 'manual_input.jpg',
                    'angka_meter_bulanlalu' => $angkaLalu,
                    'angka_meter' => $angkaSekarang,
                    'status_verifikasi' => 'valid',
                    'is_ocr_corrected' => true,
                    'catatan_anomali' => $request->filled('catatan')
                        ? 'Input Tagihan Manual Admin: '.trim((string) $validated['catatan'])
                        : 'Input Tagihan Manual Admin',
                ]
            );
            $bacaanId = $bacaan->id;
        }

        $denda = $request->filled('denda')
            ? (float) $validated['denda']
            : (float) Tagihan::hitungDendaUntukPeriode($priode);

        $tglJatuhTempo = $request->filled('tgl_jatuh_tempo')
            ? Carbon::parse((string) $validated['tgl_jatuh_tempo'])->toDateString()
            : $periodeDate->copy()->day(20)->toDateString();

        Tagihan::create([
            'unit_id' => $unit->id,
            'bacaan_meter_id' => $bacaanId,
            'tarif_id' => $tarifId,
            'priode' => $priode,
            'volume_pemakaian' => $volume,
            'denda' => $denda,
            'biaya_admin' => $biayaAdmin,
            'jumlah_tunggakan' => 0,
            'total_tagihan' => $totalTagihan,
            'status_bayar' => 'belum_lunas',
            'tgl_terbit' => $periodeDate->copy()->startOfMonth()->toDateString(),
            'tgl_jatuh_tempo' => $tglJatuhTempo,
        ]);

        $dendaInfo = $denda > 0 ? ' + Denda Rp '.number_format($denda, 0, ',', '.') : '';

        AuditLog::create([
            'user_id' => Auth::id(),
            'aktivitas' => "Menambahkan tagihan manual Unit {$unit->nomor_rumah} periode {$periodeLabel} ({$volume} m³) sebesar Rp ".number_format($totalTagihan, 0, ',', '.').$dendaInfo,
            'ip_address' => $request->ip(),
            'timestamp' => Carbon::now(),
        ]);

        return redirect()
            ->route('admin.tagihan')
            ->with('success', "Tagihan manual Unit {$unit->nomor_rumah} periode {$periodeLabel} (Rp ".number_format($totalTagihan, 0, ',', '.').$dendaInfo.') berhasil ditambahkan.');
    }

    /**
     * Eksekusi Batch Processing Tagihan Massal secara asinkron via Laravel Queue (Bus::batch)
     */
    public function batchTagihan(Request $request, BatchTagihanService $batchTagihanService)
    {
        $user = Auth::user();
        $requestedPeriode = trim((string) $request->input('periode', ''));
        $targetPeriode = preg_match('/^\d{4}-\d{2}$/', $requestedPeriode) === 1
            ? $requestedPeriode
            : now()->format('Y-m');

        $pending = $batchTagihanService->getPendingBacaanIdsForPeriode($targetPeriode);
        $priode = $pending['periode'];
        $periodeLabel = Carbon::createFromFormat('!Y-m', $priode)->translatedFormat('F Y');
        $pendingIds = $pending['pending_bacaan_ids'];
        $existingBillsCount = $pending['existing_bills_count'];

        // Pencegahan duplikasi batch pada periode yang sama jika seluruh unit sudah terbit (TC_028)
        if (empty($pendingIds) && $existingBillsCount > 0) {
            return redirect()
                ->route('admin.tagihan', ['periode' => $priode])
                ->with('error', "Tagihan periode {$periodeLabel} sudah terbit sebelumnya ({$existingBillsCount} unit). Sistem menolak pembuatan tagihan ganda.");
        }

        if (empty($pendingIds)) {
            return redirect()
                ->route('admin.tagihan', ['periode' => $priode])
                ->with('error', "Tidak ada data bacaan meter valid yang menunggu diproses untuk periode {$periodeLabel}.");
        }

        $totalUnits = count($pendingIds);
        $chunkSize = 50;
        $jobs = [];
        foreach (array_chunk($pendingIds, $chunkSize) as $chunkIds) {
            $jobs[] = new ProcessBatchTagihanChunkJob($priode, $chunkIds);
        }

        $userId = (int) $user->id;
        $ipAddress = (string) $request->ip();
        $startedAt = microtime(true);
        $tagihanUrl = route('admin.tagihan', ['periode' => $priode]);

        $batch = Bus::batch($jobs)
            ->name("Batch Tagihan {$periodeLabel}")
            ->then(function (Batch $batch) use ($priode, $periodeLabel, $totalUnits, $userId, $ipAddress, $startedAt, $tagihanUrl): void {
                $elapsedSeconds = round(microtime(true) - $startedAt, 2);
                $notaCount = Tagihan::query()->where('priode', $priode)->count();
                $suratCount = app(BatchTagihanService::class)->getDaftarSuratOtomatis()->count();

                Notifikasi::create([
                    'user_id' => $userId,
                    'unit_id' => null,
                    'judul' => 'Batch Tagihan Massal Selesai',
                    'pesan' => "Kalkulasi tarif progresif untuk {$notaCount} tagihan periode {$periodeLabel} selesai diproses dalam {$elapsedSeconds} detik ({$totalUnits} tagihan baru terbit, {$suratCount} surat tunggakan).",
                    'tipe' => 'batch',
                    'link' => $tagihanUrl,
                    'status_terkirim' => true,
                    'is_read' => false,
                    'tgl_kirim' => Carbon::now(),
                ]);

                AuditLog::create([
                    'user_id' => $userId,
                    'aktivitas' => "Mengeksekusi proses batch tagihan air massal periode {$periodeLabel} ({$totalUnits} tagihan baru terbit, total {$notaCount} unit selesai dalam {$elapsedSeconds} detik)",
                    'ip_address' => $ipAddress,
                    'timestamp' => Carbon::now(),
                ]);
            })
            ->dispatch();

        Cache::put("batch_tagihan_meta:{$batch->id}", [
            'periode' => $priode,
            'periode_label' => $periodeLabel,
            'total_units' => $totalUnits,
            'existing_bills_count' => $existingBillsCount,
        ], now()->addHours(2));

        return redirect()
            ->route('admin.tagihan', ['periode' => $priode])
            ->with('active_batch_id', $batch->id)
            ->with('success', "Proses tagihan selesai untuk {$totalUnits} unit periode {$periodeLabel}.");
    }

    /**
     * Memproses satu chunk ID bacaan meteran via AJAX (bertahap per 10 unit / per unit).
     */
    public function batchTagihanChunk(Request $request, BatchTagihanService $batchTagihanService): JsonResponse
    {
        $validated = $request->validate([
            'periode' => 'required|regex:/^\d{4}-\d{2}$/',
            'bacaan_ids' => 'required|array|min:1|max:50',
            'bacaan_ids.*' => 'integer|min:1',
        ]);

        $processedNow = $batchTagihanService->processBacaanChunk(
            (string) $validated['periode'],
            array_map('intval', $validated['bacaan_ids'])
        );

        return response()->json([
            'ok' => true,
            'processed_now' => $processedNow,
        ]);
    }

    /**
     * Mencatat notifikasi & audit log setelah seluruh chunk batch selesai diproses.
     */
    public function batchTagihanComplete(Request $request, BatchTagihanService $batchTagihanService): JsonResponse
    {
        $validated = $request->validate([
            'periode' => 'required|regex:/^\d{4}-\d{2}$/',
            'total_processed' => 'required|integer|min:0',
            'elapsed_seconds' => 'nullable|numeric|min:0',
        ]);

        $user = Auth::user();
        $priode = (string) $validated['periode'];
        $totalUnits = (int) $validated['total_processed'];
        $elapsedSeconds = round((float) ($validated['elapsed_seconds'] ?? 0), 2);
        $periodeLabel = Carbon::createFromFormat('!Y-m', $priode)->translatedFormat('F Y');
        $notaCount = Tagihan::query()->where('priode', $priode)->count();
        $suratCount = $batchTagihanService->getDaftarSuratOtomatis()->count();

        if ($totalUnits > 0) {
            Notifikasi::create([
                'user_id' => $user->id,
                'unit_id' => null,
                'judul' => 'Batch Tagihan Massal Selesai',
                'pesan' => "Kalkulasi tarif progresif untuk {$notaCount} tagihan periode {$periodeLabel} selesai diproses dalam {$elapsedSeconds} detik ({$totalUnits} tagihan baru terbit, {$suratCount} surat tunggakan).",
                'tipe' => 'batch',
                'link' => route('admin.tagihan', ['periode' => $priode]),
                'status_terkirim' => true,
                'is_read' => false,
                'tgl_kirim' => Carbon::now(),
            ]);

            AuditLog::create([
                'user_id' => $user->id,
                'aktivitas' => "Mengeksekusi proses batch tagihan air massal periode {$periodeLabel} ({$totalUnits} tagihan baru terbit, total {$notaCount} unit selesai dalam {$elapsedSeconds} detik)",
                'ip_address' => $request->ip(),
                'timestamp' => Carbon::now(),
            ]);
        }

        return response()->json([
            'ok' => true,
            'message' => "Proses tagihan selesai ({$totalUnits} tagihan baru terbit untuk periode {$periodeLabel}).",
        ]);
    }

    /**
     * Endpoint polling status Laravel Queue Batch Tagihan untuk progress bar UI.
     */
    public function batchTagihanStatus(string $batchId): JsonResponse
    {
        $batch = Bus::findBatch($batchId);

        if (! $batch) {
            return response()->json([
                'found' => false,
                'message' => 'Batch tidak ditemukan.',
            ], 404);
        }

        $meta = Cache::get("batch_tagihan_meta:{$batchId}", []);
        $totalUnits = (int) ($meta['total_units'] ?? $batch->totalJobs);
        $progress = $batch->progress();
        $processedUnits = $batch->finished()
            ? $totalUnits
            : min($totalUnits, (int) round(($progress / 100) * $totalUnits));

        return response()->json([
            'found' => true,
            'id' => $batch->id,
            'name' => $batch->name,
            'periode' => $meta['periode'] ?? null,
            'periode_label' => $meta['periode_label'] ?? null,
            'total_jobs' => $batch->totalJobs,
            'pending_jobs' => $batch->pendingJobs,
            'processed_jobs' => $batch->processedJobs(),
            'failed_jobs' => $batch->failedJobs,
            'progress' => $progress,
            'processed_units' => $processedUnits,
            'total_units' => $totalUnits,
            'finished' => $batch->finished(),
            'cancelled' => $batch->cancelled(),
        ]);
    }

    /**
     * Cetak Nota Fisik Rekening Air Sumur Bor langsung dari Daftar Tagihan (HTML Preview atau DomPDF)
     */
    public function cetakNotaTagihan(
        int $id,
        Request $request,
        BatchTagihanService $batchTagihanService
    ) {
        $tagihan = Tagihan::with(['unit.blok', 'bacaanMeter', 'pembayarans'])->findOrFail($id);
        $pembayaran = $tagihan->pembayarans?->sortByDesc('id')->first();
        $notaData = $this->prepareNotaViewData($tagihan, $batchTagihanService);

        $isLunas = $tagihan->status_bayar === 'lunas';

        if (! $isLunas && ($request->query('format') === 'pdf' || $request->boolean('download'))) {
            return redirect()
                ->route('admin.tagihan.nota', $tagihan->id)
                ->with('error', 'Tagihan belum dilunasi. Nota PDF hanya dapat dicetak setelah pembayaran lunas.');
        }

        AuditLog::create([
            'user_id' => Auth::id(),
            'aktivitas' => ($isLunas ? 'Mencetak' : 'Melihat pratinjau')." nota rekening air untuk Unit {$tagihan->unit->nomor_rumah} (Tagihan #TGH-2611-".str_pad((string) $tagihan->id, 4, '0', STR_PAD_LEFT).')',
            'ip_address' => $request->ip(),
            'timestamp' => Carbon::now(),
        ]);

        if ($request->query('format') === 'pdf' || $request->boolean('download')) {
            return $this->renderNotaPdfResponse($tagihan, $pembayaran, $notaData, $request->boolean('download'));
        }

        return view('admin.nota-cetak', array_merge($notaData, [
            'tagihan' => $tagihan,
            'pembayaran' => $pembayaran,
        ]));
    }

    /**
     * Daftar Surat Penyampaian Otomatis untuk Unit Menunggak >= 4 Bulan
     */
    public function suratTunggakan(BatchTagihanService $suratService)
    {
        $now = Carbon::now();
        $periodeStr = $now->translatedFormat('F Y');
        $daftarSurat = $suratService->getDaftarSuratOtomatis();
        $totalTerflagCount = BacaanMeter::where('status_verifikasi', 'ter_flag')->count();

        return view('admin.surat-tunggakan', compact('daftarSurat', 'periodeStr', 'totalTerflagCount'));
    }

    /**
     * Cetak / Unduh PDF Surat Penyampaian Resmi (Template PT. Arista Jaya + Logo) via DomPDF
     */
    public function cetakSuratTunggakan(
        int $unitId,
        Request $request,
        BatchTagihanService $suratService
    ) {
        $surat = $suratService->getSuratUntukUnit($unitId);

        if (! $surat) {
            return redirect()->route('admin.surat-tunggakan')->with('error', 'Unit tidak memenuhi kriteria tunggakan >= 4 bulan.');
        }

        AuditLog::create([
            'user_id' => Auth::id(),
            'aktivitas' => "Mencetak Surat Penyampaian Tunggakan ({$surat['nomor_surat']}) untuk Unit {$surat['nomor_rumah']} ({$surat['jumlah_bulan']} bulan)",
            'ip_address' => $request->ip(),
            'timestamp' => Carbon::now(),
        ]);

        $pdf = Pdf::loadView('admin.surat-tunggakan-pdf', [
            'surat' => $surat,
            'logoDataUri' => $this->getLogoAristaDataUri(),
        ])->setPaper('a4', 'portrait');

        $safeUnit = preg_replace('/[^A-Za-z0-9\-_]/', '_', (string) $surat['nomor_rumah']);
        $filename = "Surat_Peringatan_{$safeUnit}.pdf";

        return $request->boolean('download')
            ? $pdf->download($filename)
            : $pdf->stream($filename);
    }

    /**
     * 4. Pembayaran (Pencatatan Transaksi)
     * Mendukung tampilan seluruh tunggakan per unit, denda otomatis (>= 2 bulan = Rp 10.000),
     * serta pembayaran fleksibel: 1 bulan saja, beberapa bulan terpilih, atau bayar sekaligus.
     */
    public function pembayaran(Request $request)
    {
        $now = Carbon::now();
        $periodeStr = $now->translatedFormat('F Y');

        // Daftar tagihan belum lunas diurutkan dari periode paling lama
        $unpaidBills = Tagihan::with(['unit.blok', 'bacaanMeter', 'pembayarans'])
            ->where('status_bayar', '!=', 'lunas')
            ->orderBy('priode', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        // Tagihan terpilih jika ada query param
        $selectedTagihanId = $request->get('tagihan_id');
        $selectedTagihan = null;
        if ($selectedTagihanId) {
            $selectedTagihan = $unpaidBills->firstWhere('id', (int) $selectedTagihanId)
                ?? Tagihan::with(['unit.blok', 'pembayarans'])->find($selectedTagihanId);
        } elseif ($unpaidBills->isNotEmpty()) {
            $selectedTagihan = $unpaidBills->first();
        }

        // Susun rincian tunggakan per unit agar Admin bisa bayar 1 bulan saja atau sekaligus
        $unpaidByUnit = [];
        $unitUnpaidCounts = [];
        foreach ($unpaidBills as $bill) {
            $unitId = (int) $bill->unit_id;
            $unitUnpaidCounts[$unitId] = ($unitUnpaidCounts[$unitId] ?? 0) + 1;

            $ym = preg_match('/^\d{4}-\d{2}$/', (string) $bill->priode) === 1
                ? substr((string) $bill->priode, 2, 2).substr((string) $bill->priode, 5, 2)
                : $now->format('ym');
            $kode = $bill->kode_tagihan ?? ('TGH-'.$ym.'-'.str_pad((string) $bill->id, 4, '0', STR_PAD_LEFT));
            $periodeLabel = preg_match('/^\d{4}-\d{2}$/', (string) $bill->priode) === 1
                ? Carbon::createFromFormat('!Y-m', (string) $bill->priode)->translatedFormat('M Y')
                : (string) ($bill->priode ?: '—');

            $dendaEfektif = $bill->getDendaEfektif($now);
            $sudahDibayar = $bill->getTotalTerbayar();
            $sisaKewajiban = $bill->getSisaKewajiban($now);

            $unpaidByUnit[$unitId][] = [
                'id' => (string) $bill->id,
                'unit_id' => $unitId,
                'unit' => (string) ($bill->unit->nomor_rumah ?? '—'),
                'warga' => (string) ($bill->unit->nama_pemilik ?? 'Warga'),
                'blok' => (string) ($bill->unit->blok->nama_blok ?? 'Blok'),
                'kode' => $kode,
                'priode_raw' => (string) $bill->priode,
                'periode' => $periodeLabel,
                'vol' => (float) ($bill->volume_pemakaian ?? 0),
                'pokok' => (float) $bill->total_tagihan,
                'denda' => $dendaEfektif,
                'sudah_dibayar' => $sudahDibayar,
                'total' => $sisaKewajiban,
                'selisih_bulan' => Tagihan::hitungSelisihBulan($bill->priode, $now),
                'status_bayar' => (string) $bill->status_bayar,
                'is_manual' => $bill->bacaan_meter_id === null,
            ];
        }

        $totalPiutangPokok = (float) $unpaidBills->sum('total_tagihan');
        $totalPiutangDenda = (float) $unpaidBills->sum(fn (Tagihan $t): float => $t->getDendaEfektif($now));
        $totalPiutangKewajiban = (float) $unpaidBills->sum(fn (Tagihan $t): float => $t->getSisaKewajiban($now));
        $totalUnitMenunggak = count($unitUnpaidCounts);

        $totalTerflagCount = BacaanMeter::where('status_verifikasi', 'ter_flag')->count();

        return view('admin.pembayaran', compact(
            'unpaidBills',
            'selectedTagihan',
            'unpaidByUnit',
            'unitUnpaidCounts',
            'totalPiutangPokok',
            'totalPiutangDenda',
            'totalPiutangKewajiban',
            'totalUnitMenunggak',
            'periodeStr',
            'totalTerflagCount'
        ));
    }

    /**
     * Simpan Pembayaran (Mendukung bayar 1 bulan saja, beberapa bulan terpilih, atau bayar sekaligus)
     * Otomatis menerapkan denda Rp 10.000 untuk tagihan yang tertunggak >= 2 bulan.
     */
    public function storePembayaran(Request $request)
    {
        $rawIds = $request->input('tagihan_ids');
        if (is_array($rawIds) && count($rawIds) > 0) {
            $normalizedIds = array_values(array_unique(array_filter(array_map('intval', $rawIds), fn (int $id): bool => $id > 0)));
        } elseif ($request->filled('tagihan_id')) {
            $normalizedIds = [(int) $request->input('tagihan_id')];
        } else {
            $normalizedIds = [];
        }

        $request->merge(['resolved_tagihan_ids' => $normalizedIds]);

        $validated = $request->validate([
            'resolved_tagihan_ids' => ['required', 'array', 'min:1'],
            'resolved_tagihan_ids.*' => ['required', 'integer', 'exists:tagihans,id'],
            'jumlah_bayar' => ['required', 'numeric', 'min:1000'],
            'metode_bayar' => ['required', 'in:Tunai,Transfer'],
            'tgl_bayar' => ['required', 'date', 'before_or_equal:today'],
            'bukti_transfer' => ['nullable', 'file', 'mimes:jpg,jpeg,png', 'max:2048'],
        ], [
            'resolved_tagihan_ids.required' => 'Pilih minimal satu bulan tagihan yang ingin dibayar.',
            'resolved_tagihan_ids.min' => 'Pilih minimal satu bulan tagihan yang ingin dibayar.',
            'jumlah_bayar.required' => 'Nominal pembayaran wajib diisi.',
            'tgl_bayar.before_or_equal' => 'Tanggal pembayaran tidak boleh di masa depan.',
            'jumlah_bayar.min' => 'Nominal pembayaran minimal Rp 1.000.',
            'bukti_transfer.mimes' => 'Bukti transfer harus berupa file gambar JPG atau PNG.',
            'bukti_transfer.max' => 'Ukuran file bukti transfer maksimal 2 MB.',
        ]);

        $bills = Tagihan::with(['unit', 'pembayarans'])
            ->whereIn('id', $validated['resolved_tagihan_ids'])
            ->orderBy('priode', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        if ($bills->isEmpty()) {
            return redirect()
                ->back()
                ->withInput()
                ->withErrors(['tagihan_ids' => 'Tagihan yang dipilih tidak ditemukan.']);
        }

        if ($bills->pluck('unit_id')->unique()->count() > 1) {
            return redirect()
                ->back()
                ->withInput()
                ->withErrors(['tagihan_ids' => 'Pembayaran sekaligus hanya dapat dilakukan untuk tagihan dari satu unit yang sama.']);
        }

        $alreadyPaidBill = $bills->first(fn (Tagihan $b): bool => $b->status_bayar === 'lunas');
        if ($alreadyPaidBill) {
            return redirect()
                ->back()
                ->withInput()
                ->withErrors(['tagihan_ids' => "Tagihan periode {$alreadyPaidBill->priode} sudah berstatus LUNAS."]);
        }

        $now = Carbon::now();
        $jumlahBayar = (float) $validated['jumlah_bayar'];

        $maksimalBayar = (float) $bills->sum(fn (Tagihan $b): float => $b->getSisaKewajiban($now));
        // Tidak ada sistem cicilan: nominal harus sama persis dengan sisa tagihan.
        if (abs($jumlahBayar - $maksimalBayar) >= 1) {
            return redirect()
                ->back()
                ->withInput()
                ->withErrors(['jumlah_bayar' => 'Pembayaran harus lunas. Nominal bayar harus tepat Rp '.number_format($maksimalBayar, 0, ',', '.').' (termasuk denda).']);
        }

        $metodeBayar = (string) $validated['metode_bayar'];
        $tglBayar = (string) $validated['tgl_bayar'];
        $buktiTransferPath = ($metodeBayar === 'Transfer' && $request->hasFile('bukti_transfer'))
            ? $request->file('bukti_transfer')->store('bukti_transfer', 'local')
            : null;
        $unit = $bills->first()->unit;
        $user = Auth::user();

        if ($bills->count() === 1) {
            /** @var Tagihan $tagihan */
            $tagihan = $bills->first();
            $dendaEfektif = $tagihan->getDendaEfektif($now);

            $createdPembayaran = null;

            DB::transaction(function () use ($tagihan, $jumlahBayar, $metodeBayar, $tglBayar, $buktiTransferPath, $dendaEfektif, &$createdPembayaran): void {
                $createdPembayaran = Pembayaran::create([
                    'tagihan_id' => $tagihan->id,
                    'jumlah_bayar' => $jumlahBayar,
                    'metode_bayar' => $metodeBayar,
                    'bukti_transfer' => $buktiTransferPath,
                    'tgl_bayar' => $tglBayar,
                    'status_pembayaran' => 'Sukses',
                ]);

                $tagihan->denda = $dendaEfektif;
                $tagihan->status_bayar = 'lunas';

                $tagihan->save();
            });

            $periodeLabel = preg_match('/^\d{4}-\d{2}$/', (string) $tagihan->priode) === 1
                ? Carbon::createFromFormat('!Y-m', (string) $tagihan->priode)->translatedFormat('M Y')
                : (string) $tagihan->priode;
            $dendaLog = $dendaEfektif > 0 ? ' (termasuk denda Rp '.number_format($dendaEfektif, 0, ',', '.').')' : '';

            AuditLog::create([
                'user_id' => $user->id,
                'aktivitas' => 'Mencatat pembayaran Rp '.number_format($jumlahBayar, 0, ',', '.')." ({$metodeBayar}) untuk Unit {$unit->nomor_rumah} periode {$periodeLabel}{$dendaLog} - Status: {$tagihan->status_bayar}",
                'ip_address' => $request->ip(),
                'timestamp' => $now,
            ]);

            $sisaBulanLain = Tagihan::query()
                ->where('unit_id', $unit->id)
                ->where('status_bayar', '!=', 'lunas')
                ->orderBy('priode', 'asc')
                ->get();

            $sisaNote = $sisaBulanLain->count() > 0
                ? " Masih tersisa {$sisaBulanLain->count()} bulan tunggakan lainnya pada unit ini."
                : '';

            $notaPrompt = [
                'unit' => $unit->nomor_rumah,
                'warga' => $unit->nama_pemilik,
                'total' => $jumlahBayar,
                'metode' => $metodeBayar,
                'status' => strtoupper((string) $tagihan->status_bayar),
                'notas' => $createdPembayaran ? [[
                    'id' => $createdPembayaran->id,
                    'periode' => $periodeLabel,
                    'url' => route('admin.nota.cetak', $createdPembayaran->id),
                ]] : [],
            ];

            return redirect()
                ->route('admin.pembayaran')
                ->with('pembayaran_success', "Pembayaran periode {$periodeLabel} untuk Unit {$unit->nomor_rumah} berhasil dicatat dengan status ".strtoupper($tagihan->status_bayar).'.'.$sisaNote)
                ->with('pembayaran_nota_prompt', $notaPrompt);
        }

        // Pembayaran beberapa bulan / sekaligus
        $totalKewajibanTerpilih = (float) $bills->sum(fn (Tagihan $b): float => $b->getSisaKewajiban($now));
        $totalDendaDibayar = 0.0;
        $periodeLabels = [];
        $createdNotas = [];

        DB::transaction(function () use ($bills, $metodeBayar, $tglBayar, $buktiTransferPath, $now, &$totalDendaDibayar, &$periodeLabels, &$createdNotas): void {
            foreach ($bills as $bill) {
                $dendaEfektif = $bill->getDendaEfektif($now);
                $sisaBill = $bill->getSisaKewajiban($now);
                $totalDendaDibayar += $dendaEfektif;

                $pembayaran = Pembayaran::create([
                    'tagihan_id' => $bill->id,
                    'jumlah_bayar' => $sisaBill,
                    'metode_bayar' => $metodeBayar,
                    'bukti_transfer' => $buktiTransferPath,
                    'tgl_bayar' => $tglBayar,
                    'status_pembayaran' => 'Sukses',
                ]);

                $bill->denda = $dendaEfektif;
                $bill->status_bayar = 'lunas';
                $bill->save();

                $label = preg_match('/^\d{4}-\d{2}$/', (string) $bill->priode) === 1
                    ? Carbon::createFromFormat('!Y-m', (string) $bill->priode)->translatedFormat('M Y')
                    : (string) $bill->priode;

                $periodeLabels[] = $label;
                $createdNotas[] = [
                    'id' => $pembayaran->id,
                    'periode' => $label,
                    'url' => route('admin.nota.cetak', $pembayaran->id),
                ];
            }
        });

        $daftarPeriodeStr = implode(', ', $periodeLabels);
        $dendaLog = $totalDendaDibayar > 0 ? ' (termasuk total denda Rp '.number_format($totalDendaDibayar, 0, ',', '.').')' : '';

        AuditLog::create([
            'user_id' => $user->id,
            'aktivitas' => 'Mencatat pembayaran sekaligus '.$bills->count().' bulan ('.$daftarPeriodeStr.') sebesar Rp '.number_format($totalKewajibanTerpilih, 0, ',', '.')." ({$metodeBayar}) untuk Unit {$unit->nomor_rumah}{$dendaLog} - Status: lunas",
            'ip_address' => $request->ip(),
            'timestamp' => $now,
        ]);

        $sisaBulanLain = Tagihan::query()
            ->where('unit_id', $unit->id)
            ->where('status_bayar', '!=', 'lunas')
            ->orderBy('priode', 'asc')
            ->first();

        $redirectParams = $sisaBulanLain ? ['tagihan_id' => $sisaBulanLain->id] : [];

        return redirect()
            ->route('admin.pembayaran', $redirectParams)
            ->with('pembayaran_success', "Pembayaran sekaligus {$bills->count()} bulan ({$daftarPeriodeStr}) untuk Unit {$unit->nomor_rumah} sebesar Rp ".number_format($totalKewajibanTerpilih, 0, ',', '.').' berhasil dicatat (LUNAS).')
            ->with('pembayaran_nota_prompt', [
                'unit' => $unit->nomor_rumah,
                'warga' => $unit->nama_pemilik,
                'total' => $totalKewajibanTerpilih,
                'metode' => $metodeBayar,
                'status' => 'LUNAS',
                'notas' => $createdNotas,
            ]);
    }

    /**
     * Tampilkan file bukti transfer pembayaran yang tersimpan di folder privat.
     */
    public function lihatBuktiTransfer(int $id)
    {
        $pembayaran = Pembayaran::findOrFail($id);

        if (! $pembayaran->bukti_transfer || ! Storage::disk('local')->exists($pembayaran->bukti_transfer)) {
            abort(404, 'Bukti transfer tidak ditemukan.');
        }

        return response()->file(Storage::disk('local')->path($pembayaran->bukti_transfer));
    }

    /**
     * 5. Riwayat Pembayaran & Cetak Nota
     * Sesuai SRS Page 12 & Lampiran B (e)
     */
    public function riwayatPembayaran(Request $request)
    {
        $now = Carbon::now();
        $periodeStr = $now->translatedFormat('F Y');
        $bloks = BlokHunian::orderBy('nama_blok')->get();

        $selectedPeriode = $request->has('periode') ? (string) $request->get('periode') : $now->format('Y-m');
        $selectedBlok = $request->get('blok');
        $selectedMetode = $request->get('metode');
        $selectedStatus = $request->get('status');

        $ymExpression = DB::getDriverName() === 'sqlite'
            ? "DISTINCT strftime('%Y-%m', tgl_bayar) as ym"
            : "DISTINCT DATE_FORMAT(tgl_bayar, '%Y-%m') as ym";

        $existingPaymentMonths = Pembayaran::query()
            ->selectRaw($ymExpression)
            ->pluck('ym')
            ->filter()
            ->all();
        $periodeOptions = $this->buildPeriodeOptions($existingPaymentMonths);

        $query = Pembayaran::with(['tagihan.unit.blok'])
            ->when($selectedPeriode !== '' && preg_match('/^\d{4}-\d{2}$/', $selectedPeriode) === 1, function ($q) use ($selectedPeriode) {
                [$year, $month] = explode('-', $selectedPeriode);
                $q->whereYear('tgl_bayar', (int) $year)->whereMonth('tgl_bayar', (int) $month);
            })
            ->when($selectedBlok, function ($q) use ($selectedBlok) {
                $q->whereHas('tagihan.unit', function ($u) use ($selectedBlok) {
                    $u->where('blok_id', $selectedBlok);
                });
            })
            ->when($selectedMetode, function ($q) use ($selectedMetode) {
                $q->where('metode_bayar', $selectedMetode);
            })
            ->when($selectedStatus, function ($q) use ($selectedStatus) {
                $q->whereHas('tagihan', function ($t) use ($selectedStatus) {
                    $t->where('status_bayar', $selectedStatus);
                });
            })
            ->latest('tgl_bayar');

        $pembayarans = $query->paginate(12)->withQueryString();
        $totalTerflagCount = BacaanMeter::where('status_verifikasi', 'ter_flag')->count();

        return view('admin.riwayat-pembayaran', compact('pembayarans', 'bloks', 'periodeStr', 'periodeOptions', 'selectedPeriode', 'selectedBlok', 'selectedMetode', 'selectedStatus', 'totalTerflagCount'));
    }

    /**
     * Cetak Nota dari Riwayat Pembayaran (HTML Preview atau DomPDF)
     */
    public function cetakNota(
        $id,
        Request $request,
        BatchTagihanService $batchTagihanService
    ) {
        $pembayaran = Pembayaran::with(['tagihan.unit.blok', 'tagihan.bacaanMeter'])->findOrFail($id);
        $tagihan = $pembayaran->tagihan;
        $user = Auth::user();
        $notaData = $this->prepareNotaViewData($tagihan, $batchTagihanService);

        $isLunas = $tagihan->status_bayar === 'lunas';

        if (! $isLunas && ($request->query('format') === 'pdf' || $request->boolean('download'))) {
            return redirect()
                ->route('admin.nota.cetak', $pembayaran->id)
                ->with('error', 'Tagihan belum dilunasi. Nota PDF hanya dapat dicetak setelah pembayaran lunas.');
        }

        AuditLog::create([
            'user_id' => $user->id,
            'aktivitas' => ($isLunas ? 'Mencetak' : 'Melihat pratinjau')." nota rekening air untuk Unit {$tagihan->unit->nomor_rumah}",
            'ip_address' => $request->ip(),
            'timestamp' => Carbon::now(),
        ]);

        if ($request->query('format') === 'pdf' || $request->boolean('download')) {
            return $this->renderNotaPdfResponse($tagihan, $pembayaran, $notaData, $request->boolean('download'));
        }

        return view('admin.nota-cetak', array_merge($notaData, [
            'tagihan' => $tagihan,
            'pembayaran' => $pembayaran,
        ]));
    }

    /**
     * Render Nota Rekening Air menjadi PDF (DomPDF, setengah lembar continuous form 9,5 x 5,5 inci) dengan logo tertanam base64.
     *
     * @param  array<string, mixed>  $notaData
     */
    private function renderNotaPdfResponse(
        Tagihan $tagihan,
        ?Pembayaran $pembayaran,
        array $notaData,
        bool $download = false
    ) {
        $pdf = Pdf::loadView('admin.nota-cetak-pdf', array_merge($notaData, [
            'tagihan' => $tagihan,
            'pembayaran' => $pembayaran,
            'logoDataUri' => $this->getLogoAristaDataUri(),
        ]))->setPaper([0, 0, 684, 396]);

        $safeUnit = preg_replace('/[^A-Za-z0-9\-_]/', '_', (string) ($tagihan->unit->nomor_rumah ?? 'unit'));
        $safePriode = preg_replace('/[^A-Za-z0-9\-_]/', '_', (string) ($tagihan->priode ?? date('Y-m')));
        $filename = "Nota_Air_{$safeUnit}_{$safePriode}.pdf";

        return $download ? $pdf->download($filename) : $pdf->stream($filename);
    }

    /**
     * Mengambil data URI base64 logo resmi PT. Arista Jaya agar 100% terbaca di DomPDF.
     * Memprioritaskan format JPEG karena DomPDF dapat merendernya tanpa ekstensi PHP GD.
     */
    private function getLogoAristaDataUri(): ?string
    {
        $candidates = [
            ['path' => public_path('images/logo-arista-jaya.jpg'), 'mime' => 'image/jpeg'],
            ['path' => public_path('images/logo-arista-kop.jpg'), 'mime' => 'image/jpeg'],
        ];

        if (function_exists('imagecreatefrompng')) {
            $candidates[] = ['path' => public_path('images/logo-arista-jaya.png'), 'mime' => 'image/png'];
        }

        foreach ($candidates as $candidate) {
            if (! is_file($candidate['path'])) {
                continue;
            }

            $bytes = @file_get_contents($candidate['path']);
            if ($bytes !== false) {
                return 'data:'.$candidate['mime'].';base64,'.base64_encode($bytes);
            }
        }

        return null;
    }

    /**
     * Menyiapkan rincian blok tarif dinamis untuk tampilan nota cetak.
     *
     * @return array{rincianTarif: array<string, mixed>}
     */
    private function prepareNotaViewData(Tagihan $tagihan, BatchTagihanService $batchTagihanService): array
    {
        return [
            'rincianTarif' => $batchTagihanService->hitungTagihanProgresif((float) ($tagihan->volume_pemakaian ?? 0)),
        ];
    }

    /**
     * Helper agregasi data Laporan Bulanan (Per Blok) sesuai filter Bulan, Tahun, Blok, dan Status.
     *
     * @return array<string, mixed>
     */
    private function buildLaporanBulananData(Request $request): array
    {
        $now = Carbon::now();
        $selectedBulan = max(1, min(12, (int) $request->query('bulan', $now->month)));
        $selectedTahun = max(2020, min(2099, (int) $request->query('tahun', $now->year)));
        $selectedBlok = $request->query('blok');
        $selectedStatus = trim((string) $request->query('status', ''));

        $periodeKey = sprintf('%04d-%02d', $selectedTahun, $selectedBulan);

        $bulanNames = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ];
        $bulanShort = [
            1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
            5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
            9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
        ];

        $periodeLabel = ($bulanNames[$selectedBulan] ?? 'Bulan').' '.$selectedTahun;
        $periodeFileSuffix = ($bulanShort[$selectedBulan] ?? 'Bln').$selectedTahun;

        $bloks = BlokHunian::withCount('unitHunians')->orderBy('nama_blok')->get();

        // Satu kueri agregasi terkelompok per blok untuk periode terpilih (anti N+1)
        $statsQuery = Tagihan::query()
            ->join('unit_hunians', 'tagihans.unit_id', '=', 'unit_hunians.id')
            ->where('tagihans.priode', $periodeKey)
            ->when($selectedBlok, function ($q) use ($selectedBlok) {
                $q->where('unit_hunians.blok_id', (int) $selectedBlok);
            })
            ->when($selectedStatus !== '' && $selectedStatus !== 'semua', function ($q) use ($selectedStatus) {
                if ($selectedStatus === 'lunas') {
                    $q->where('tagihans.status_bayar', 'lunas');
                } elseif ($selectedStatus === 'belum_lunas') {
                    $q->where('tagihans.status_bayar', '!=', 'lunas');
                }
            })
            ->selectRaw("
                unit_hunians.blok_id,
                COUNT(DISTINCT tagihans.unit_id) AS unit_count,
                COUNT(tagihans.id) AS transaksi_count,
                COALESCE(SUM(tagihans.volume_pemakaian), 0) AS total_vol,
                COALESCE(SUM(tagihans.total_tagihan), 0) AS total_tagihan,
                COALESCE(SUM(CASE WHEN tagihans.status_bayar = 'lunas' THEN tagihans.total_tagihan ELSE 0 END), 0) AS total_bayar
            ")
            ->groupBy('unit_hunians.blok_id')
            ->get()
            ->keyBy('blok_id');

        $rekapBlok = [];
        $grandTotalTagihan = 0.0;
        $grandTotalTerbayar = 0.0;
        $grandTotalVolume = 0.0;
        $grandTotalUnit = 0;
        $transaksiCount = 0;

        foreach ($bloks as $blok) {
            if ($selectedBlok && (int) $selectedBlok !== (int) $blok->id) {
                continue;
            }

            $row = $statsQuery->get($blok->id);
            $unitCount = (int) ($row->unit_count ?? 0);
            $rowTransaksi = (int) ($row->transaksi_count ?? 0);
            $totalVol = (float) ($row->total_vol ?? 0);
            $totalTagihan = (float) ($row->total_tagihan ?? 0);
            $totalBayar = (float) ($row->total_bayar ?? 0);

            $rekapBlok[] = [
                'nama' => $blok->nama_blok,
                'jumlah_unit' => $unitCount,
                'total_pemakaian' => $totalVol,
                'total_tagihan' => $totalTagihan,
                'terbayar' => $totalBayar,
                'sisa' => max(0, $totalTagihan - $totalBayar),
            ];

            $grandTotalUnit += $unitCount;
            $transaksiCount += $rowTransaksi;
            $grandTotalVolume += $totalVol;
            $grandTotalTagihan += $totalTagihan;
            $grandTotalTerbayar += $totalBayar;
        }

        $grandBelumLunas = max(0, $grandTotalTagihan - $grandTotalTerbayar);

        $selectedBlokModel = $selectedBlok ? $bloks->firstWhere('id', (int) $selectedBlok) : null;
        $selectedBlokName = $selectedBlokModel ? $selectedBlokModel->nama_blok : 'Semua Blok';
        $selectedStatusLabel = match ($selectedStatus) {
            'lunas' => 'Lunas',
            'belum_lunas' => 'Belum Lunas',
            default => 'Semua',
        };

        return [
            'bloks' => $bloks,
            'bulanNames' => $bulanNames,
            'selectedBulan' => $selectedBulan,
            'selectedTahun' => $selectedTahun,
            'selectedBlok' => $selectedBlok,
            'selectedStatus' => $selectedStatus,
            'selectedBlokName' => $selectedBlokName,
            'selectedStatusLabel' => $selectedStatusLabel,
            'periodeKey' => $periodeKey,
            'periodeLabel' => $periodeLabel,
            'periodeStr' => $periodeLabel,
            'periodeFileSuffix' => $periodeFileSuffix,
            'rekapBlok' => $rekapBlok,
            'transaksiCount' => $transaksiCount,
            'grandTotalUnit' => $grandTotalUnit,
            'grandTotalVolume' => $grandTotalVolume,
            'grandTotalTagihan' => $grandTotalTagihan,
            'grandTotalTerbayar' => $grandTotalTerbayar,
            'grandBelumLunas' => $grandBelumLunas,
        ];
    }

    /**
     * 6. Laporan Rekapitulasi Bulanan & Harian + Ekspor PDF
     * Sesuai SRS Page 13 & Lampiran B (f)
     */
    public function laporan(Request $request)
    {
        $now = Carbon::now();
        $mode = $request->get('mode', 'bulanan'); // bulanan | harian

        $bulanan = $this->buildLaporanBulananData($request);
        $harian = $this->buildLaporanHarianData($request, $bulanan['selectedBlok']);
        $totalTerflagCount = BacaanMeter::where('status_verifikasi', 'ter_flag')->count();

        return view('admin.laporan', array_merge($bulanan, $harian, [
            'mode' => $mode,
            'totalTerflagCount' => $totalTerflagCount,
        ]));
    }

    /**
     * Menyusun data Laporan Harian (Per Hari) untuk tampilan layar, cetak laporan, dan PDF.
     */
    private function buildLaporanHarianData(Request $request, ?int $selectedBlok = null): array
    {
        $now = Carbon::now();
        $selectedTanggal = $request->get('tanggal', $now->format('Y-m-d'));
        $tanggalFormatted = Carbon::parse($selectedTanggal)->translatedFormat('d F Y');
        $selectedBlokId = $selectedBlok ?? ($request->filled('blok') ? (int) $request->get('blok') : null);
        $selectedBlokName = $selectedBlokId
            ? (BlokHunian::find($selectedBlokId)?->nama_blok ?? 'Semua Blok')
            : 'Semua Blok';

        $pembayaranHarian = Pembayaran::with(['tagihan.unit.blok'])
            ->whereDate('tgl_bayar', $selectedTanggal)
            ->when($selectedBlokId, function ($q) use ($selectedBlokId) {
                $q->whereHas('tagihan.unit', function ($u) use ($selectedBlokId) {
                    $u->where('blok_id', $selectedBlokId);
                });
            })
            ->latest('created_at')
            ->get();

        $bacaanHarian = BacaanMeter::with(['unit.blok', 'petugas'])
            ->whereDate('created_at', $selectedTanggal)
            ->when($selectedBlokId, function ($q) use ($selectedBlokId) {
                $q->whereHas('unit', function ($u) use ($selectedBlokId) {
                    $u->where('blok_id', $selectedBlokId);
                });
            })
            ->latest('created_at')
            ->get();

        $harianTotalMasuk = (float) $pembayaranHarian->sum('jumlah_bayar');
        $harianTotalTunai = (float) $pembayaranHarian->where('metode_bayar', 'Tunai')->sum('jumlah_bayar');
        $harianTotalTransfer = (float) $pembayaranHarian->where('metode_bayar', 'Transfer')->sum('jumlah_bayar');
        $harianJumlahTransaksi = $pembayaranHarian->count();
        $harianJumlahBacaan = $bacaanHarian->count();
        $harianTotalVolume = (float) $bacaanHarian->sum(fn ($b) => max(0, (float) $b->angka_meter - (float) $b->angka_meter_bulanlalu));

        return [
            'selectedTanggal' => $selectedTanggal,
            'tanggalFormatted' => $tanggalFormatted,
            'selectedBlokName' => $selectedBlokName,
            'pembayaranHarian' => $pembayaranHarian,
            'bacaanHarian' => $bacaanHarian,
            'harianTotalMasuk' => $harianTotalMasuk,
            'harianTotalTunai' => $harianTotalTunai,
            'harianTotalTransfer' => $harianTotalTransfer,
            'harianJumlahTransaksi' => $harianJumlahTransaksi,
            'harianJumlahBacaan' => $harianJumlahBacaan,
            'harianTotalVolume' => $harianTotalVolume,
        ];
    }

    /**
     * Ekspor Laporan (Bulanan atau Harian) ke PDF via DomPDF (dengan pencegahan cetak PDF kosong)
     */
    public function exportLaporanPdf(Request $request)
    {
        $mode = $request->get('mode', 'bulanan');

        if ($mode === 'harian') {
            $data = $this->buildLaporanHarianData($request);

            if ($data['harianJumlahTransaksi'] === 0 && $data['harianJumlahBacaan'] === 0) {
                return redirect()
                    ->route('admin.laporan', $request->query())
                    ->with('error', 'Tidak ada data transaksi atau pencatatan pada tanggal terpilih');
            }

            $filename = "Laporan_Harian_{$data['selectedTanggal']}.pdf";

            AuditLog::create([
                'user_id' => Auth::id(),
                'aktivitas' => "Mengekspor laporan harian tanggal {$data['tanggalFormatted']} format PDF ({$filename})",
                'ip_address' => $request->ip(),
                'timestamp' => Carbon::now(),
            ]);

            $pdf = Pdf::loadView('admin.laporan-harian-pdf', $data)
                ->setPaper('a4', 'portrait');

            return $pdf->download($filename);
        }

        $data = $this->buildLaporanBulananData($request);

        // Pencegahan cetak PDF kosong jika periode belum memiliki data transaksi (TC_059)
        if ($data['transaksiCount'] === 0) {
            return redirect()
                ->route('admin.laporan', $request->query())
                ->with('error', 'Tidak ada data transaksi pada periode terpilih');
        }

        $filename = "Laporan_Bulanan_{$data['periodeFileSuffix']}.pdf";

        AuditLog::create([
            'user_id' => Auth::id(),
            'aktivitas' => "Mengekspor laporan rekapitulasi bulanan periode {$data['periodeLabel']} format PDF ({$filename})",
            'ip_address' => $request->ip(),
            'timestamp' => Carbon::now(),
        ]);

        $pdf = Pdf::loadView('admin.laporan-pdf', $data)
            ->setPaper('a4', 'portrait');

        return $pdf->download($filename);
    }

    /**
     * 7. Data Master (Unit, Tarif Progresif, Petugas, Blok)
     * Sesuai SRS Page 14 & Lampiran B (g)
     */
    public function master(Request $request, MeterPhotoStorageService $photoStorage)
    {
        $now = Carbon::now();
        $periodeStr = $now->translatedFormat('F Y');

        $activeTab = $request->get('tab', 'unit'); // unit | tarif | petugas | blok

        $bloks = BlokHunian::withCount('unitHunians')->orderBy('nama_blok')->get();
        $tarifs = TarifAir::orderBy('batas_bawah')->get();
        $petugasList = User::role('petugas')->get();

        $selectedBlok = $request->get('blok');
        $selectedStatus = $request->get('status');

        $cari = trim((string) $request->get('cari'));

        $units = UnitHunian::with('blok')
            ->when($cari !== '', function ($q) use ($cari) {
                // K142, K.142, dan K 142 dianggap sama dengan K-142.
                $nomor = str_replace(['-', '.', ' '], '', $cari);
                $q->where(function ($w) use ($cari, $nomor) {
                    $w->where('nama_pemilik', 'like', "%{$cari}%");
                    if ($nomor !== '') {
                        $w->orWhereRaw("REPLACE(nomor_rumah, '-', '') LIKE ?", ["{$nomor}%"]);
                    }
                });
            })
            ->when($selectedBlok, function ($q) use ($selectedBlok) {
                $q->where('blok_id', $selectedBlok);
            })
            ->when($selectedStatus, function ($q) use ($selectedStatus) {
                $q->where('status_huni', $selectedStatus);
            })
            ->orderBy('nomor_rumah')
            ->paginate(15)
            ->withQueryString();

        $bacaanTerakhir = $activeTab === 'unit'
            ? $units->getCollection()->mapWithKeys(fn (UnitHunian $u) => [$u->id => $u->bacaanTerakhir()])
            : collect();

        $totalUnitsCount = UnitHunian::count();
        $totalBloksCount = $bloks->count();
        $totalTarifsCount = $tarifs->count();
        $totalTerflagCount = BacaanMeter::where('status_verifikasi', 'ter_flag')->count();
        $petugasUtama = $petugasList->first()?->name ?? 'Belum Ditugaskan';

        $blokMasterRows = BacaanMeter::query()
            ->join('unit_hunians', 'bacaan_meters.unit_id', '=', 'unit_hunians.id')
            ->where('bacaan_meters.bulan', $now->month)
            ->where('bacaan_meters.tahun', $now->year)
            ->whereIn('bacaan_meters.status_verifikasi', ['valid', 'ter_flag'])
            ->selectRaw('unit_hunians.blok_id, COUNT(DISTINCT bacaan_meters.unit_id) AS tercatat_count, SUM(CASE WHEN (bacaan_meters.angka_meter - bacaan_meters.angka_meter_bulanlalu) > 0 THEN (bacaan_meters.angka_meter - bacaan_meters.angka_meter_bulanlalu) ELSE 0 END) AS total_volume')
            ->groupBy('unit_hunians.blok_id')
            ->get()
            ->keyBy('blok_id');

        $blokMasterStats = [];
        foreach ($bloks as $b) {
            $row = $blokMasterRows->get($b->id);
            $blokMasterStats[$b->id] = [
                'tercatat' => (int) ($row->tercatat_count ?? 0),
                'volume' => (int) ($row->total_volume ?? 0),
            ];
        }

        $photoArchiveSummary = $photoStorage->getArchiveSummary();

        return view('admin.master', compact(
            'activeTab',
            'units',
            'bacaanTerakhir',
            'bloks',
            'tarifs',
            'petugasList',
            'petugasUtama',
            'blokMasterStats',
            'totalUnitsCount',
            'totalBloksCount',
            'totalTarifsCount',
            'totalTerflagCount',
            'photoArchiveSummary',
            'periodeStr'
        ));
    }

    /**
     * Bersihkan berkas foto meteran arsip (> retensi bulan, status valid, tagihan lunas)
     */
    public function cleanupArchivedPhotos(Request $request, MeterPhotoStorageService $photoStorage)
    {
        $result = $photoStorage->cleanupExpiredArchivePhotos();
        $freedSize = $photoStorage->formatBytes($result['reclaimed_bytes']);
        $tab = $request->input('tab', 'unit');

        AuditLog::create([
            'user_id' => Auth::id(),
            'aktivitas' => "Membersihkan arsip foto meteran (> {$result['retention_months']} bulan & lunas): {$result['cleaned_records']} catatan, {$result['deleted_files']} berkas ({$freedSize})",
            'ip_address' => $request->ip(),
            'timestamp' => Carbon::now(),
        ]);

        if ($result['cleaned_records'] === 0) {
            return redirect()
                ->route('admin.master', ['tab' => $tab])
                ->with('success', "Belum ada arsip foto valid & lunas yang melewati batas {$result['retention_months']} bulan untuk dibersihkan.");
        }

        return redirect()
            ->route('admin.master', ['tab' => $tab])
            ->with('success', "Berhasil membersihkan {$result['cleaned_records']} catatan arsip foto ({$result['deleted_files']} berkas dihapus, hemat {$freedSize}).");
    }

    /**
     * Tambah Unit Baru pada Data Master
     */
    public function storeUnit(Request $request)
    {
        $request->validate([
            'nomor_rumah' => 'required|string|max:50',
            'nama_pemilik' => 'required|string|max:255',
            'blok_id' => 'required|exists:blok_hunians,id',
            'nomor_wa' => 'nullable|string|max:30',
        ], [
            'nomor_rumah.required' => 'Data unit tidak tersimpan karena Nomor Unit wajib diisi.',
            'nama_pemilik.required' => 'Data unit tidak tersimpan karena Nama Pemilik wajib diisi.',
            'blok_id.required' => 'Data unit tidak tersimpan karena Blok Hunian wajib dipilih.',
        ]);

        $nomorRumah = trim((string) $request->input('nomor_rumah'));

        if (UnitHunian::query()->whereRaw('LOWER(nomor_rumah) = ?', [strtolower($nomorRumah)])->exists()) {
            return redirect()
                ->route('admin.master', ['tab' => 'unit'])
                ->withInput()
                ->with('error', "Data unit tidak tersimpan karena Nomor Unit '{$nomorRumah}' sudah terdaftar di sistem.");
        }

        UnitHunian::create([
            'nomor_rumah' => $nomorRumah,
            'nama_pemilik' => trim((string) $request->input('nama_pemilik')),
            'blok_id' => $request->blok_id,
            'nomor_wa' => $request->nomor_wa ?? '0812'.rand(10000000, 99999999),
            'status_huni' => 'Dihuni',
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'aktivitas' => "Menambahkan unit hunian baru: {$nomorRumah} atas nama {$request->nama_pemilik}",
            'ip_address' => $request->ip(),
            'timestamp' => Carbon::now(),
        ]);

        return redirect()->route('admin.master', ['tab' => 'unit'])->with('success', "Unit {$nomorRumah} berhasil ditambahkan ke Data Master.");
    }

    /**
     * Update data Unit Hunian (Kelola)
     */
    public function updateUnit(Request $request, int|string $id)
    {
        $unit = UnitHunian::findOrFail($id);

        $request->validate([
            'nomor_rumah' => 'required|string|max:50',
            'nama_pemilik' => 'required|string|max:255',
            'blok_id' => 'required|exists:blok_hunians,id',
            'nomor_wa' => 'nullable|string|max:30',
            'status_huni' => 'required|in:Dihuni,Kosong',
        ]);

        $nomorRumah = trim((string) $request->input('nomor_rumah'));

        if (UnitHunian::query()->where('id', '!=', $unit->id)->whereRaw('LOWER(nomor_rumah) = ?', [strtolower($nomorRumah)])->exists()) {
            return redirect()
                ->route('admin.master', ['tab' => 'unit'])
                ->withInput()
                ->with('error', "Data unit tidak tersimpan karena Nomor Unit '{$nomorRumah}' sudah terdaftar di sistem.");
        }

        $unit->update([
            'nomor_rumah' => $nomorRumah,
            'nama_pemilik' => trim((string) $request->input('nama_pemilik')),
            'blok_id' => $request->blok_id,
            'nomor_wa' => $request->nomor_wa ?? $unit->nomor_wa,
            'status_huni' => $request->status_huni,
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'aktivitas' => "Memperbarui data unit: {$unit->nomor_rumah} ({$unit->nama_pemilik})",
            'ip_address' => $request->ip(),
            'timestamp' => Carbon::now(),
        ]);

        return redirect()->route('admin.master', ['tab' => 'unit'])->with('success', "Data unit {$unit->nomor_rumah} berhasil diperbarui.");
    }

    /**
     * Pengajuan ganti meter dari warga: pencatatan berikutnya dihitung dari 0.
     * Catatan dan tagihan bulan sebelumnya tidak diubah.
     */
    public function gantiMeter(Request $request, int|string $id)
    {
        $validated = $request->validate([
            'bacaan_id' => ['required', 'integer'],
            'catatan' => ['required', 'string', 'max:500'],
        ], [
            'catatan.required' => 'Isi laporan warga atau alasan penggantian meter.',
        ]);

        $unit = UnitHunian::findOrFail($id);
        $bacaan = $unit->bacaanTerakhir();
        $kembali = redirect()->route('admin.master', ['tab' => 'unit', 'cari' => $unit->nomor_rumah]);

        // Petugas bisa saja mencatat rumah ini setelah halaman admin dibuka.
        if (! $bacaan || (int) $bacaan->id !== (int) $validated['bacaan_id']) {
            return $kembali->with('error', "Catatan meter Unit {$unit->nomor_rumah} baru saja berubah. Periksa lagi angkanya, lalu ulangi.");
        }

        if ($bacaan->status_verifikasi === 'ter_flag') {
            return redirect()->route('admin.terflag', ['id' => $bacaan->id])
                ->with('error', "Unit {$unit->nomor_rumah} masih punya catatan yang perlu ditinjau. Selesaikan dulu di sini.");
        }

        $unit->update(['ganti_meter_bacaan_id' => $bacaan->id]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'aktivitas' => "Mencatat pengajuan ganti meter unit {$unit->nomor_rumah}: angka bulan lalu {$bacaan->angka_meter} direset ke 0. Alasan: {$validated['catatan']}",
            'ip_address' => $request->ip(),
            'timestamp' => Carbon::now(),
        ]);

        return $kembali->with('success', "Meter Unit {$unit->nomor_rumah} dicatat sudah diganti. Pencatatan berikutnya dihitung dari 0.");
    }

    /**
     * Batalkan reset ganti meter selama meter baru belum dicatat.
     */
    public function batalGantiMeter(Request $request, int|string $id)
    {
        $unit = UnitHunian::findOrFail($id);
        $unit->update(['ganti_meter_bacaan_id' => null]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'aktivitas' => "Membatalkan pengajuan ganti meter unit {$unit->nomor_rumah}",
            'ip_address' => $request->ip(),
            'timestamp' => Carbon::now(),
        ]);

        return redirect()->route('admin.master', ['tab' => 'unit', 'cari' => $unit->nomor_rumah])
            ->with('success', "Reset meter Unit {$unit->nomor_rumah} dibatalkan. Angka bulan lalu dipakai seperti semula.");
    }

    /**
     * Hapus Unit Hunian
     */
    public function destroyUnit(int|string $id)
    {
        $unit = UnitHunian::findOrFail($id);
        $nomor = $unit->nomor_rumah;
        $unit->delete();

        AuditLog::create([
            'user_id' => Auth::id(),
            'aktivitas' => "Menghapus unit hunian: {$nomor}",
            'ip_address' => request()->ip(),
            'timestamp' => Carbon::now(),
        ]);

        return redirect()->route('admin.master', ['tab' => 'unit'])->with('success', "Unit {$nomor} berhasil dihapus dari sistem.");
    }

    /**
     * Download format template CSV untuk impor data unit
     */
    public function downloadUnitTemplate()
    {
        $csv = "nomor_unit,blok,nama_pemilik,nomor_wa,status_huni\n";
        $csv .= "A-01,Blok A,Warga A 01,081222014309,Dihuni\n";
        $csv .= "A-02,Blok A,Warga A 02,081267712722,Dihuni\n";
        $csv .= "B-01,Blok B,Bapak Rudi,081234567890,Dihuni\n";
        $csv .= "C-05,Blok C,Ibu Rahma,081298765432,Kosong\n";

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="template_data_unit.csv"',
        ]);
    }

    /**
     * Impor data unit hunian dari file Excel / CSV
     */
    public function importUnits(Request $request)
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:5120'],
        ]);

        $file = $request->file('file');
        $path = $file->getRealPath();
        $handle = fopen($path, 'r');

        if (! $handle) {
            return back()->with('error', 'Gagal membaca berkas yang diunggah.');
        }

        $allBloks = BlokHunian::all()->keyBy(function ($item) {
            return strtolower(trim(str_replace('blok', '', $item->nama_blok)));
        });

        $sanitizeCsvCell = static function (string $value): string {
            $trimmed = trim($value);

            return ltrim($trimmed, "=+-@\t\r");
        };

        $countSuccess = 0;
        $rowNumber = 0;
        $maxRows = 2000;

        $firstLine = fgets($handle);
        rewind($handle);
        $delimiter = (strpos($firstLine, ';') !== false && strpos($firstLine, ',') === false) ? ';' : ',';

        while (($data = fgetcsv($handle, 2000, $delimiter, '"', '\\')) !== false) {
            $rowNumber++;
            if ($rowNumber > $maxRows + 1) {
                break;
            }
            if ($rowNumber === 1) {
                if (isset($data[0]) && in_array(strtolower(trim($data[0])), ['nomor_unit', 'nomor unit', 'nomor_rumah', 'unit', 'no'])) {
                    continue;
                }
            }

            if (empty($data[0])) {
                continue;
            }

            $nomorUnit = $sanitizeCsvCell((string) $data[0]);
            if ($nomorUnit === '') {
                continue;
            }
            $blokName = isset($data[1]) ? $sanitizeCsvCell((string) $data[1]) : '';
            $namaPemilik = isset($data[2]) ? $sanitizeCsvCell((string) $data[2]) : 'Warga '.$nomorUnit;
            $nomorWa = isset($data[3]) ? $sanitizeCsvCell((string) $data[3]) : '0812'.rand(10000000, 99999999);
            $statusHuni = isset($data[4]) && strtolower(trim((string) $data[4])) === 'kosong' ? 'Kosong' : 'Dihuni';

            $cleanBlokKey = strtolower(trim(str_replace('blok', '', $blokName)));
            $blok = $allBloks->get($cleanBlokKey);

            if (! $blok) {
                if (preg_match('/^ruko/i', $nomorUnit) === 1 || $cleanBlokKey === 'ruko') {
                    $blok = $allBloks->get('ruko');
                    if (! $blok) {
                        $blok = BlokHunian::firstOrCreate(
                            ['nama_blok' => 'Ruko'],
                            ['keterangan_wilayah' => 'Area Ruko Perumahan Grand Sulawesi Parepare']
                        );
                        $allBloks->put('ruko', $blok);
                    }
                } elseif (preg_match('/^([a-zA-Z])[\s.\-\d]/', $nomorUnit, $matches) === 1) {
                    $letterUpper = strtoupper($matches[1]);
                    $letterKey = strtolower($letterUpper);
                    $blok = $allBloks->get($letterKey);
                    if (! $blok) {
                        $blok = BlokHunian::firstOrCreate(
                            ['nama_blok' => 'Blok '.$letterUpper],
                            ['keterangan_wilayah' => 'Perumahan Grand Sulawesi Parepare - Blok '.$letterUpper]
                        );
                        $allBloks->put($letterKey, $blok);
                    }
                }
            }

            if (! $blok) {
                $blok = BlokHunian::first();
            }

            UnitHunian::updateOrCreate(
                ['nomor_rumah' => $nomorUnit],
                [
                    'blok_id' => $blok ? $blok->id : 1,
                    'nama_pemilik' => $namaPemilik ?: 'Warga '.$nomorUnit,
                    'nomor_wa' => $nomorWa,
                    'status_huni' => $statusHuni,
                ]
            );

            $countSuccess++;
        }

        fclose($handle);

        AuditLog::create([
            'user_id' => Auth::id(),
            'aktivitas' => "Mengimpor {$countSuccess} data unit hunian via berkas Excel/CSV",
            'ip_address' => $request->ip(),
            'timestamp' => Carbon::now(),
        ]);

        return redirect()->route('admin.master', ['tab' => 'unit'])->with('success', "Berhasil memproses dan mengimpor {$countSuccess} data unit hunian.");
    }

    /**
     * Tambah / Ubah Skema Tarif Progresif
     */
    public function storeTarif(Request $request)
    {
        $validated = $request->validate([
            'blok_konsumsi' => ['required', 'string', 'max:100'],
            'batas_bawah' => ['required', 'numeric', 'min:0'],
            'batas_atas' => ['nullable', 'numeric', 'gte:batas_bawah'],
            'tarif_per_m3' => ['required', 'numeric', 'min:0'],
        ]);

        $batasBawah = (float) $validated['batas_bawah'];
        $batasAtas = $request->filled('batas_atas') ? (float) $validated['batas_atas'] : null;

        if ($overlap = $this->findOverlappingTarif($batasBawah, $batasAtas)) {
            return redirect()
                ->route('admin.master', ['tab' => 'tarif'])
                ->withInput()
                ->with('error', "Rentang batas volume tidak boleh tumpang tindih dengan skema tarif yang sudah ada ({$overlap->blok_konsumsi}).");
        }

        TarifAir::create([
            'blok_konsumsi' => $validated['blok_konsumsi'],
            'batas_bawah' => $batasBawah,
            'batas_atas' => $batasAtas,
            'tarif_per_m3' => $validated['tarif_per_m3'],
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'aktivitas' => "Menambahkan tingkatan tarif progresif baru: {$request->blok_konsumsi} (Rp {$request->tarif_per_m3}/m³)",
            'ip_address' => $request->ip(),
            'timestamp' => Carbon::now(),
        ]);

        return redirect()->route('admin.master', ['tab' => 'tarif'])->with('success', 'Skema tarif baru berhasil disimpan.');
    }

    /**
     * Update Skema Tarif Progresif
     */
    public function updateTarif(Request $request, int|string $id)
    {
        $tarif = TarifAir::findOrFail($id);

        $validated = $request->validate([
            'blok_konsumsi' => ['required', 'string', 'max:100'],
            'batas_bawah' => ['required', 'numeric', 'min:0'],
            'batas_atas' => ['nullable', 'numeric', 'gte:batas_bawah'],
            'tarif_per_m3' => ['required', 'numeric', 'min:0'],
        ]);

        $batasBawah = (float) $validated['batas_bawah'];
        $batasAtas = $request->filled('batas_atas') ? (float) $validated['batas_atas'] : null;

        if ($overlap = $this->findOverlappingTarif($batasBawah, $batasAtas, (int) $tarif->id)) {
            return redirect()
                ->route('admin.master', ['tab' => 'tarif'])
                ->withInput()
                ->with('error', "Rentang batas volume tidak boleh tumpang tindih dengan skema tarif yang sudah ada ({$overlap->blok_konsumsi}).");
        }

        $tarif->update([
            'blok_konsumsi' => $validated['blok_konsumsi'],
            'batas_bawah' => $batasBawah,
            'batas_atas' => $batasAtas,
            'tarif_per_m3' => $validated['tarif_per_m3'],
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'aktivitas' => "Memperbarui skema tarif: {$tarif->blok_konsumsi} (Rp {$tarif->tarif_per_m3}/m³)",
            'ip_address' => $request->ip(),
            'timestamp' => Carbon::now(),
        ]);

        return redirect()->route('admin.master', ['tab' => 'tarif'])->with('success', "Skema tarif {$tarif->blok_konsumsi} berhasil diperbarui.");
    }

    /**
     * Periksa apakah rentang volume tarif baru tumpang tindih dengan tier tarif existing.
     */
    private function findOverlappingTarif(float $batasBawah, ?float $batasAtas, ?int $ignoreId = null): ?TarifAir
    {
        $newUpper = $batasAtas ?? INF;

        $existingTiers = TarifAir::query()
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->orderBy('batas_bawah')
            ->get();

        foreach ($existingTiers as $tier) {
            $existingLower = (float) $tier->batas_bawah;
            $existingUpper = $tier->batas_atas !== null ? (float) $tier->batas_atas : INF;

            if ($batasBawah <= $existingUpper && $newUpper >= $existingLower) {
                return $tier;
            }
        }

        return null;
    }

    /**
     * Hapus Skema Tarif Progresif
     */
    public function destroyTarif(Request $request, int|string $id)
    {
        $tarif = TarifAir::findOrFail($id);
        $label = $tarif->blok_konsumsi;

        if ($tarif->tagihans()->exists()) {
            return redirect()->route('admin.master', ['tab' => 'tarif'])
                ->with('error', "Skema tarif {$label} tidak dapat dihapus karena sudah digunakan pada data tagihan.");
        }

        $tarif->delete();

        AuditLog::create([
            'user_id' => Auth::id(),
            'aktivitas' => "Menghapus skema tarif progresif: {$label}",
            'ip_address' => $request->ip(),
            'timestamp' => Carbon::now(),
        ]);

        return redirect()->route('admin.master', ['tab' => 'tarif'])->with('success', "Skema tarif {$label} berhasil dihapus.");
    }

    /**
     * Tambah Petugas Lapangan Baru pada Data Master
     */
    public function storePetugas(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|max:255',
            'password' => 'required|string|min:8',
            'zona_type' => 'nullable|string',
            'zona_blok' => 'nullable|array',
        ]);

        $emailInput = strtolower(trim((string) $request->input('email')));
        if (! str_contains($emailInput, '@')) {
            $emailInput = strtolower(str_replace(' ', '', $emailInput)).'@grandsul.web.id';
        }

        // Validasi keunikan email (case-insensitive)
        if (User::query()->whereRaw('LOWER(email) = ?', [$emailInput])->exists()) {
            return redirect()
                ->route('admin.master', ['tab' => 'petugas'])
                ->withInput()
                ->with('error', "Data petugas tidak tersimpan karena Email '{$emailInput}' sudah digunakan oleh akun lain.");
        }

        $zonaPenugasan = 'Semua Blok (A, B, C, D, E, F)';
        if ($request->input('zona_type') === 'spesifik' && ! empty($request->input('zona_blok'))) {
            $zonaPenugasan = implode(', ', $request->input('zona_blok'));
        }

        $petugas = User::create([
            'name' => $request->input('name'),
            'email' => $emailInput,
            'password' => Hash::make($request->input('password')),
            'zona_penugasan' => $zonaPenugasan,
        ]);

        $petugas->assignRole('petugas');

        AuditLog::create([
            'user_id' => Auth::id(),
            'aktivitas' => "Menambahkan petugas lapangan baru: {$petugas->name} ({$petugas->email}) dengan zona {$zonaPenugasan}",
            'ip_address' => $request->ip(),
            'timestamp' => Carbon::now(),
        ]);

        return redirect()->route('admin.master', ['tab' => 'petugas'])
            ->with('success', "Petugas lapangan '{$petugas->name}' berhasil ditambahkan dengan username/email: {$petugas->email}.");
    }

    /**
     * Update data Petugas Lapangan (Kelola Username, Password, dan Zona Penugasan)
     */
    public function updatePetugas(Request $request, int|string $id)
    {
        $petugas = User::findOrFail($id);

        if (! $petugas->hasRole('petugas')) {
            abort(403, 'Target akun bukan petugas lapangan.');
        }

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|max:255',
            'password' => 'nullable|string|min:8',
            'zona_type' => 'nullable|string',
            'zona_blok' => 'nullable|array',
        ]);

        $emailInput = trim($request->input('email'));
        if (! str_contains($emailInput, '@')) {
            $emailInput = strtolower(str_replace(' ', '', $emailInput)).'@grandsul.web.id';
        }

        // Validasi keunikan email selain user ini
        if (User::where('email', $emailInput)->where('id', '!=', $petugas->id)->exists()) {
            return back()->withInput()->with('error', "Username/Email '{$emailInput}' sudah digunakan oleh akun lain.");
        }

        $zonaPenugasan = 'Semua Blok (A, B, C, D, E, F)';
        if ($request->input('zona_type') === 'spesifik' && ! empty($request->input('zona_blok'))) {
            $zonaPenugasan = implode(', ', $request->input('zona_blok'));
        }

        $petugas->name = $request->input('name');
        $petugas->email = $emailInput;
        $petugas->zona_penugasan = $zonaPenugasan;

        if ($request->has('is_active')) {
            $petugas->is_active = $request->boolean('is_active');
        }

        if ($request->filled('password')) {
            $petugas->password = Hash::make($request->input('password'));
        }

        $petugas->save();

        AuditLog::create([
            'user_id' => Auth::id(),
            'aktivitas' => "Memperbarui akun petugas: {$petugas->name} ({$petugas->email}) dengan zona {$zonaPenugasan}".($request->filled('password') ? ' (password diperbarui)' : ''),
            'ip_address' => $request->ip(),
            'timestamp' => Carbon::now(),
        ]);

        return redirect()->route('admin.master', ['tab' => 'petugas'])
            ->with('success', "Data akun petugas '{$petugas->name}' berhasil diperbarui.");
    }

    /**
     * Toggle status aktif/non-aktif Petugas Lapangan
     */
    public function togglePetugasStatus(Request $request, int|string $id)
    {
        $petugas = User::findOrFail($id);

        if (! $petugas->hasRole('petugas')) {
            abort(403, 'Target akun bukan petugas lapangan.');
        }

        if ($petugas->id === Auth::id()) {
            return redirect()->route('admin.master', ['tab' => 'petugas'])
                ->with('error', 'Anda tidak dapat menonaktifkan akun yang sedang digunakan.');
        }

        $petugas->is_active = ! (bool) ($petugas->is_active ?? true);
        $petugas->save();

        if (! $petugas->is_active && Schema::hasTable('sessions')) {
            DB::table('sessions')->where('user_id', $petugas->id)->delete();
        }

        $statusStr = $petugas->is_active ? 'diaktifkan kembali' : 'dinonaktifkan';

        AuditLog::create([
            'user_id' => Auth::id(),
            'aktivitas' => "Mengubah status petugas {$petugas->name} ({$petugas->email}) menjadi {$statusStr}",
            'ip_address' => $request->ip(),
            'timestamp' => Carbon::now(),
        ]);

        return redirect()->route('admin.master', ['tab' => 'petugas'])
            ->with('success', "Akun petugas '{$petugas->name}' berhasil {$statusStr}.");
    }

    /**
     * Hapus Petugas Lapangan
     */
    public function destroyPetugas(Request $request, int|string $id)
    {
        $petugas = User::findOrFail($id);

        if (! $petugas->hasRole('petugas')) {
            abort(403, 'Target akun bukan petugas lapangan.');
        }

        if ($petugas->id === Auth::id()) {
            return redirect()->route('admin.master', ['tab' => 'petugas'])
                ->with('error', 'Anda tidak dapat menghapus akun Anda sendiri.');
        }

        if (User::role('petugas')->count() <= 1) {
            return redirect()->route('admin.master', ['tab' => 'petugas'])
                ->with('error', 'Tidak dapat menghapus petugas terakhir. Sistem membutuhkan minimal 1 petugas lapangan aktif.');
        }

        $nama = $petugas->name;
        $email = $petugas->email;
        $petugas->delete();

        AuditLog::create([
            'user_id' => Auth::id(),
            'aktivitas' => "Menghapus petugas lapangan: {$nama} ({$email})",
            'ip_address' => $request->ip(),
            'timestamp' => Carbon::now(),
        ]);

        return redirect()->route('admin.master', ['tab' => 'petugas'])
            ->with('success', "Petugas lapangan '{$nama}' berhasil dihapus dari sistem.");
    }

    /**
     * Tambah Blok Hunian Baru pada Data Master
     */
    public function storeBlok(Request $request)
    {
        $request->validate([
            'nama_blok' => 'required|string|max:100',
            'keterangan_wilayah' => 'nullable|string|max:255',
        ], [
            'nama_blok.required' => 'Data blok tidak tersimpan karena Nama Blok wajib diisi.',
        ]);

        $namaBlok = trim((string) $request->input('nama_blok'));

        if (BlokHunian::query()->whereRaw('LOWER(nama_blok) = ?', [strtolower($namaBlok)])->exists()) {
            return redirect()
                ->route('admin.master', ['tab' => 'blok'])
                ->withInput()
                ->with('error', "Data blok tidak tersimpan karena Blok '{$namaBlok}' sudah terdaftar di sistem.");
        }

        $blok = BlokHunian::create([
            'nama_blok' => $namaBlok,
            'keterangan_wilayah' => $request->input('keterangan_wilayah'),
        ]);

        AuditLog::create([
            'user_id' => Auth::id(),
            'aktivitas' => "Menambahkan blok hunian baru: {$blok->nama_blok}",
            'ip_address' => $request->ip(),
            'timestamp' => Carbon::now(),
        ]);

        return redirect()->route('admin.master', ['tab' => 'blok'])
            ->with('success', "Blok hunian '{$blok->nama_blok}' berhasil ditambahkan ke Data Master.");
    }

    /**
     * 8. Audit Log Aktivitas
     * Sesuai SRS Page 15 & Lampiran B (h)
     */
    public function audit(Request $request)
    {
        $now = Carbon::now();
        $periodeStr = $now->translatedFormat('F Y');

        $tanggalAwal = trim((string) $request->query('tanggal_awal', ''));
        $tanggalAkhir = trim((string) $request->query('tanggal_akhir', ''));
        $selectedUserId = $request->query('user_id');
        $selectedJenisAktivitas = trim((string) $request->query('jenis_aktivitas', ''));
        $keyword = trim((string) $request->query('aktivitas', ''));
        $dateError = null;

        // Validasi rentang tanggal terbalik (TC_055)
        if ($tanggalAwal !== '' && $tanggalAkhir !== '') {
            try {
                $startDate = Carbon::parse($tanggalAwal)->startOfDay();
                $endDate = Carbon::parse($tanggalAkhir)->endOfDay();

                if ($endDate->lt($startDate)) {
                    $dateError = 'Rentang tanggal tidak valid (Tanggal akhir harus setelah tanggal awal)';
                }
            } catch (\Throwable) {
                $dateError = 'Format rentang tanggal tidak valid.';
            }
        }

        if ($dateError !== null) {
            $logs = AuditLog::with('user.roles')->whereRaw('1 = 0')->paginate(15)->withQueryString();
        } else {
            $query = AuditLog::with('user.roles')->latest('timestamp')->latest('id');

            if ($tanggalAwal !== '') {
                $query->where('timestamp', '>=', Carbon::parse($tanggalAwal)->startOfDay());
            }

            if ($tanggalAkhir !== '') {
                $query->where('timestamp', '<=', Carbon::parse($tanggalAkhir)->endOfDay());
            }

            if ($selectedUserId !== null && $selectedUserId !== '') {
                $query->where('user_id', (int) $selectedUserId);
            }

            if ($selectedJenisAktivitas !== '') {
                $query->where('aktivitas', 'like', '%'.$selectedJenisAktivitas.'%');
            }

            if ($keyword !== '') {
                $query->where('aktivitas', 'like', '%'.$keyword.'%');
            }

            $logs = $query->paginate(15)->withQueryString();
        }

        $users = User::with('roles')->orderBy('name')->get();
        $activityOptions = [
            'Mengirim pencatatan meter',
            'Memproses tagihan batch',
            'Memvalidasi data ter-flag',
            'Mencatat pembayaran',
            'Mencetak Surat Penyampaian',
            'Mencetak nota',
            'Login ke sistem',
        ];
        $totalTerflagCount = BacaanMeter::where('status_verifikasi', 'ter_flag')->count();

        return view('admin.audit', compact(
            'logs',
            'periodeStr',
            'totalTerflagCount',
            'users',
            'activityOptions',
            'tanggalAwal',
            'tanggalAkhir',
            'selectedUserId',
            'selectedJenisAktivitas',
            'keyword',
            'dateError'
        ));
    }

    /**
     * Ambil notifikasi terkini untuk polling background sistem (khusus Admin)
     */
    public function getUnreadNotifikasi()
    {
        $adminId = Auth::id();
        $hasUserIdCol = Schema::hasColumn('notifikasis', 'user_id');

        $list = Notifikasi::query()
            ->where('is_read', false)
            ->when($hasUserIdCol, function ($query) use ($adminId) {
                $query->where(function ($q) use ($adminId) {
                    $q->where('user_id', $adminId)
                        ->orWhereNull('user_id');
                });
            })
            ->orderByDesc('tgl_kirim')
            ->orderByDesc('id')
            ->take(15)
            ->get();

        $data = $list->map(function ($n) {
            return [
                'id' => $n->id,
                'title' => $n->judul ?? 'Notifikasi Sistem',
                'desc' => $n->pesan,
                'time' => $n->tgl_kirim ? $n->tgl_kirim->diffForHumans() : 'Baru saja',
                'unread' => ! (bool) $n->is_read,
                'type' => $n->tipe ?? 'info',
                'link' => $n->link ?? route('admin.dashboard'),
            ];
        })->values()->all();

        $unreadCount = $list->where('is_read', false)->count();

        return response()->json([
            'notifications' => $data,
            'unread_count' => $unreadCount,
        ]);
    }

    /**
     * Tandai semua notifikasi sistem Admin sebagai dibaca
     */
    public function readAllNotifikasi()
    {
        $adminId = Auth::id();
        $hasUserIdCol = Schema::hasColumn('notifikasis', 'user_id');

        Notifikasi::query()
            ->when($hasUserIdCol, function ($query) use ($adminId) {
                $query->where(function ($q) use ($adminId) {
                    $q->where('user_id', $adminId)
                        ->orWhereNull('user_id');
                });
            })
            ->where('is_read', false)
            ->update(['is_read' => true]);

        return response()->json(['success' => true]);
    }

    /**
     * Tandai satu notifikasi sistem Admin sebagai dibaca
     */
    public function readNotifikasi(int $id)
    {
        $notif = Notifikasi::findOrFail($id);
        $adminId = Auth::id();
        $hasUserIdCol = Schema::hasColumn('notifikasis', 'user_id');

        if ($hasUserIdCol && $notif->user_id !== null && (int) $notif->user_id !== (int) $adminId) {
            abort(403, 'Anda tidak memiliki akses ke notifikasi pengguna lain.');
        }

        $notif->is_read = true;
        $notif->save();

        return response()->json(['success' => true]);
    }

    /**
     * Perbarui profil akun Admin (nama/username, email, dan password opsional)
     */
    public function updateProfile(Request $request)
    {
        $user = Auth::user();
        $isChangingPassword = $request->filled('password');
        $isChangingEmail = trim((string) $request->input('email', '')) !== (string) $user->email;

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'max:255', 'unique:users,email,'.$user->id],
            'password' => ['nullable', 'string', 'min:8', 'confirmed'],
        ];

        if ($isChangingPassword || $isChangingEmail) {
            $rules['current_password'] = ['required', 'current_password'];
        }

        $validated = $request->validate($rules, [
            'name.required' => 'Nama / Username wajib diisi.',
            'email.required' => 'Email login wajib diisi.',
            'email.unique' => 'Email / username tersebut sudah digunakan akun lain.',
            'current_password.required' => 'Password saat ini wajib diisi untuk mengubah email atau password.',
            'current_password.current_password' => 'Password saat ini tidak sesuai.',
            'password.min' => 'Password baru minimal 8 karakter.',
            'password.confirmed' => 'Konfirmasi password baru tidak cocok.',
        ]);

        $user->name = $validated['name'];
        $user->email = $validated['email'];
        $passwordChanged = false;

        if ($isChangingPassword) {
            $user->password = Hash::make($validated['password']);
            $passwordChanged = true;
        }

        $user->save();

        AuditLog::create([
            'user_id' => $user->id,
            'aktivitas' => $passwordChanged
                ? "Memperbarui profil & password akun Admin ({$user->email})"
                : "Memperbarui profil akun Admin ({$user->email})",
            'ip_address' => $request->ip(),
            'timestamp' => Carbon::now(),
        ]);

        return back()->with('success', 'Profil Admin berhasil diperbarui.');
    }
}
