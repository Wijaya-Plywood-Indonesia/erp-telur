<?php

namespace Tests\Feature;

use App\Filament\Pages\ProduksiPakanLaporan;
use App\Filament\Pages\ProduksiTelurPage;
use App\Filament\Resources\JurnalPembantuHeaders\Pages\ListJurnalPembantuHeaders;
use App\Filament\Resources\Pembelians\Pages\ViewPembelians;
use App\Filament\Resources\Penjualans\Pages\ViewPenjualan;
use App\Filament\Resources\ReturnPenjualans\Pages\ListReturnPenjualans;
use App\Filament\Resources\RiwayatBukaDatas\Pages\ListRiwayatBukaDatas;
use App\Filament\Resources\RiwayatBukaDatas\RiwayatBukaDataResource;
use App\Filament\Resources\SuratJalans\Pages\ViewSuratJalan;
use App\Filament\Resources\SuratJalans\RelationManagers\DetailsRelationManager;
use App\Models\AnakAkun;
use App\Models\Barang;
use App\Models\IdentitasToko;
use App\Models\IndukAkun;
use App\Models\JurnalPembantuHeader;
use App\Models\JurnalUmum;
use App\Models\Kandang;
use App\Models\Kategori;
use App\Models\Pembelian;
use App\Models\Penjualan;
use App\Models\ProduksiPakan;
use App\Models\ProduksiTelur;
use App\Models\ReturnPenjualan;
use App\Models\RiwayatBukaData;
use App\Models\Satuan;
use App\Models\SubAnakAkun;
use App\Models\SuratJalan;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use LogicException;
use PHPUnit\Framework\Attributes\TestDox;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Pengujian riwayat buka data (revisi skripsi No 36).
 *
 * Data divalidasi oleh satu akun lalu dibuka oleh akun lain lewat tombol yang
 * sama dengan yang dipakai pengguna, kemudian isi riwayatnya diperiksa.
 *
 * Membutuhkan MySQL/MariaDB dengan nama basis data yang mengandung "test" atau
 * "uji", karena isi basis data dikosongkan setiap kali pengujian dijalankan.
 */
class RiwayatBukaDataTest extends TestCase
{
    use RefreshDatabase;

    private User $validator;

    private User $pembuka;

