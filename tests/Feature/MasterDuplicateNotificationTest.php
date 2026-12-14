<?php

namespace Tests\Feature;

use App\Models\BlokHunian;
use App\Models\TarifAir;
use App\Models\UnitHunian;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MasterDuplicateNotificationTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        $role = Role::firstOrCreate(['name' => 'admin']);
        Role::firstOrCreate(['name' => 'petugas']);
        $admin = User::factory()->create([
            'email' => 'admin@grandsul.web.id',
            'password' => Hash::make('password123'),
        ]);
        $admin->assignRole($role);

        return $admin;
    }

    public function test_duplicate_unit_shows_clear_error_notification_and_does_not_save(): void
    {
        $admin = $this->createAdmin();
        $blok = BlokHunian::create(['nama_blok' => 'Blok A', 'keterangan_wilayah' => 'Sektor A']);
        UnitHunian::create([
            'blok_id' => $blok->id,
            'nomor_rumah' => 'A-12',
            'nama_pemilik' => 'Budi Santoso',
            'nomor_wa' => '081234567890',
            'status_huni' => 'Dihuni',
        ]);

        $response = $this->actingAs($admin)
            ->followingRedirects()
            ->post(route('admin.master.unit.store'), [
                'nomor_rumah' => 'a-12',
                'nama_pemilik' => 'Andi Rahman',
                'blok_id' => $blok->id,
                'nomor_wa' => '082144556677',
            ]);

        $response->assertOk();
        $response->assertSee('Data unit tidak tersimpan karena Nomor Unit', false);
        $response->assertSee('sudah terdaftar di sistem', false);
        $this->assertSame(1, UnitHunian::query()->whereRaw('LOWER(nomor_rumah) = ?', ['a-12'])->count());
    }

    public function test_duplicate_blok_shows_clear_error_notification_and_does_not_save(): void
    {
        $admin = $this->createAdmin();
        BlokHunian::create(['nama_blok' => 'Blok A', 'keterangan_wilayah' => 'Sektor A']);

        $response = $this->actingAs($admin)
            ->followingRedirects()
            ->post(route('admin.master.blok.store'), [
                'nama_blok' => 'blok a',
                'keterangan_wilayah' => 'Duplikat',
            ]);

        $response->assertOk();
        $response->assertSee('Data blok tidak tersimpan karena Blok', false);
        $response->assertSee('sudah terdaftar di sistem', false);
        $this->assertSame(1, BlokHunian::query()->whereRaw('LOWER(nama_blok) = ?', ['blok a'])->count());
    }

    public function test_duplicate_petugas_shows_clear_error_notification_and_does_not_save(): void
    {
        $admin = $this->createAdmin();
        $petugasRole = Role::firstOrCreate(['name' => 'petugas']);
        $existing = User::factory()->create([
            'name' => 'Rahmat Hidayat',
            'email' => 'rahmat@grandsul.web.id',
            'password' => Hash::make('petugas123'),
        ]);
        $existing->assignRole($petugasRole);

        $response = $this->actingAs($admin)
            ->followingRedirects()
            ->post(route('admin.master.petugas.store'), [
                'name' => 'Hasanuddin',
                'email' => 'RAHMAT@grandsul.web.id',
                'password' => 'petugas123',
            ]);

        $response->assertOk();
        $response->assertSee('Data petugas tidak tersimpan karena Email', false);
        $response->assertSee('sudah digunakan oleh akun lain', false);
        $this->assertSame(1, User::query()->whereRaw('LOWER(email) = ?', ['rahmat@grandsul.web.id'])->count());
    }

    public function test_tarif_overlap_is_rejected_with_error_notification(): void
    {
        $admin = $this->createAdmin();
        TarifAir::create(['blok_konsumsi' => '11 - 20 m³', 'batas_bawah' => 11, 'batas_atas' => 20, 'tarif_per_m3' => 3000]);

        $response = $this->actingAs($admin)
            ->post(route('admin.master.tarif.store'), [
                'blok_konsumsi' => 'Overlap 15 - 25 m³',
                'batas_bawah' => 15,
                'batas_atas' => 25,
                'tarif_per_m3' => 4000,
            ]);

        $response->assertRedirect(route('admin.master', ['tab' => 'tarif']));
        $response->assertSessionHas('error');
        $this->assertSame(1, TarifAir::query()->count());
    }
}
