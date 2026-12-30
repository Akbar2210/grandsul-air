<?php

namespace Tests\Feature;

use App\Models\BacaanMeter;
use App\Models\BlokHunian;
use App\Models\Pembayaran;
use App\Models\Tagihan;
use App\Models\TarifAir;
use App\Models\UnitHunian;
use App\Models\User;
use App\Services\BatchProcessing\BatchTagihanService;
use App\Services\BisnisDigital\OcrMeterService;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PerbaikanTagihanTest extends TestCase
{
    use RefreshDatabase;

    private UnitHunian $unit;

    private User $admin;

    private User $petugas;

    private BatchTagihanService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-10 10:00'));

        foreach (['admin', 'petugas'] as $role) {
            Role::firstOrCreate(['name' => $role]);
            $this->{$role} = User::factory()->create();
            $this->{$role}->assignRole($role);
        }

        $blok = BlokHunian::create(['nama_blok' => 'Blok Z']);
        $this->unit = UnitHunian::create(['blok_id' => $blok->id, 'nomor_rumah' => 'Z-1', 'nama_pemilik' => 'Warga Uji', 'nomor_wa' => '0800', 'status_huni' => 'Dihuni']);
        TarifAir::create(['blok_konsumsi' => '0+', 'batas_bawah' => 0, 'batas_atas' => null, 'tarif_per_m3' => 2000]);
        $this->service = app(BatchTagihanService::class);
    }

    public function test_meter_bulan_lalu_nol_tetap_tertagih(): void
    {
        $this->bacaan(11, 0, 0);
        $this->catat(['angka_meter' => 15, 'catatan' => 'kaca buram']);

        $this->assertSame(15, (int) Tagihan::firstOrFail()->volume_pemakaian);
    }

    public function test_bacaan_perdana_tetap_stand_awal(): void
    {
        $this->catat(['angka_meter' => 500, 'catatan' => 'kaca buram']);

        $this->assertSame(0, (int) Tagihan::firstOrFail()->volume_pemakaian);
    }

    public function test_bacaan_ditolak_tidak_jadi_patokan(): void
    {
        $this->bacaan(10, 90, 100);
        $this->bacaan(11, 100, 900, 'ditolak');
        $this->catat(['angka_meter' => 120, 'catatan' => 'kaca buram']);

        $this->assertSame(100, (int) BacaanMeter::latest('id')->firstOrFail()->angka_meter_bulanlalu);
    }

    public function test_tanpa_foto_wajib_alasan(): void
    {
        $this->catat(['angka_meter' => 100])->assertSessionHasErrors('catatan');
        $this->assertDatabaseCount('bacaan_meters', 0);

        $this->catat(['angka_meter' => 100, 'catatan' => 'kaca buram']);
        $bacaan = BacaanMeter::firstOrFail();
        $this->assertSame('tanpa_foto', $bacaan->foto_meter);
        $this->assertStringContainsString('Tanpa foto: kaca buram', $bacaan->catatan_anomali);
    }

    public function test_pencatatan_dini_hari_wita_masuk_bulan_yang_benar(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-30 17:00', 'UTC'));
        $this->catat(['angka_meter' => 100, 'catatan' => 'kaca buram']);

        $this->assertSame(12, (int) BacaanMeter::firstOrFail()->bulan);
    }

    public function test_surat_tunggakan_mengurangi_cicilan(): void
    {
        foreach (['2026-08', '2026-09', '2026-10', '2026-11'] as $priode) {
            $tagihan = $this->tagihan($priode);
        }
        $this->bayarSebagian($tagihan, 40000);

        $surat = $this->service->getSuratUntukUnit($this->unit->id);

        $this->assertEquals(190000, $surat['grand_total']);
        $this->assertEquals(40000, $surat['total_terbayar']);
    }

    public function test_pembayaran_berlebih_dan_tanggal_masa_depan_ditolak(): void
    {
        $tagihan = $this->tagihan('2026-12');
        $data = ['tagihan_id' => $tagihan->id, 'metode_bayar' => 'Tunai'];

        $this->actingAs($this->admin)->post(route('admin.pembayaran.store'), $data + ['jumlah_bayar' => 5000000, 'tgl_bayar' => '2026-12-10'])
            ->assertSessionHasErrors('jumlah_bayar');
        $this->actingAs($this->admin)->post(route('admin.pembayaran.store'), $data + ['jumlah_bayar' => 50000, 'tgl_bayar' => '2030-01-01'])
            ->assertSessionHasErrors('tgl_bayar');
        $this->assertDatabaseCount('pembayarans', 0);
    }

    public function test_koreksi_meter_memperbarui_status_tagihan_yang_dicicil(): void
    {
        $tagihan = $this->service->generateSingleTagihan($this->bacaan(12, 100, 150));
        $this->bayarSebagian($tagihan, 60000);

        $this->service->recalculateTagihanFromMeter($tagihan->fresh(), 110, 100);

        $this->assertSame('lunas', $tagihan->fresh()->status_bayar);
    }

    public function test_foto_meter_dan_bukti_transfer_tidak_bisa_dibuka_tanpa_login(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('bacaan_meters/uji.jpg', 'x');
        $url = route('foto-meter', ['path' => 'bacaan_meters/uji.jpg']);

        $this->get($url)->assertRedirect(route('login'));
        $this->get('/storage/bacaan_meters/uji.jpg')->assertNotFound();
        $this->actingAs($this->petugas)->get($url)->assertOk();
        $this->actingAs($this->petugas)->get('/foto-meter/bukti_transfer/uji.jpg')->assertNotFound();
    }

    public function test_perintah_memindahkan_berkas_publik_ke_privat(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        Storage::disk('public')->put('bukti_transfer/a.jpg', 'isi');

        $this->artisan('app:privatkan-berkas')->assertSuccessful();

        Storage::disk('public')->assertMissing('bukti_transfer/a.jpg');
        $this->assertSame('isi', Storage::disk('local')->get('bukti_transfer/a.jpg'));
    }

    public function test_tagihan_manual_volume_saja_tidak_membuat_catatan_meter(): void
    {
        $this->manual(['volume_pemakaian' => 12])->assertSessionHasNoErrors();

        $this->assertDatabaseCount('bacaan_meters', 0);
        $this->assertNull(Tagihan::firstOrFail()->bacaan_meter_id);
    }

    public function test_tagihan_manual_tidak_menimpa_catatan_petugas(): void
    {
        $bacaan = $this->bacaan(10, 2000, 2030);
        $this->manual(['angka_meter_bulanlalu' => 1, 'angka_meter' => 9])->assertSessionHasErrors('angka_meter');

        $this->assertSame(2030, (int) $bacaan->fresh()->angka_meter);
        $this->assertDatabaseCount('tagihans', 0);
    }

    public function test_nota_tagihan_manual_memakai_nominal_tersimpan(): void
    {
        $this->manual(['volume_pemakaian' => 12, 'total_tagihan' => 77000, 'denda' => 0]);

        $this->actingAs($this->admin)->get(route('admin.tagihan.nota', Tagihan::firstOrFail()->id))
            ->assertOk()
            ->assertSee('Sesuai tagihan')
            ->assertSee('Rp 77.000');
    }

    public function test_confidence_rendah_tidak_bisa_dilewati_dari_browser(): void
    {
        Storage::fake('local');
        $this->bacaan(11, 90, 100);

        $this->actingAs($this->petugas)
            ->withSession(["ocr_scan.{$this->unit->id}" => ['digits' => 120, 'confidence' => 10.0]])
            ->post(route('petugas.pindai.store'), [
                'unit_id' => $this->unit->id,
                'angka_meter' => 120,
                'confidence_score' => 99,
                'is_ocr_corrected' => 1,
                'foto_meter' => UploadedFile::fake()->image('meter.jpg'),
                'latitude' => -4.007468,
                'longitude' => 119.661131,
            ]);

        $this->assertSame('ter_flag', BacaanMeter::latest('id')->firstOrFail()->status_verifikasi);
    }

    public function test_koreksi_bacaan_menghitung_ulang_tagihan_belum_dibayar_tanpa_menggandakan(): void
    {
        $bacaan = $this->bacaan(12, 100, 110);
        $this->service->generateSingleTagihan($bacaan, '2026-12');
        $bacaan->update(['angka_meter' => 130]);
        $this->service->generateSingleTagihan($bacaan->fresh(), '2026-12');

        $this->assertDatabaseCount('tagihans', 1);
        $this->assertSame(30, (int) Tagihan::firstOrFail()->volume_pemakaian);
    }

    public function test_satu_unit_hanya_satu_tagihan_per_periode(): void
    {
        $this->tagihan('2026-10');
        $this->expectException(UniqueConstraintViolationException::class);
        $this->tagihan('2026-10');
    }

    public function test_perintah_penghapus_data_ditolak_di_produksi(): void
    {
        $this->tagihan('2026-10');
        $this->app['env'] = 'production';

        foreach (['app:seed-700', 'app:sync-batch-state', 'app:seed-surat-tunggakan'] as $perintah) {
            $nama = collect(Artisan::all())->keys()->first(fn ($k) => $k === $perintah);
            if ($nama) {
                $this->artisan($nama)->assertFailed();
            }
        }

        $this->app['env'] = 'testing';
        $this->assertDatabaseCount('tagihans', 1);
    }

    public function test_hasil_ocr_yang_janggal_diturunkan_confidencenya(): void
    {
        $kasus = [
            '{"kotak":["0","0","8","2","2"],"digits":8222,"confidence":95}' => 822,
            '{"kotak":["0","0","3","1","5","5","4","2"],"digits":315542,"confidence":95}' => 315542,
            '{"kotak":["0","0","3","?","5"],"digits":325,"confidence":95}' => 325,
        ];
        $jawaban = Http::sequence();
        foreach (array_keys($kasus) as $teks) {
            $jawaban->push(['candidates' => [['content' => ['parts' => [['text' => $teks]]]]]]);
        }
        Http::fake(['*' => $jawaban]);

        foreach ($kasus as $angka) {
            $hasil = app(OcrMeterService::class)->extractViaGeminiVision('x', 'key');
            $this->assertSame($angka, $hasil['suggested_digits']);
            $this->assertLessThan(70, $hasil['confidence_score']);
        }
    }

    public function test_tiap_nota_menunggak_kena_satu_denda_dan_dicetak_setelah_lunas(): void
    {
        $okt = $this->tagihan('2026-10');
        $nov = $this->tagihan('2026-11');
        $des = $this->tagihan('2026-12');
        $pokok = (float) $okt->total_tagihan;
        Carbon::setTestNow(Carbon::parse('2027-01-10 10:00'));

        // Oktober & November sudah lewat 2 bulan, Desember belum
        $this->assertSame([10000.0, 10000.0, 0.0], [$okt->getDendaEfektif(), $nov->getDendaEfektif(), $des->getDendaEfektif()]);

        $this->actingAs($this->admin)->get(route('admin.tagihan.nota', ['id' => $okt->id, 'format' => 'pdf']))
            ->assertRedirect()->assertSessionHas('error');

        $this->actingAs($this->admin)->post(route('admin.pembayaran.store'), [
            'tagihan_ids' => [$okt->id, $nov->id, $des->id],
            'jumlah_bayar' => $pokok * 3 + 20000,
            'metode_bayar' => 'Tunai',
            'tgl_bayar' => '2027-01-10',
        ])->assertSessionHasNoErrors();

        $this->assertSame([$pokok + 10000, $pokok + 10000, $pokok], Pembayaran::orderBy('tagihan_id')->pluck('jumlah_bayar')->map(fn ($j) => (float) $j)->all());
        $nota = $this->actingAs($this->admin)->get(route('admin.tagihan.nota', ['id' => $okt->id, 'format' => 'pdf']))->assertOk();
        $this->assertSame('application/pdf', $nota->headers->get('content-type'));
        // Kertas 9,5 x 5,5 inci (684 x 396 pt), satu halaman
        $this->assertMatchesRegularExpression('/MediaBox \[0\.000 0\.000 684\.000 396\.000\]/', $nota->getContent());
        $this->assertSame(1, preg_match_all('#/Type /Page\b#', $nota->getContent()));
    }

    public function test_tagihan_massal_desember_bisa_diterbitkan_di_bulan_januari(): void
    {
        $this->bacaan(11, 80, 90);
        $this->bacaan(12, 90, 100);
        Carbon::setTestNow(Carbon::parse('2027-01-10 10:00'));
        $tombol = 'Terbitkan Tagihan Desember 2026';

        $this->actingAs($this->admin)->get(route('admin.tagihan'))
            ->assertOk()->assertSee($tombol)->assertDontSee('Terbitkan Tagihan November');

        $this->actingAs($this->admin)->post(route('admin.tagihan.batch'), ['periode' => '2026-12']);

        $this->assertSame(['2026-12'], Tagihan::pluck('priode')->all());
        $this->actingAs($this->admin)->get(route('admin.tagihan'))->assertDontSee($tombol);
    }

    public function test_meter_diganti_dihitung_dari_nol(): void
    {
        $this->bacaan(11, 900, 910);
        $mundur = $this->bacaan(12, 910, 8, 'ter_flag');

        $this->actingAs($this->admin)->get(route('admin.terflag', ['id' => $mundur->id]))->assertSee('Meter Diganti');
        $this->actingAs($this->admin)->post(route('admin.terflag.resolve', $mundur->id), ['action' => 'ganti_meter', 'angka_meter' => 8])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame(8, (int) Tagihan::where('priode', '2026-12')->firstOrFail()->volume_pemakaian);
        $this->assertSame('valid', $mundur->refresh()->status_verifikasi);
        $this->assertStringContainsString('910', $mundur->catatan_anomali);

        Carbon::setTestNow(Carbon::parse('2027-01-10 10:00'));
        $this->catat(['angka_meter' => 20, 'catatan' => 'kaca buram']);
        $this->assertSame(12, (int) Tagihan::where('priode', '2027-01')->firstOrFail()->volume_pemakaian);
    }

    public function test_meter_diganti_ditolak_bila_angka_tidak_mundur(): void
    {
        $this->bacaan(11, 900, 910);
        $naik = $this->bacaan(12, 910, 990, 'ter_flag');

        $this->actingAs($this->admin)->get(route('admin.terflag', ['id' => $naik->id]))->assertDontSee('Meter Diganti');
        $this->actingAs($this->admin)->post(route('admin.terflag.resolve', $naik->id), ['action' => 'ganti_meter', 'angka_meter' => 990])
            ->assertSessionHasErrors('action');

        $this->assertSame(0, Tagihan::count());
        $this->assertSame(910, (int) $naik->refresh()->angka_meter_bulanlalu);
    }

    public function test_admin_mereset_angka_bulan_lalu_saat_meter_diganti(): void
    {
        $lama = $this->bacaan(11, 880, 910);
        $this->resetMeter($lama)->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame(910, (int) $lama->refresh()->angka_meter);
        $this->get(route('admin.master', ['tab' => 'unit', 'cari' => 'Z-1']))->assertOk()->assertSee('Meter baru, mulai dari 0')->assertSee('Batalkan Reset');
        $this->actingAs($this->petugas)->get(route('petugas.pindai', ['unit_id' => $this->unit->id]))->assertOk()->assertViewHas('angkaLalu', 0.0);

        $this->catat(['angka_meter' => 8, 'catatan' => 'kaca buram']);
        $this->assertSame(8, (int) Tagihan::where('priode', '2026-12')->firstOrFail()->volume_pemakaian);

        Carbon::setTestNow(Carbon::parse('2027-01-10 10:00'));
        $this->catat(['angka_meter' => 20, 'catatan' => 'kaca buram']);
        $this->assertSame(12, (int) Tagihan::where('priode', '2027-01')->firstOrFail()->volume_pemakaian);
    }

    public function test_cari_unit_di_data_master(): void
    {
        UnitHunian::create(['blok_id' => $this->unit->blok_id, 'nomor_rumah' => 'Z-25', 'nama_pemilik' => 'Budi', 'nomor_wa' => '0800', 'status_huni' => 'Dihuni']);

        foreach (['Z-25', 'z25', 'Z.25', 'budi'] as $cari) {
            $units = $this->actingAs($this->admin)->get(route('admin.master', ['tab' => 'unit', 'cari' => $cari]))->assertOk()->viewData('units');
            $this->assertSame(['Z-25'], $units->pluck('nomor_rumah')->all(), $cari);
        }
    }

    public function test_reset_meter_bisa_dibatalkan(): void
    {
        $this->resetMeter($this->bacaan(11, 880, 910));
        $this->actingAs($this->admin)->delete(route('admin.master.unit.ganti-meter.batal', $this->unit->id))->assertSessionHas('success');
        $this->catat(['angka_meter' => 930, 'catatan' => 'kaca buram']);

        $this->assertSame(20, (int) Tagihan::firstOrFail()->volume_pemakaian);
    }

    public function test_reset_meter_ditolak_bila_tidak_sah(): void
    {
        $lama = $this->bacaan(11, 880, 910);
        $this->actingAs($this->petugas)->post(route('admin.master.unit.ganti-meter', $this->unit->id), ['bacaan_id' => $lama->id, 'catatan' => 'x'])->assertForbidden();
        $this->actingAs($this->admin)->post(route('admin.master.unit.ganti-meter', $this->unit->id), ['bacaan_id' => $lama->id])->assertSessionHasErrors('catatan');

        $baru = $this->bacaan(12, 910, 8, 'ter_flag');
        $this->resetMeter($lama)->assertSessionHas('error');
        $this->resetMeter($baru)->assertRedirect(route('admin.terflag', ['id' => $baru->id]));

        $this->assertNull($this->unit->refresh()->ganti_meter_bacaan_id);
    }

    private function resetMeter(BacaanMeter $bacaan)
    {
        return $this->actingAs($this->admin)->post(route('admin.master.unit.ganti-meter', $this->unit->id), ['bacaan_id' => $bacaan->id, 'catatan' => 'Meter lama macet']);
    }

    private function manual(array $data)
    {
        return $this->actingAs($this->admin)->post(route('admin.tagihan.manual.store'), $data + ['unit_id' => $this->unit->id, 'bulan' => 10, 'tahun' => 2026]);
    }

    private function bacaan(int $bulan, int $lalu, int $kini, string $status = 'valid'): BacaanMeter
    {
        return BacaanMeter::create(['unit_id' => $this->unit->id, 'user_id' => $this->petugas->id, 'foto_meter' => 'x.jpg', 'bulan' => $bulan, 'tahun' => 2026, 'angka_meter_bulanlalu' => $lalu, 'angka_meter' => $kini, 'status_verifikasi' => $status]);
    }

    private function catat(array $data)
    {
        return $this->actingAs($this->petugas)->post(route('petugas.pindai.store'), $data + ['unit_id' => $this->unit->id, 'latitude' => -4.007468, 'longitude' => 119.661131]);
    }

    private function tagihan(string $priode): Tagihan
    {
        return Tagihan::create(['unit_id' => $this->unit->id, 'tarif_id' => TarifAir::value('id'), 'priode' => $priode, 'volume_pemakaian' => 10, 'biaya_admin' => 11000, 'total_tagihan' => 50000, 'status_bayar' => 'belum_lunas', 'tgl_terbit' => "$priode-01", 'tgl_jatuh_tempo' => "$priode-20"]);
    }

    private function bayarSebagian(Tagihan $tagihan, int $jumlah): void
    {
        Pembayaran::create(['tagihan_id' => $tagihan->id, 'jumlah_bayar' => $jumlah, 'metode_bayar' => 'Tunai', 'tgl_bayar' => now(), 'status_pembayaran' => 'Sukses']);
        $tagihan->update(['status_bayar' => 'sebagian']);
    }
}
