<?php

namespace Tests\Feature;

use App\Models\BacaanMeter;
use App\Models\BlokHunian;
use App\Models\Pembayaran;
use App\Models\Tagihan;
use App\Models\TarifAir;
use App\Models\UnitHunian;
use App\Models\User;
use Database\Seeders\GrandSulawesiRealDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class GrandSulawesiRealDataSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_replaces_dummy_operational_data_while_preserving_users_and_tariffs(): void
    {
        $adminRole = Role::create(['name' => 'admin']);
        $petugasRole = Role::create(['name' => 'petugas']);

        $admin = User::create([
            'name' => 'Admin Produksi',
            'email' => 'admin.prod@grandsul.web.id',
            'password' => Hash::make('rahasia123'),
            'is_active' => true,
        ]);
        $admin->syncRoles([$adminRole]);

        $petugas = User::create([
            'name' => 'Petugas Produksi',
            'email' => 'petugas.prod@grandsul.web.id',
            'password' => Hash::make('rahasia123'),
            'is_active' => true,
        ]);
        $petugas->syncRoles([$petugasRole]);

        $tarif = TarifAir::create([
            'blok_konsumsi' => '0 - 10 m³',
            'batas_bawah' => 0,
            'batas_atas' => 10,
            'tarif_per_m3' => 2500,
        ]);

        // Simulasikan data dummy lama sebelum import data real
        $dummyBlok = BlokHunian::create(['nama_blok' => 'Blok Dummy']);
        $dummyUnit = UnitHunian::create([
            'blok_id' => $dummyBlok->id,
            'nomor_rumah' => 'DUMMY-01',
            'nama_pemilik' => 'Warga Dummy',
            'nomor_wa' => '081200000000',
            'status_huni' => 'Dihuni',
        ]);
        $dummyBacaan = BacaanMeter::create([
            'unit_id' => $dummyUnit->id,
            'user_id' => $petugas->id,
            'foto_meter' => 'sample_meter.jpg',
            'bulan' => 11,
            'tahun' => 2026,
            'angka_meter_bulanlalu' => 100,
            'angka_meter' => 120,
            'status_verifikasi' => 'valid',
        ]);
        Tagihan::create([
            'unit_id' => $dummyUnit->id,
            'bacaan_meter_id' => $dummyBacaan->id,
            'tarif_id' => $tarif->id,
            'priode' => '2026-11',
            'volume_pemakaian' => 20,
            'denda' => 0,
            'biaya_admin' => 0,
            'jumlah_tunggakan' => 0,
            'total_tagihan' => 50000,
            'status_bayar' => 'belum_lunas',
            'tgl_terbit' => '2026-11-25',
            'tgl_jatuh_tempo' => '2026-12-10',
        ]);

        $this->seed(GrandSulawesiRealDataSeeder::class);

        // Akun & tarif existing tetap utuh
        $this->assertDatabaseHas('users', ['email' => 'admin.prod@grandsul.web.id']);
        $this->assertDatabaseHas('users', ['email' => 'petugas.prod@grandsul.web.id']);
        $this->assertDatabaseHas('tarif_airs', ['id' => $tarif->id, 'tarif_per_m3' => 2500]);

        // Data dummy bersih; tagihan belum lunas resmi diterbitkan untuk Nov 2026 (702) & Des 2026 (241)
        $this->assertDatabaseMissing('unit_hunians', ['nomor_rumah' => 'DUMMY-01']);
        $this->assertSame(702, Tagihan::where('priode', '2026-11')->where('status_bayar', 'belum_lunas')->count());
        $this->assertSame(241, Tagihan::where('priode', '2026-12')->where('status_bayar', 'belum_lunas')->count());
        $this->assertSame(943, Tagihan::count());
        $this->assertSame(0, Pembayaran::count());

        // 13 blok resmi & 716 unit hunian real unik
        $this->assertSame(13, BlokHunian::count());
        $this->assertSame(716, UnitHunian::count());
        $this->assertSame(716, UnitHunian::query()->distinct('nomor_rumah')->count('nomor_rumah'));

        // Verifikasi normalisasi nomor rumah & nama pemilik terbaru
        $this->assertDatabaseHas('unit_hunians', ['nomor_rumah' => 'A-16', 'nama_pemilik' => 'MARSYUKI MANSUR']);
        $this->assertDatabaseHas('unit_hunians', ['nomor_rumah' => 'A-53', 'nama_pemilik' => 'NANI YULIANTY']);
        $this->assertDatabaseHas('unit_hunians', ['nomor_rumah' => 'A-30A', 'nama_pemilik' => 'ALYUSI AK']);
        $this->assertDatabaseHas('unit_hunians', ['nomor_rumah' => 'I-29', 'nama_pemilik' => 'HASMA MARWAN']);
        $this->assertDatabaseHas('unit_hunians', ['nomor_rumah' => 'H-82', 'nama_pemilik' => 'ANDI WIDYA IRISANDI']);
        $this->assertDatabaseHas('unit_hunians', ['nomor_rumah' => 'K-07', 'nama_pemilik' => 'RIRIN RISTIANTI HUSNI']);
        $this->assertDatabaseHas('unit_hunians', ['nomor_rumah' => 'L-01', 'nama_pemilik' => 'ASRIYALDI']);
        $this->assertDatabaseHas('unit_hunians', ['nomor_rumah' => 'RUKO-2', 'nama_pemilik' => 'ASIA IMAN WISATA']);
        $this->assertDatabaseHas('unit_hunians', ['nomor_rumah' => 'RUKO-3', 'nama_pemilik' => 'ASIA IMAN WISATA']);

        // Verifikasi riwayat bacaan meter: A-16 sudah tercatat Nov & Des 2026
        $unitA16 = UnitHunian::where('nomor_rumah', 'A-16')->firstOrFail();
        $this->assertDatabaseHas('bacaan_meters', [
            'unit_id' => $unitA16->id,
            'tahun' => 2026,
            'bulan' => 11,
            'angka_meter_bulanlalu' => 1519,
            'angka_meter' => 1543,
            'user_id' => $petugas->id,
        ]);
        $this->assertDatabaseHas('bacaan_meters', [
            'unit_id' => $unitA16->id,
            'tahun' => 2026,
            'bulan' => 12,
            'angka_meter_bulanlalu' => 1543,
            'angka_meter' => 1567,
        ]);

        // I-29 tercatat Nov 2026 (190), tapi Des 2026 masih kosong (siap dipindai live)
        $unitI29 = UnitHunian::where('nomor_rumah', 'I-29')->firstOrFail();
        $this->assertDatabaseHas('bacaan_meters', [
            'unit_id' => $unitI29->id,
            'tahun' => 2026,
            'bulan' => 11,
            'angka_meter_bulanlalu' => 166,
            'angka_meter' => 190,
        ]);
        $this->assertDatabaseMissing('bacaan_meters', [
            'unit_id' => $unitI29->id,
            'tahun' => 2026,
            'bulan' => 12,
        ]);

        // Halaman pindai petugas otomatis memuat stand bulan lalu (190) untuk I-29
        $response = $this->actingAs($petugas)->get(route('petugas.pindai', ['unit_id' => $unitI29->id]));
        $response->assertOk();
        $response->assertSee('I-29');
        $response->assertSee('HASMA MARWAN');

        // A-16 memiliki tagihan belum lunas untuk Nov & Des 2026; I-29 hanya Nov 2026
        $this->assertDatabaseHas('tagihans', [
            'unit_id' => $unitA16->id,
            'priode' => '2026-11',
            'volume_pemakaian' => 24,
            'status_bayar' => 'belum_lunas',
        ]);
        $this->assertDatabaseHas('tagihans', [
            'unit_id' => $unitA16->id,
            'priode' => '2026-12',
            'volume_pemakaian' => 24,
            'status_bayar' => 'belum_lunas',
        ]);
        $this->assertDatabaseHas('tagihans', [
            'unit_id' => $unitI29->id,
            'priode' => '2026-11',
            'volume_pemakaian' => 24,
            'status_bayar' => 'belum_lunas',
        ]);
        $this->assertDatabaseMissing('tagihans', [
            'unit_id' => $unitI29->id,
            'priode' => '2026-12',
        ]);
    }

    public function test_payment_offers_print_choice_and_qr_ttd_verification_shows_signature_only_when_valid(): void
    {
        $adminRole = Role::create(['name' => 'admin']);
        $petugasRole = Role::create(['name' => 'petugas']);

        $admin = User::create([
            'name' => 'Admin Kasir',
            'email' => 'kasir@grandsul.web.id',
            'password' => Hash::make('rahasia123'),
            'is_active' => true,
        ]);
        $admin->syncRoles([$adminRole]);

        $petugas = User::create([
            'name' => 'Petugas Kasir',
            'email' => 'petugas.kasir@grandsul.web.id',
            'password' => Hash::make('rahasia123'),
            'is_active' => true,
        ]);
        $petugas->syncRoles([$petugasRole]);

        $blok = BlokHunian::create(['nama_blok' => 'Blok A']);
        $unit = UnitHunian::create([
            'blok_id' => $blok->id,
            'nomor_rumah' => 'A-16',
            'nama_pemilik' => 'MARSYUKI MANSUR',
            'nomor_wa' => '-',
            'status_huni' => 'Dihuni',
        ]);
        $tarif = TarifAir::create([
            'blok_konsumsi' => '0 - 10 m³',
            'batas_bawah' => 0,
            'batas_atas' => 10,
            'tarif_per_m3' => 2000,
        ]);
        $bacaan = BacaanMeter::create([
            'unit_id' => $unit->id,
            'user_id' => $petugas->id,
            'foto_meter' => 'sample_meter.jpg',
            'bulan' => 12,
            'tahun' => 2026,
            'angka_meter_bulanlalu' => 1543,
            'angka_meter' => 1553,
            'status_verifikasi' => 'valid',
        ]);
        $tagihan = Tagihan::create([
            'unit_id' => $unit->id,
            'bacaan_meter_id' => $bacaan->id,
            'tarif_id' => $tarif->id,
            'priode' => '2026-12',
            'volume_pemakaian' => 10,
            'denda' => 0,
            'biaya_admin' => 11000,
            'jumlah_tunggakan' => 0,
            'total_tagihan' => 31000,
            'status_bayar' => 'belum_lunas',
            'tgl_terbit' => '2026-12-01',
            'tgl_jatuh_tempo' => '2026-12-20',
        ]);

        // 1. Catat pembayaran -> harus muncul prompt pilihan cetak nota atau tidak
        $payResponse = $this->actingAs($admin)
            ->followingRedirects()
            ->post(route('admin.pembayaran.store'), [
                'tagihan_id' => $tagihan->id,
                'tagihan_ids' => [$tagihan->id],
                'jumlah_bayar' => 31000,
                'metode_bayar' => 'Tunai',
                'tgl_bayar' => '2026-12-04',
            ]);

        $payResponse->assertOk();
        $payResponse->assertSee('Apakah Anda ingin mencetak Nota Kriptografis sekarang?');
        $payResponse->assertSee('Ya, Cetak Nota');
        $payResponse->assertSee('Tidak, Lanjut Pembayaran');

        $pembayaran = Pembayaran::where('tagihan_id', $tagihan->id)->firstOrFail();

        // 2. Halaman cetak nota menempatkan logo PT. Arista Jaya, QR Code tepat pada bagian TTD, dan tanpa kotak status bayar
        $notaResponse = $this->actingAs($admin)->get(route('admin.nota.cetak', $pembayaran->id));
        $notaResponse->assertOk();
        $notaResponse->assertSee('images/logo-arista-jaya.png');
        $notaResponse->assertSee('TTD DIGITAL RSA-2048');
        $notaResponse->assertSee('Ttd.');
        $notaResponse->assertDontSee('BELUM DIBAYAR');

        // 2b. Endpoint DomPDF cetak nota langsung menghasilkan PDF valid (%PDF-)
        $pdfStream = $this->actingAs($admin)->get(route('admin.nota.cetak', ['id' => $pembayaran->id, 'format' => 'pdf']));
        $pdfStream->assertOk();
        $pdfStream->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', (string) $pdfStream->getContent());

        $pdfDownload = $this->actingAs($admin)->get(route('admin.tagihan.nota', ['id' => $tagihan->id, 'format' => 'pdf', 'download' => 1]));
        $pdfDownload->assertOk();
        $pdfDownload->assertHeader('content-type', 'application/pdf');
        $this->assertStringContainsString('attachment;', (string) $pdfDownload->headers->get('content-disposition'));
        $this->assertStringStartsWith('%PDF-', (string) $pdfDownload->getContent());

        // Ekstrak URL verifikasi QR dari halaman nota
        preg_match('/href="([^"]*verifikasi-nota[^"]*)"/', $notaResponse->getContent(), $matches);
        $this->assertNotEmpty($matches[1] ?? null, 'URL verifikasi QR tidak ditemukan pada halaman nota.');
        $verifyUrl = html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8');

        // 3. Scan QR valid (LUNAS) -> tampil hijau cerah + TTD penuh
        $validScan = $this->get($verifyUrl);
        $validScan->assertOk();
        $validScan->assertSee('Tanda Tangan Digital Terenkripsi');
        $validScan->assertSee('RSA-2048 SAH');
        $validScan->assertSee('images/ttd-pengelola.png');
        $validScan->assertDontSee('opacity-40 grayscale');

        // 3b. Scan QR valid tapi BELUM LUNAS -> tampil abu-abu / transparan, & cetak PDF diblokir sebelum lunas
        $tagihan->refresh();
        $tagihan->status_bayar = 'belum_lunas';
        $tagihan->save();
        $unpaidScan = $this->get($verifyUrl);
        $unpaidScan->assertOk();
        $unpaidScan->assertSee('BELUM LUNAS');
        $unpaidScan->assertSee('opacity-40 grayscale');
        $unpaidScan->assertSee('bg-[#E2E8F0]/75');

        $unpaidPreview = $this->actingAs($admin)->get(route('admin.tagihan.nota', $tagihan->id));
        $unpaidPreview->assertOk();
        $unpaidPreview->assertSee('Pratinjau Tagihan');
        $unpaidPreview->assertDontSee('Cetak Langsung');
        $unpaidPreview->assertDontSee('Buka PDF (DomPDF)');

        $blockedPdf = $this->actingAs($admin)->get(route('admin.tagihan.nota', ['id' => $tagihan->id, 'format' => 'pdf']));
        $blockedPdf->assertRedirect(route('admin.tagihan.nota', $tagihan->id));
        $blockedPdf->assertSessionHas('error');

        // 4. Scan QR palsu / dimodifikasi -> TIDAK boleh menampilkan gambar TTD
        $tamperedUrl = preg_replace('/hash=[a-f0-9]{64}/i', 'hash='.str_repeat('0', 64), $verifyUrl);
        $invalidScan = $this->get($tamperedUrl);
        $invalidScan->assertOk();
        $invalidScan->assertDontSee('images/ttd-pengelola.png');
        $invalidScan->assertSee('Tanda tangan digital tidak ditampilkan');
    }

    public function test_admin_csv_import_supports_blocks_beyond_f_and_ruko(): void
    {
        $adminRole = Role::create(['name' => 'admin']);
        $admin = User::create([
            'name' => 'Admin Import',
            'email' => 'admin.import@grandsul.web.id',
            'password' => Hash::make('rahasia123'),
            'is_active' => true,
        ]);
        $admin->syncRoles([$adminRole]);

        $csvContent = implode("\n", [
            'nomor_unit,blok,nama_pemilik,nomor_wa,status_huni',
            'K-99,,Warga Blok K,081234567890,Dihuni',
            'L-88,,Warga Blok L,081234567891,Dihuni',
            'RUKO-5,,Toko Sejahtera,081234567892,Dihuni',
        ]);

        $file = UploadedFile::fake()->createWithContent('hunian_real.csv', $csvContent);

        $response = $this->actingAs($admin)->post(route('admin.master.unit.import'), [
            'file' => $file,
        ]);

        $response->assertRedirect();

        $blokK = BlokHunian::where('nama_blok', 'Blok K')->first();
        $blokL = BlokHunian::where('nama_blok', 'Blok L')->first();
        $blokRuko = BlokHunian::where('nama_blok', 'Ruko')->first();

        $this->assertNotNull($blokK);
        $this->assertNotNull($blokL);
        $this->assertNotNull($blokRuko);

        $this->assertDatabaseHas('unit_hunians', ['nomor_rumah' => 'K-99', 'blok_id' => $blokK->id]);
        $this->assertDatabaseHas('unit_hunians', ['nomor_rumah' => 'L-88', 'blok_id' => $blokL->id]);
        $this->assertDatabaseHas('unit_hunians', ['nomor_rumah' => 'RUKO-5', 'blok_id' => $blokRuko->id]);
    }
}
