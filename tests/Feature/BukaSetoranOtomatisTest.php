<?php

namespace Tests\Feature;

use App\Models\Penjualan;
use App\Models\Satpam;
use App\Models\SatpamSetoran;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class BukaSetoranOtomatisTest extends TestCase
{
    use RefreshDatabase;

    private function buatSatpam(string $pabrik, string $nama, bool $aktif = true): Satpam
    {
        return Satpam::create([
            'pabrik'         => $pabrik,
            'nama'           => $nama,
            'kode_akses'     => strtoupper(substr($nama, 0, 4)) . rand(10, 99),
            'aktif'          => $aktif,
            'maks_perangkat' => 0,
        ]);
    }

    /** 1. Membuka setoran untuk semua pabrik yang memiliki satpam aktif */
    public function test_membuka_setoran_untuk_semua_pabrik_aktif(): void
    {
        $this->buatSatpam('wijaya', 'Toni', true);
        $this->buatSatpam('wahana', 'Budi', true);

        $this->artisan('satpam:buka-setoran')
            ->assertExitCode(0);

        $this->assertDatabaseHas('satpam_setorans', [
            'pabrik'              => 'wijaya',
            'status'              => 'DIBUKA',
            'sampai_penjualan_id' => 0,
            'dibuka_oleh'         => null,
        ]);

        $this->assertDatabaseHas('satpam_setorans', [
            'pabrik'              => 'wahana',
            'status'              => 'DIBUKA',
            'sampai_penjualan_id' => 0,
            'dibuka_oleh'         => null,
        ]);
    }

    /** 2. Opsi --pabrik membatasi pembukaan hanya ke pabrik tertentu */
    public function test_opsi_pabrik_hanya_membuka_satu_pabrik(): void
    {
        $this->buatSatpam('wijaya', 'Toni', true);
        $this->buatSatpam('wahana', 'Budi', true);

        $this->artisan('satpam:buka-setoran', ['--pabrik' => 'wijaya'])
            ->assertExitCode(0);

        $this->assertDatabaseHas('satpam_setorans', ['pabrik' => 'wijaya', 'status' => 'DIBUKA']);
        $this->assertDatabaseMissing('satpam_setorans', ['pabrik' => 'wahana']);
    }

    /** 3. Pabrik tanpa satpam aktif dilewati dan tidak membuat setoran */
    public function test_melewati_pabrik_tanpa_satpam_aktif(): void
    {
        $this->buatSatpam('wijaya', 'Toni', false);

        $this->artisan('satpam:buka-setoran', ['--pabrik' => 'wijaya'])
            ->expectsOutputToContain('tidak ada satpam aktif, dilewati.')
            ->assertExitCode(0);

        $this->assertDatabaseCount('satpam_setorans', 0);
    }

    /** 4. Idempotent: tidak membuat setoran ganda jika status masih DIBUKA */
    public function test_tidak_membuka_ulang_jika_setoran_masih_dibuka(): void
    {
        $this->buatSatpam('wijaya', 'Toni', true);

        SatpamSetoran::create([
            'pabrik'              => 'wijaya',
            'status'              => 'DIBUKA',
            'sampai_penjualan_id' => 0,
            'total'               => 0,
            'jumlah_nota'         => 0,
            'dibuka_pada'         => now()->subHour(),
        ]);

        $this->artisan('satpam:buka-setoran', ['--pabrik' => 'wijaya'])
            ->expectsOutputToContain('masih terbuka dari sebelumnya')
            ->assertExitCode(0);

        $this->assertDatabaseCount('satpam_setorans', 1);
    }

    /** 5. Tetap membuka setoran walau belum ada nota penjualan ($izinkanKosong = true) */
    public function test_tetap_membuka_setoran_walau_penjualan_kosong(): void
    {
        $this->buatSatpam('wijaya', 'Toni', true);

        $this->artisan('satpam:buka-setoran', ['--pabrik' => 'wijaya'])
            ->assertExitCode(0);

        $this->assertDatabaseHas('satpam_setorans', [
            'pabrik'      => 'wijaya',
            'status'      => 'DIBUKA',
            'total'       => 0,
            'jumlah_nota' => 0,
        ]);
    }

    /** 6. Menghitung gabungan nota semua satpam di pabrik yang sama */
    public function test_menghitung_gabungan_nota_seluruh_satpam_dalam_satu_pabrik(): void
    {
        $toni    = $this->buatSatpam('wijaya', 'Toni', true);
        $iswandi = $this->buatSatpam('wijaya', 'Iswandi', true);

        Penjualan::create(['satpam_id' => $toni->id, 'total' => 150000]);
        Penjualan::create(['satpam_id' => $iswandi->id, 'total' => 250000]);

        $this->artisan('satpam:buka-setoran', ['--pabrik' => 'wijaya'])
            ->assertExitCode(0);

        $this->assertDatabaseHas('satpam_setorans', [
            'pabrik'      => 'wijaya',
            'status'      => 'DIBUKA',
            'total'       => 400000,
            'jumlah_nota' => 2,
        ]);
    }

    /** 7. Mengabaikan transaksi DIBATALKAN dan transaksi yang sudah disetor */
    public function test_mengabaikan_nota_dibatalkan_dan_sudah_disetor(): void
    {
        $toni = $this->buatSatpam('wijaya', 'Toni', true);

        $setoranLama = SatpamSetoran::create([
            'pabrik'              => 'wijaya',
            'status'              => 'SELESAI',
            'sampai_penjualan_id' => 0,
            'total'               => 50000,
            'jumlah_nota'         => 1,
            'dibuka_pada'         => now()->subDay(),
            'ditutup_pada'        => now()->subHours(12),
        ]);

        // Valid & belum disetor (harus ikut)
        Penjualan::create(['satpam_id' => $toni->id, 'total' => 100000, 'status_transaksi' => null, 'satpam_setoran_id' => null]);
        // Dibatalkan (harus diabaikan)
        Penjualan::create(['satpam_id' => $toni->id, 'total' => 200000, 'status_transaksi' => 'DIBATALKAN', 'satpam_setoran_id' => null]);
        // Sudah masuk setoran lama (harus diabaikan)
        Penjualan::create(['satpam_id' => $toni->id, 'total' => 50000, 'status_transaksi' => null, 'satpam_setoran_id' => $setoranLama->id]);

        $this->artisan('satpam:buka-setoran', ['--pabrik' => 'wijaya'])
            ->assertExitCode(0);

        $this->assertDatabaseHas('satpam_setorans', [
            'pabrik'      => 'wijaya',
            'status'      => 'DIBUKA',
            'total'       => 100000,
            'jumlah_nota' => 1,
        ]);
    }

    /** 8. Bisa membuka sesi baru setelah sesi sebelumnya ditutup (status SELESAI) */
    public function test_membuka_sesi_baru_setelah_sesi_sebelumnya_selesai(): void
    {
        $this->buatSatpam('wijaya', 'Toni', true);

        SatpamSetoran::create([
            'pabrik'              => 'wijaya',
            'status'              => 'SELESAI',
            'sampai_penjualan_id' => 0,
            'total'               => 300000,
            'jumlah_nota'         => 3,
            'dibuka_pada'         => now()->subDay(),
            'ditutup_pada'        => now()->subHours(10),
        ]);

        $this->artisan('satpam:buka-setoran', ['--pabrik' => 'wijaya'])
            ->assertExitCode(0);

        $this->assertEquals(2, SatpamSetoran::where('pabrik', 'wijaya')->count());
        $this->assertEquals(1, SatpamSetoran::where('pabrik', 'wijaya')->where('status', 'DIBUKA')->count());
    }

    /** 9. Scheduler mendaftarkan command pada jam 07:30 Asia/Jakarta saat config terisi */
    public function test_scheduler_terdaftar_pada_jam_yang_dikonfigurasi(): void
    {
        Config::set('satpam.buka_otomatis', '07:30');

        // Muat ulang definisi console routes dengan config baru
        app()->forgetInstance(Schedule::class);
        require base_path('routes/console.php');

        $events = collect(app(Schedule::class)->events())
            ->filter(fn($event) => str_contains($event->command, 'satpam:buka-setoran'));

        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertEquals('30 7 * * *', $event->expression);
        $this->assertEquals('Asia/Jakarta', $event->timezone);
    }

    /** 10. Scheduler tidak mendaftarkan command jika SATPAM_BUKA_OTOMATIS dikosongkan */
    public function test_scheduler_nonaktif_jika_konfigurasi_kosong(): void
    {
        Config::set('satpam.buka_otomatis', '');

        app()->forgetInstance(Schedule::class);
        require base_path('routes/console.php');

        $events = collect(app(Schedule::class)->events())
            ->filter(fn($event) => str_contains($event->command, 'satpam:buka-setoran'));

        $this->assertCount(0, $events);
    }
}
