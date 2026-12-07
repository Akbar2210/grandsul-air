<?php

namespace Tests\Feature;

use App\Models\BacaanMeter;
use App\Models\BlokHunian;
use App\Models\Tagihan;
use App\Models\TarifAir;
use App\Models\UnitHunian;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PembayaranTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin']);
    }

    /**
     * @return array{admin: User, tagihan: Tagihan}
     */
    private function createAdminAndUnpaidTagihan(): array
    {
        $admin = User::factory()->create(['name' => 'Admin Pengelola Air']);
        $admin->assignRole('admin');

        $blok = BlokHunian::query()->create(['nama_blok' => 'Blok A']);
        $unit = UnitHunian::query()->create([
            'blok_id' => $blok->id,
            'nomor_rumah' => 'A-05',
            'nama_pemilik' => 'Nur Hidayah',
            'nomor_wa' => '081200000005',
            'status_huni' => 'Dihuni',
        ]);
        $tarif = TarifAir::query()->create([
            'blok_konsumsi' => '0 - 10 m³',
            'batas_bawah' => 0,
            'batas_atas' => 10,
            'tarif_per_m3' => 2000,
        ]);
        $bacaan = BacaanMeter::query()->create([
            'unit_id' => $unit->id,
            'user_id' => $admin->id,
            'foto_meter' => 'sample.jpg',
            'bulan' => 11,
            'tahun' => 2026,
            'angka_meter_bulanlalu' => 1000,
            'angka_meter' => 1014,
            'status_verifikasi' => 'valid',
        ]);
        $tagihan = Tagihan::query()->create([
            'unit_id' => $unit->id,
            'bacaan_meter_id' => $bacaan->id,
            'tarif_id' => $tarif->id,
            'priode' => '2026-11',
            'volume_pemakaian' => 14,
            'total_tagihan' => 32000,
            'status_bayar' => 'belum_lunas',
            'tgl_terbit' => '2026-11-01',
            'tgl_jatuh_tempo' => '2026-11-20',
        ]);

        return ['admin' => $admin, 'tagihan' => $tagihan];
    }

    public function test_admin_stays_on_pembayaran_page_and_sees_green_success_box_after_saving(): void
    {
        ['admin' => $admin, 'tagihan' => $tagihan] = $this->createAdminAndUnpaidTagihan();

        $response = $this->actingAs($admin)->post(route('admin.pembayaran.store'), [
            'tagihan_id' => $tagihan->id,
            'jumlah_bayar' => 32000,
            'metode_bayar' => 'Tunai',
            'tgl_bayar' => '2026-11-28',
        ]);

        $response->assertRedirect(route('admin.pembayaran'));
        $response->assertSessionHas('pembayaran_success');
        $response->assertSessionMissing('success');

        $this->assertDatabaseHas('pembayarans', [
            'tagihan_id' => $tagihan->id,
            'jumlah_bayar' => 32000,
            'metode_bayar' => 'Tunai',
            'status_pembayaran' => 'Sukses',
        ]);
        $this->assertDatabaseHas('tagihans', [
            'id' => $tagihan->id,
            'status_bayar' => 'lunas',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $admin->id,
        ]);

        $page = $this->actingAs($admin)->get(route('admin.pembayaran'));
        $page->assertOk();
        $page->assertSeeInOrder(['Simpan', 'bg-[#DCFCE7]', 'Pembayaran berhasil'], false);
    }

    public function test_partial_payment_stays_on_pembayaran_page_and_marks_status_sebagian(): void
    {
        ['admin' => $admin, 'tagihan' => $tagihan] = $this->createAdminAndUnpaidTagihan();

        $response = $this->actingAs($admin)->post(route('admin.pembayaran.store'), [
            'tagihan_id' => $tagihan->id,
            'jumlah_bayar' => 15000,
            'metode_bayar' => 'Transfer',
            'tgl_bayar' => '2026-11-28',
        ]);

        $response->assertRedirect(route('admin.pembayaran'));
        $response->assertSessionHas('pembayaran_success');

        $this->assertDatabaseHas('tagihans', [
            'id' => $tagihan->id,
            'status_bayar' => 'sebagian',
        ]);

        $page = $this->actingAs($admin)->get(route('admin.pembayaran'));
        $page->assertOk();
        $page->assertSee('Pembayaran berhasil');
        $page->assertSee('SEBAGIAN');
    }

    public function test_invalid_payment_returns_validation_errors_on_pembayaran_page(): void
    {
        ['admin' => $admin, 'tagihan' => $tagihan] = $this->createAdminAndUnpaidTagihan();

        $response = $this->actingAs($admin)
            ->from(route('admin.pembayaran'))
            ->post(route('admin.pembayaran.store'), [
                'tagihan_id' => $tagihan->id,
                'jumlah_bayar' => 500,
                'metode_bayar' => 'Tunai',
                'tgl_bayar' => '2026-11-28',
            ]);

        $response->assertRedirect(route('admin.pembayaran'));
        $response->assertSessionHasErrors('jumlah_bayar');
        $this->assertDatabaseCount('pembayarans', 0);
    }

    public function test_pembayaran_page_displays_bill_period_and_dynamic_code_for_older_arrears(): void
    {
        ['admin' => $admin, 'tagihan' => $tagihanNov] = $this->createAdminAndUnpaidTagihan();

        $tagihanOct = Tagihan::query()->create([
            'unit_id' => $tagihanNov->unit_id,
            'bacaan_meter_id' => $tagihanNov->bacaan_meter_id,
            'tarif_id' => $tagihanNov->tarif_id,
            'priode' => '2026-10',
            'volume_pemakaian' => 10,
            'total_tagihan' => 31000,
            'status_bayar' => 'belum_lunas',
            'tgl_terbit' => '2026-10-01',
            'tgl_jatuh_tempo' => '2026-10-20',
        ]);

        $expectedOctCode = 'TGH-2610-'.str_pad((string) $tagihanOct->id, 4, '0', STR_PAD_LEFT);

        $page = $this->actingAs($admin)->get(route('admin.pembayaran'));
        $page->assertOk();
        $page->assertSee('Oct 2026');
        $page->assertSee('Nov 2026');
        $page->assertSee($expectedOctCode);
    }

    public function test_tagihan_page_shows_unpaid_and_partial_bills_and_hides_paid_bills_without_requeueing_batch(): void
    {
        ['admin' => $admin, 'tagihan' => $tagihan] = $this->createAdminAndUnpaidTagihan();
        $kodeTagihan = 'TGH-2611-'.str_pad((string) $tagihan->id, 4, '0', STR_PAD_LEFT);

        // 1. Saat belum lunas, tagihan tampil di menu Tagihan
        $this->actingAs($admin)
            ->get(route('admin.tagihan', ['periode' => '2026-11']))
            ->assertOk()
            ->assertSee($kodeTagihan)
            ->assertSee('Belum Dibayar');

        // 2. Pembayaran sebagian tetap tampil di menu Tagihan dengan status Sebagian
        $this->actingAs($admin)->post(route('admin.pembayaran.store'), [
            'tagihan_id' => $tagihan->id,
            'jumlah_bayar' => 12000,
            'metode_bayar' => 'Tunai',
            'tgl_bayar' => '2026-11-28',
        ])->assertRedirect(route('admin.pembayaran'));

        $this->actingAs($admin)
            ->get(route('admin.tagihan', ['periode' => '2026-11']))
            ->assertOk()
            ->assertSee($kodeTagihan)
            ->assertSee('Sebagian');

        // 3. Setelah pelunasan sisa tagihan, tidak tampil lagi di Tagihan (termasuk jika filter status=lunas),
        //    tetapi masuk Riwayat Pembayaran dan tetap dihitung sudah terbit di antrean batch (unbilled_count = 0)
        $this->actingAs($admin)->post(route('admin.pembayaran.store'), [
            'tagihan_id' => $tagihan->id,
            'jumlah_bayar' => 20000,
            'metode_bayar' => 'Transfer',
            'tgl_bayar' => '2026-11-29',
        ])->assertRedirect(route('admin.pembayaran'));

        $afterPaidResponse = $this->actingAs($admin)
            ->get(route('admin.tagihan', ['periode' => '2026-11']));
        $afterPaidResponse->assertOk();
        $afterPaidResponse->assertDontSee($kodeTagihan);
        $afterPaidResponse->assertSee('Antrean Kosong (0 Unit Siap Diproses)');

        $this->actingAs($admin)
            ->get(route('admin.tagihan', ['periode' => '2026-11', 'status' => 'lunas']))
            ->assertOk()
            ->assertDontSee($kodeTagihan);

        $this->actingAs($admin)
            ->get(route('admin.riwayat-pembayaran', ['periode' => '2026-11']))
            ->assertOk()
            ->assertSee('A-05')
            ->assertSee('Cetak Nota');
    }
}
