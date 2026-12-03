<?php

namespace Tests\Feature;

use App\Models\BlokHunian;
use App\Models\Notifikasi;
use App\Models\Tagihan;
use App\Models\TarifAir;
use App\Models\UnitHunian;
use App\Models\User;
use App\Services\CyberSecurity\RsaSignatureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin']);
        Role::firstOrCreate(['name' => 'petugas']);
    }

    public function test_verifikasi_nota_rejects_requests_without_hash_or_signature_and_prevents_enumeration(): void
    {
        $blok = BlokHunian::create(['nama_blok' => 'Blok A']);
        $unit = UnitHunian::create([
            'blok_id' => $blok->id,
            'nomor_rumah' => 'A-09',
            'nama_pemilik' => 'Rahmat Hidayat',
            'nomor_wa' => '081200000009',
            'status_huni' => 'Dihuni',
        ]);
        $tarif = TarifAir::create([
            'blok_konsumsi' => '0 - 10 m³',
            'batas_bawah' => 0,
            'batas_atas' => 10,
            'tarif_per_m3' => 2000,
        ]);
        $tagihan = Tagihan::create([
            'unit_id' => $unit->id,
            'bacaan_meter_id' => null,
            'tarif_id' => $tarif->id,
            'priode' => '2026-11',
            'volume_pemakaian' => 12,
            'total_tagihan' => 37000,
            'status_bayar' => 'lunas',
            'tgl_terbit' => '2026-11-01',
            'tgl_jatuh_tempo' => '2026-11-20',
        ]);

        $issued = app(RsaSignatureService::class)->issueTagihanSignature($tagihan);

        // Tanpa hash & sig -> harus ditolak sebagai NOTA TIDAK VALID dan tidak membocorkan data warga
        $this->get('/verifikasi-nota?id='.$tagihan->id)
            ->assertOk()
            ->assertSee('NOTA TIDAK VALID')
            ->assertDontSee('Rahmat H.')
            ->assertDontSee('A-09');

        // Ada hash tapi tanpa sig -> tetap ditolak
        $this->get('/verifikasi-nota?id='.$tagihan->id.'&type=tagihan&hash='.$issued['hash_sha256'])
            ->assertOk()
            ->assertSee('NOTA TIDAK VALID')
            ->assertDontSee('Rahmat H.');

        // QR lengkap asli (id + type + hash + sig) -> tetap terverifikasi SAH
        $validPath = parse_url($issued['qr_payload'], PHP_URL_PATH).'?'.parse_url($issued['qr_payload'], PHP_URL_QUERY);
        $this->get($validPath)
            ->assertOk()
            ->assertSee('NOTA ASLI &amp; SAH', false)
            ->assertSee('Rahmat H.');
    }

    public function test_storage_fallback_blocks_path_traversal_and_disallowed_extensions(): void
    {
        $this->assertContains($this->get('/storage/../.env')->status(), [400, 403, 404]);
        $this->assertContains($this->get('/storage/..%2F.env')->status(), [400, 403, 404]);
        $this->assertContains($this->get('/storage/bacaan_meters/shell.php')->status(), [403, 404]);
    }

    public function test_deactivated_petugas_is_immediately_logged_out_on_next_request(): void
    {
        $petugas = User::create([
            'name' => 'Petugas Aktif',
            'email' => 'petugas.aktif@grandsul.web.id',
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);
        $petugas->assignRole('petugas');

        // Login awal sukses
        $this->actingAs($petugas)
            ->get(route('petugas.dashboard'))
            ->assertOk();

        // Admin menonaktifkan akun petugas saat masih login
        $petugas->update(['is_active' => false]);

        // Request berikutnya langsung di-logout dan diarahkan ke halaman login
        $this->actingAs($petugas->fresh())
            ->get(route('petugas.dashboard'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_login_rejects_partial_like_name_match_while_preserving_password123_tc_fallback(): void
    {
        $admin = User::create([
            'name' => 'Admin Pengelola Air',
            'email' => 'admin@grandsul.web.id',
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);
        $admin->assignRole('admin');

        // Potongan huruf acak ("Pengelola") tidak boleh mencocokkan akun lewat LIKE wildcard
        $this->post('/login', [
            'email' => 'Pengelola',
            'password' => 'password123',
        ])->assertSessionHasErrors('email');
        $this->assertGuest();

        // Username eksak "admin" + fallback password ("password" -> "password123") tetap berjalan untuk TC
        $this->post('/login', [
            'email' => 'admin',
            'password' => 'password',
        ])->assertRedirect(route('admin.dashboard'));
        $this->assertAuthenticatedAs($admin);
    }

    public function test_admin_profile_password_change_requires_current_password(): void
    {
        $admin = User::create([
            'name' => 'Admin Utama',
            'email' => 'admin@grandsul.web.id',
            'password' => Hash::make('secret1234'),
            'is_active' => true,
        ]);
        $admin->assignRole('admin');

        // Tanpa current_password -> ditolak
        $this->actingAs($admin)
            ->from(route('admin.dashboard'))
            ->post(route('admin.profile.update'), [
                '_profile_modal' => '1',
                'name' => 'Admin Utama',
                'email' => 'admin@grandsul.web.id',
                'password' => 'newsecret1234',
                'password_confirmation' => 'newsecret1234',
            ])
            ->assertRedirect(route('admin.dashboard'))
            ->assertSessionHasErrors('current_password');

        $this->assertTrue(Hash::check('secret1234', $admin->fresh()->password));
    }

    public function test_petugas_management_endpoints_cannot_modify_or_delete_admin_accounts(): void
    {
        $admin1 = User::create([
            'name' => 'Admin Satu',
            'email' => 'admin1@grandsul.web.id',
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);
        $admin1->assignRole('admin');

        $admin2 = User::create([
            'name' => 'Admin Dua',
            'email' => 'admin2@grandsul.web.id',
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);
        $admin2->assignRole('admin');

        $this->actingAs($admin1)
            ->post(route('admin.master.petugas.update', $admin2->id), [
                'name' => 'Diubah Paksa',
                'email' => 'admin2@grandsul.web.id',
            ])
            ->assertForbidden();

        $this->actingAs($admin1)
            ->post(route('admin.master.petugas.toggle-status', $admin2->id))
            ->assertForbidden();

        $this->actingAs($admin1)
            ->delete(route('admin.master.petugas.destroy', $admin2->id))
            ->assertForbidden();

        $this->assertTrue((bool) $admin2->fresh()->is_active);
    }

    public function test_admin_and_petugas_cannot_self_delete_via_profile_destroy(): void
    {
        $admin = User::create([
            'name' => 'Admin Utama',
            'email' => 'admin@grandsul.web.id',
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);
        $admin->assignRole('admin');

        $this->actingAs($admin)
            ->delete('/profile', ['password' => 'password123'])
            ->assertForbidden();

        $this->assertDatabaseHas('users', ['id' => $admin->id]);
    }

    public function test_web_responses_include_security_headers(): void
    {
        $response = $this->get('/login');

        $response->assertOk();
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    public function test_csv_import_sanitizes_formula_injection_and_rejects_non_csv_files(): void
    {
        $admin = User::create([
            'name' => 'Admin Import',
            'email' => 'admin.import@grandsul.web.id',
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);
        $admin->assignRole('admin');

        BlokHunian::create(['nama_blok' => 'Blok A']);

        // File PHP palsu harus ditolak
        $fakePhp = UploadedFile::fake()->create('exploit.php', 10, 'application/x-php');
        $this->actingAs($admin)
            ->post(route('admin.master.unit.import'), ['file' => $fakePhp])
            ->assertSessionHasErrors('file');

        // CSV dengan awalan formula (=, +) harus disanitasi sebelum disimpan
        $csvContent = "nomor_unit,blok,nama_pemilik,nomor_wa,status_huni\nA-99,Blok A,=CMD|test,081234567890,Dihuni\n";
        $csvFile = UploadedFile::fake()->createWithContent('units.csv', $csvContent);

        $this->actingAs($admin)
            ->post(route('admin.master.unit.import'), ['file' => $csvFile])
            ->assertRedirect(route('admin.master', ['tab' => 'unit']));

        $unit = UnitHunian::where('nomor_rumah', 'A-99')->first();
        $this->assertNotNull($unit);
        $this->assertFalse(str_starts_with((string) $unit->nama_pemilik, '='));
    }

    public function test_notification_get_endpoint_does_not_mutate_read_state(): void
    {
        $petugas = User::create([
            'name' => 'Petugas Notif',
            'email' => 'petugas.notif@grandsul.web.id',
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);
        $petugas->assignRole('petugas');

        $notif = Notifikasi::create([
            'user_id' => $petugas->id,
            'judul' => 'Uji Notif',
            'pesan' => 'Pesan uji.',
            'tipe' => 'info',
            'link' => '/petugas/dashboard',
            'status_terkirim' => true,
            'is_read' => false,
            'tgl_kirim' => now(),
        ]);

        // GET tidak boleh mengubah state is_read (mencegah CSRF via GET)
        $this->actingAs($petugas)
            ->get(route('notifikasi.read', $notif->id))
            ->assertRedirect('/petugas/dashboard');
        $this->assertFalse((bool) $notif->fresh()->is_read);

        // POST baru mengubah is_read menjadi true
        $this->actingAs($petugas)
            ->postJson(route('notifikasi.read', $notif->id))
            ->assertOk();
        $this->assertTrue((bool) $notif->fresh()->is_read);
    }
}