    protected function beforeRefreshingDatabase(): void
    {
        $koneksi = DB::connection();

        if (! preg_match('/test|uji/i', (string) $koneksi->getDatabaseName())
            || ! in_array($koneksi->getDriverName(), ['mysql', 'mariadb'], true)) {
            throw new RuntimeException(
                'Pengujian ini mengosongkan basis data. Gunakan basis data MySQL/MariaDB khusus yang namanya mengandung "test" atau "uji".'
            );
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo('2026-12-29 09:30:00');

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Role::findOrCreate('super_admin', 'web');
        $this->validator = User::factory()->create(['name' => 'Validator Uji']);
        $this->pembuka   = User::factory()->create(['name' => 'Pembuka Uji']);
        $this->validator->assignRole('super_admin');
        $this->pembuka->assignRole('super_admin');

        $this->actingAs($this->validator);
    }

    #[TestDox('A1 Buka data produksi telur mencatat pembuka, waktu, tanggal data, bagian, dan validator sebelumnya')]
    public function test_buka_data_produksi_telur_dicatat(): void
    {
        $produksi = $this->produksiTelurTervalidasi();

        $this->actingAs($this->pembuka);
        Livewire::test(ProduksiTelurPage::class)
            ->callAction('bukaKunci', ['tanggal' => '2026-12-29', 'scope' => 'semua'])
            ->assertNotified('Kunci berhasil dibuka');

        $this->assertRiwayat('buka_data', 'produksi_telur', $produksi->id, null, 'Validator Uji', 'Produksi Telur & Analisa Korektor');
        $this->assertFalse((bool) $produksi->refresh()->is_locked);
    }

    #[TestDox('A2 Batal validasi produksi telur dicatat')]
    public function test_batal_validasi_produksi_telur_dicatat(): void
    {
        $produksi = $this->produksiTelurTervalidasi();

        $this->actingAs($this->pembuka);
        Livewire::test(ProduksiTelurPage::class)
            ->callAction('batalValidasi', ['tanggal' => '2026-12-29'])
            ->assertNotified('Validasi Dibatalkan');

        $this->assertRiwayat('batal_validasi', 'produksi_telur', $produksi->id, null, 'Validator Uji');
    }

    #[TestDox('A3 Batal validasi lalu buka data produksi pakan dicatat')]
    public function test_produksi_pakan_dicatat(): void
    {
        $pakan = ProduksiPakan::create([
            'tanggal_produksi' => '2026-12-29', 'created_by' => 'Pegawai Uji',
            'validated_by' => 'Validator Uji', 'is_locked' => true,
        ]);

        $this->actingAs($this->pembuka);
        $halaman = Livewire::test(ProduksiPakanLaporan::class);

        $halaman->callAction('batalValidasi', ['tanggal' => '2026-12-29'])->assertNotified('Validasi Dibatalkan');
        $this->assertRiwayat('batal_validasi', 'produksi_pakan', $pakan->id, null, 'Validator Uji');

        $halaman->callAction('bukaKunci', ['tanggal' => '2026-12-29'])->assertNotified('Kunci berhasil dibuka');
        $this->assertRiwayat('buka_data', 'produksi_pakan', $pakan->id, null, null, jumlah: 2);
    }

    #[TestDox('A4 Batal validasi penjualan dicatat')]
    public function test_batal_validasi_penjualan_dicatat(): void
    {
        $telur     = $this->buatBarang('Telur Kiloan', '1412-00', 50);
        $penjualan = Penjualan::create([
            'no_nota' => 'INV-UJI-1', 'tanggal' => now(), 'nama_customer' => 'Pelanggan Uji',
            'metode_pembayaran' => 'TUNAI', 'total' => 250000, 'bayar' => 250000, 'bayar_tunai' => 250000,
            'user_id' => $this->validator->id,
        ]);
        $penjualan->details()->create([
            'barang_id' => $telur->id, 'nama_barang' => $telur->nama_barang, 'satuan' => 'KG',
            'qty' => 10, 'harga_awal' => 25000, 'harga_jual' => 25000, 'potongan' => 0, 'subtotal' => 250000,
        ]);
        Livewire::test(ViewPenjualan::class, ['record' => $penjualan->id])
            ->callAction('validasi_transaksi', ['status_transaksi' => 'LUNAS']);

        $this->actingAs($this->pembuka);
        Livewire::test(ViewPenjualan::class, ['record' => $penjualan->id])
            ->callAction('batal_validasi')
            ->assertNotified('Batal Validasi Berhasil');

        $this->assertRiwayat('batal_validasi', 'penjualan', $penjualan->id, 'INV-UJI-1', 'Validator Uji');
    }

    #[TestDox('A5 Batal validasi pembelian dicatat')]
    public function test_batal_validasi_pembelian_dicatat(): void
    {
        $jagung    = $this->buatBarang('Jagung', '1500-01', 10);
        $pembelian = Pembelian::create([
            'created_by' => $this->validator->id, 'nomor_nota' => 'BELI-UJI-1', 'tanggal' => today(),
            'supplier_name' => 'Pemasok Uji', 'sub_total' => 500000, 'grand_total' => 500000,
            'status' => Pembelian::STATUS_DRAFT,
        ]);
        $pembelian->detailPembelians()->create([
            'barang_id' => $jagung->id, 'nama_barang' => $jagung->nama_barang, 'satuan' => 'KG',
            'qty' => 25, 'harga_beli' => 20000, 'diskon' => 0, 'subtotal' => 500000,
        ]);
        Livewire::test(ViewPembelians::class, ['record' => $pembelian->id])
            ->callAction('validasi_pembelian', ['status' => Pembelian::STATUS_LUNAS]);

        $this->actingAs($this->pembuka);
        Livewire::test(ViewPembelians::class, ['record' => $pembelian->id])
            ->callAction('batal_validasi')
            ->assertNotified('Batal Validasi Berhasil');

        $this->assertRiwayat('batal_validasi', 'pembelian', $pembelian->id, 'BELI-UJI-1', 'Validator Uji');
    }

    #[TestDox('A6 Batal validasi retur penjualan dicatat')]
    public function test_batal_validasi_retur_dicatat(): void
    {
        $retur = ReturnPenjualan::create([
            'no_nota' => 'INV-UJI-2', 'nama_customer' => 'Pelanggan Uji', 'tanggal' => now(),
            'is_member' => false, 'metode_pembayaran' => 'TUNAI', 'status_return' => 'DITERIMA',
            'created_by' => $this->validator->id, 'validate_by' => $this->validator->id,
        ]);

        $this->actingAs($this->pembuka);
        Livewire::test(ListReturnPenjualans::class)
            ->callTableAction('batal_validasi', $retur)
            ->assertNotified('Validasi return berhasil dibatalkan');

        $this->assertRiwayat('batal_validasi', 'retur', $retur->id, 'INV-UJI-2', 'Validator Uji');
    }

    #[TestDox('A7 Batal validasi surat jalan dicatat')]
    public function test_batal_validasi_surat_jalan_dicatat(): void
    {
        $asal   = IdentitasToko::create(['kode_toko' => 'A', 'nama_toko' => 'Gudang']);
        $tujuan = IdentitasToko::create(['kode_toko' => 'B', 'nama_toko' => 'Ruko']);
        $surat  = SuratJalan::create([
            'no_surat_jalan' => 'SJ-UJI-1', 'tanggal_kirim' => '2026-12-29', 'status' => 'dikirim',
            'toko_asal_id' => $asal->id, 'toko_tujuan_id' => $tujuan->id,
            'created_by' => $this->validator->id, 'validated_by' => $this->validator->id,
        ]);

        $this->actingAs($this->pembuka);
        Livewire::test(DetailsRelationManager::class, ['ownerRecord' => $surat, 'pageClass' => ViewSuratJalan::class])
            ->callTableAction('batalkan_validasi')
            ->assertNotified('Validasi berhasil dibatalkan');

        $this->assertRiwayat('batal_validasi', 'surat_jalan', $surat->id, 'SJ-UJI-1', 'Validator Uji');
    }

    #[TestDox('A8 Pembukaan yang ditolak dan data yang tidak terkunci tidak dicatat')]
    public function test_pembukaan_yang_tidak_terjadi_tidak_dicatat(): void
    {
        $produksi = $this->produksiTelurTervalidasi();
        $idJurnal = JurnalPembantuHeader::draft()->selectRaw('MIN(id) as id')->groupBy('jurnal')->pluck('id');
        $this->assertNotEmpty($idJurnal);
        foreach ($idJurnal as $id) {
            Livewire::test(ListJurnalPembantuHeaders::class)
                ->callTableAction('posting', JurnalPembantuHeader::find($id));
        }

        // Ditolak karena transaksinya sudah selesai diproses.
        $this->actingAs($this->pembuka);
        Livewire::test(ProduksiTelurPage::class)
            ->callAction('bukaKunci', ['tanggal' => '2026-12-29', 'scope' => 'semua'])
            ->assertNotified('Tidak bisa membuka data');
        $this->assertTrue((bool) $produksi->refresh()->is_validated);

        // Ditolak karena akun tidak berwenang.
        $this->actingAs(User::factory()->create());
        Livewire::test(ProduksiTelurPage::class)->call('bukaKunci', '2026-12-29', 'semua')->assertNotified('Tidak diizinkan.');

        // Data yang memang tidak terkunci.
        ProduksiPakan::create(['tanggal_produksi' => '2026-12-28', 'created_by' => 'Pegawai Uji', 'is_locked' => false]);
        $this->actingAs($this->pembuka);
        Livewire::test(ProduksiPakanLaporan::class)
            ->callAction('bukaKunci', ['tanggal' => '2026-12-28'])
            ->assertNotified('Kunci berhasil dibuka');

        $this->assertDatabaseCount('riwayat_buka_data', 0);
    }

    #[TestDox('A9 Halaman riwayat hanya bisa dilihat akun berwenang dan isinya tidak bisa diubah atau dihapus')]
    public function test_riwayat_hanya_baca(): void
    {
        $pakan   = ProduksiPakan::create(['tanggal_produksi' => '2026-12-29', 'created_by' => 'Pegawai Uji', 'is_locked' => true]);
        $riwayat = RiwayatBukaData::catat($pakan, RiwayatBukaData::AKSI_BUKA);

        Livewire::test(ListRiwayatBukaDatas::class)
            ->assertCanSeeTableRecords([$riwayat])
            ->assertSee('Validator Uji')
            ->assertSee('29/12/2026 09:30');
        $this->assertFalse(RiwayatBukaDataResource::canCreate());
        $this->assertFalse(RiwayatBukaDataResource::canEdit($riwayat));
        $this->assertFalse(RiwayatBukaDataResource::canDelete($riwayat));

        foreach ([fn () => $riwayat->update(['nama_pengguna' => 'Lain']), fn () => $riwayat->delete()] as $ubah) {
            try {
                $ubah();
                $this->fail('Riwayat seharusnya tidak bisa diubah.');
            } catch (LogicException) {
                $this->assertDatabaseHas('riwayat_buka_data', ['id' => $riwayat->id, 'nama_pengguna' => 'Validator Uji']);
            }
        }

        $this->actingAs(User::factory()->create());
        $this->get(RiwayatBukaDataResource::getUrl())->assertForbidden();
    }

    // ── Pembantu ────────────────────────────────────────────────────────────

    private function produksiTelurTervalidasi(): ProduksiTelur
    {
        $this->buatBarang('Telur Petian', '1411-00', 2);
        $this->buatBarang('Telur Kiloan', '1412-00', 10);
        $this->buatBarang('Telur Bentes', '1413-00', 0);
        $kandang = Kandang::create(['nama_kandang' => 'Kandang Uji', 'is_aktif' => true]);

        Livewire::test(ProduksiTelurPage::class)
            ->set("gridData.{$kandang->id}.0.butir", 900)
            ->set("gridData.{$kandang->id}.0.kilo", 57)
            ->call('save')
            ->set('korektorPeti', 3)
            ->set('korektorKiloan', 20)
            ->set('korektorSisa', 5)
            ->set('korektorBentes', 2)
            ->call('saveKorektorOnly')
            ->call('validateProduksi');

        $produksi = ProduksiTelur::sole();
        $this->assertTrue((bool) $produksi->is_validated);

        return $produksi;
    }

    private function buatBarang(string $nama, string $kodeAkun, float $stok): Barang
    {
        $induk = IndukAkun::firstOrCreate(['kode_induk_akun' => '1000'], ['nama_induk_akun' => 'Aset']);
        $anak  = AnakAkun::firstOrCreate(
            ['kode_anak_akun' => '1400'],
            ['id_induk_akun' => $induk->id, 'nama_anak_akun' => 'Persediaan'],
        );
        $akun = SubAnakAkun::create([
            'id_anak_akun' => $anak->id, 'kode_sub_anak_akun' => $kodeAkun, 'nama_sub_anak_akun' => $nama,
        ]);

        if ($stok > 0) {
            JurnalUmum::create([
                'tgl' => today(), 'jurnal' => 0, 'no_akun' => $kodeAkun, 'nama_akun' => $nama,
                'keterangan' => 'Stok awal', 'banyak' => $stok, 'harga' => 20000, 'map' => 'd',
            ]);
        }

        return Barang::create([
            'kode_barang'      => 'UJI-' . $kodeAkun,
            'nama_barang'      => $nama,
            'id_sub_anak_akun' => $akun->id,
            'id_kategori'      => Kategori::firstOrCreate(['nama_kategori' => 'Umum'])->id,
            'id_satuan'        => Satuan::firstOrCreate(['nama_satuan' => 'KG'])->id,
            'harga_beli'       => 20000,
            'harga_jual'       => 25000,
        ]);
    }

    private function assertRiwayat(
        string $aksi,
        string $jenis,
        int $dataId,
        ?string $nomor,
        ?string $validator,
        ?string $bagian = null,
        int $jumlah = 1,
    ): void {
        $this->assertDatabaseCount('riwayat_buka_data', $jumlah);
        $this->assertDatabaseHas('riwayat_buka_data', [
            'user_id'              => $this->pembuka->id,
            'nama_pengguna'        => 'Pembuka Uji',
            'created_at'           => '2026-12-29 09:30:00',
            'aksi'                 => $aksi,
            'jenis_data'           => $jenis,
            'data_id'              => $dataId,
            'nomor_data'           => $nomor,
            'tanggal_data'         => '2026-12-29',
            'validator_sebelumnya' => $validator,
            'bagian'               => $bagian,
        ]);
    }
}
