<?php

namespace Tests\Feature;

use App\Filament\Pages\ProduksiPakanLaporan;
use App\Filament\Pages\ProduksiTelurPage;
use App\Filament\Pages\StockOpnamePage;
use App\Filament\Resources\JurnalPembantuHeaders\Pages\ListJurnalPembantuHeaders;
use App\Filament\Resources\Pembelians\Pages\ViewPembelians;
use App\Filament\Resources\Penjualans\Pages\PosPenjualan;
use App\Filament\Resources\Penjualans\Pages\ViewPenjualan;
use App\Filament\Resources\ReturnPenjualans\Pages\ListReturnPenjualans;
use App\Models\AnakAkun;
use App\Models\Barang;
use App\Models\IndukAkun;
use App\Models\JurnalPembantuHeader;
use App\Models\JurnalUmum;
use App\Models\Kandang;
use App\Models\Kategori;
use App\Models\Pembelian;
use App\Models\Penjualan;
use App\Models\ReturnPenjualan;
use App\Models\Satuan;
use App\Models\SubAnakAkun;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Pengujian otomatis logika stok (revisi skripsi No 35).
 *
 * Setiap uji menjalankan tombol yang sama dengan yang dipakai pengguna, lalu
 * membandingkan stok sebelum dan sesudahnya. Stok dibaca dari
 * Barang::stok_buku_besar, yaitu jumlah debit dikurangi kredit di Jurnal Umum.
 * Karena stok baru berubah setelah jurnal diposting, setiap uji ikut memposting
 * jurnal pembantu lewat selesaikanTransaksi().
 *
 * Hasil yang diharapkan mengikuti aturan bisnis, bukan perilaku kode saat ini.
 * Uji yang gagal menunjukkan bagian aplikasi yang belum sesuai aturan.
 *
 * Membutuhkan MySQL/MariaDB dengan nama basis data yang mengandung "test" atau
 * "uji", karena isi basis data dikosongkan setiap kali pengujian dijalankan.
 */
#[Group('stok')]
class PengujianLogikaStokTest extends TestCase
{
    use RefreshDatabase;

    private int $nomorBarang = 0;

    protected function beforeRefreshingDatabase(): void
    {
        $koneksi = DB::connection();

        if (! preg_match('/test|uji/i', (string) $koneksi->getDatabaseName())
            || ! in_array($koneksi->getDriverName(), ['mysql', 'mariadb'], true)) {
            throw new RuntimeException(
                'Pengujian stok mengosongkan basis data. Gunakan basis data MySQL/MariaDB khusus yang namanya mengandung "test" atau "uji".'
            );
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Role::findOrCreate('super_admin', 'web');
        $admin = User::factory()->create(['name' => 'Admin Uji']);
        $admin->assignRole('super_admin');
        $this->actingAs($admin);
    }

    // ── Produksi pakan ──────────────────────────────────────────────────────

    #[TestDox('S1 Produksi pakan mengurangi stok bahan mentah dan menambah stok pakan campuran')]
    public function test_produksi_pakan_mengubah_stok_bahan_dan_pakan(): void
    {
        $jagung   = $this->buatBarang('Jagung', '1500-01', stok: 100, kategori: 'Pakan Mentah');
        $campuran = $this->buatBarang('Pakan Layer 1', '1500-11', stok: 20, kategori: 'Pakan');

        $halaman = Livewire::test(ProduksiPakanLaporan::class);
        $indeks  = collect($halaman->get('mentahState'))->search(fn ($b) => $b['barang_id'] === $jagung->id);

        $halaman->set("mentahState.{$indeks}.l1", 40)
            ->call('save')
            ->call('validateData');
        $this->selesaikanTransaksi();

        $this->assertStok(60, $jagung);
        $this->assertStok(60, $campuran);
    }

    // ── Pembelian ───────────────────────────────────────────────────────────

    #[TestDox('S2 Pembelian yang divalidasi menambah stok sesuai jumlah')]
    public function test_pembelian_menambah_stok(): void
    {
        $jagung = $this->buatBarang('Jagung', '1500-01', stok: 10);

        $this->validasiPembelian($this->buatPembelian($jagung, qty: 25), Pembelian::STATUS_LUNAS);
        $this->selesaikanTransaksi();

        $this->assertStok(35, $jagung);
    }

    #[TestDox('S3 Pembelian dengan potongan harga tetap menambah stok sesuai jumlah')]
    public function test_pembelian_dengan_diskon_menambah_stok(): void
    {
        $jagung = $this->buatBarang('Jagung', '1500-01', stok: 10);

        $this->validasiPembelian($this->buatPembelian($jagung, qty: 25, diskon: 5000), Pembelian::STATUS_LUNAS);
        $this->selesaikanTransaksi();

        $this->assertStok(35, $jagung);
    }

    #[TestDox('S4 Pembelian yang divalidasi dengan status Dibatalkan tidak mengubah stok')]
    public function test_pembelian_dibatalkan_tidak_menambah_stok(): void
    {
        $jagung = $this->buatBarang('Jagung', '1500-01', stok: 10);

        $this->validasiPembelian($this->buatPembelian($jagung, qty: 25), Pembelian::STATUS_BATAL);
        $this->selesaikanTransaksi();

        $this->assertStok(10, $jagung);
    }

    // ── Produksi telur ──────────────────────────────────────────────────────

    #[TestDox('S5 Produksi telur menambah stok petian, kiloan, dan bentes sesuai hasil korektor')]
    public function test_produksi_telur_menambah_stok_sesuai_korektor(): void
    {
        $petian  = $this->buatBarang('Telur Petian', '1411-00', stok: 2);
        $kiloan  = $this->buatBarang('Telur Kiloan', '1412-00', stok: 10);
        $bentes  = $this->buatBarang('Telur Bentes', '1413-00', stok: 0);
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
        $this->selesaikanTransaksi();

        $this->assertStok(5, $petian);
        $this->assertStok(35, $kiloan);
        $this->assertStok(2, $bentes);
    }

    // ── Penjualan ───────────────────────────────────────────────────────────

    #[TestDox('S6 Penjualan yang divalidasi mengurangi stok sesuai jumlah')]
    public function test_penjualan_mengurangi_stok(): void
    {
        $telur = $this->buatBarang('Telur Kiloan', '1412-00', stok: 50);

        $this->validasiPenjualan($this->buatPenjualan($telur, qty: 34));
        $this->selesaikanTransaksi();

        $this->assertStok(16, $telur);
    }

    #[TestDox('S7 Halaman kasir menolak menyimpan penjualan yang melebihi stok')]
    public function test_kasir_menolak_penjualan_melebihi_stok(): void
    {
        $telur = $this->buatBarang('Telur Kiloan', '1412-00', stok: 50);

        Livewire::test(PosPenjualan::class)
            ->call('selectBarang', $telur->id)
            ->set("cart.{$telur->id}.qty", 60)
            ->set("cart.{$telur->id}.subtotal", 60 * 25000)
            ->set('total', 60 * 25000)
            ->set('nama_customer', 'Pelanggan Uji')
            ->set('bayar', 60 * 25000)
            ->call('simpanPenjualan')
            ->assertNotified('Transaksi Gagal');

        $this->assertDatabaseCount('penjualans', 0);
        $this->assertStok(50, $telur);
    }

    #[TestDox('S8 Validasi penjualan yang melebihi stok ditolak')]
    public function test_validasi_penjualan_melebihi_stok_ditolak(): void
    {
        $telur     = $this->buatBarang('Telur Kiloan', '1412-00', stok: 50);
        $penjualan = $this->buatPenjualan($telur, qty: 60);

        $this->validasiPenjualan($penjualan)->assertHasErrors('stok');
        $this->selesaikanTransaksi();

        $this->assertNull($penjualan->refresh()->validated_by);
        $this->assertStok(50, $telur);
    }

    #[TestDox('S9 Penjualan kedua ditolak bila stok sudah terpakai penjualan pertama yang selesai diproses')]
    public function test_penjualan_kedua_ditolak_setelah_yang_pertama_selesai(): void
    {
        $telur   = $this->buatBarang('Telur Kiloan', '1412-00', stok: 50);
        $pertama = $this->buatPenjualan($telur, qty: 34);
        $kedua   = $this->buatPenjualan($telur, qty: 34);

        $this->validasiPenjualan($pertama);
        $this->selesaikanTransaksi();
        $this->validasiPenjualan($kedua)->assertHasErrors('stok');
        $this->selesaikanTransaksi();

        $this->assertNull($kedua->refresh()->validated_by);
        $this->assertStok(16, $telur);
    }

    #[TestDox('S10 Penjualan kedua ditolak walaupun penjualan pertama belum selesai diproses')]
    public function test_dua_penjualan_beruntun_tidak_melebihi_stok(): void
    {
        $telur   = $this->buatBarang('Telur Kiloan', '1412-00', stok: 50);
        $pertama = $this->buatPenjualan($telur, qty: 34);
        $kedua   = $this->buatPenjualan($telur, qty: 34);

        $this->validasiPenjualan($pertama);
        $this->validasiPenjualan($kedua);
        $this->selesaikanTransaksi();

        $this->assertStok(16, $telur);
    }

    #[TestDox('S11 Pembatalan validasi penjualan mengembalikan stok')]
    public function test_batal_validasi_penjualan_mengembalikan_stok(): void
    {
        $telur     = $this->buatBarang('Telur Kiloan', '1412-00', stok: 50);
        $penjualan = $this->buatPenjualan($telur, qty: 34);

        $this->validasiPenjualan($penjualan);
        $this->selesaikanTransaksi();
        $this->batalValidasiPenjualan($penjualan);
        $this->selesaikanTransaksi();

        $this->assertStok(50, $telur);
    }

    #[TestDox('S12 Pembatalan kedua pada nota yang sama tetap mengembalikan stok')]
    public function test_batal_validasi_kedua_tetap_mengembalikan_stok(): void
    {
        $telur     = $this->buatBarang('Telur Kiloan', '1412-00', stok: 50);
        $penjualan = $this->buatPenjualan($telur, qty: 10);

        foreach (range(1, 2) as $putaran) {
            $this->validasiPenjualan($penjualan);
            $this->batalValidasiPenjualan($penjualan);
            $this->selesaikanTransaksi();
        }

        $this->assertStok(50, $telur);
    }

    // ── Retur dan stok opname ───────────────────────────────────────────────

    #[TestDox('S13 Retur penjualan yang diterima menambah stok')]
    public function test_retur_menambah_stok(): void
    {
        $telur = $this->buatBarang('Telur Kiloan', '1412-00', stok: 50);
        $retur = $this->buatRetur($telur, qty: 5);

        Livewire::test(ListReturnPenjualans::class)
            ->callTableAction('validasi_static', $retur, ['status_return' => 'DITERIMA'])
            ->assertHasNoTableActionErrors();
        $this->selesaikanTransaksi();

        $this->assertSame('DITERIMA', $retur->refresh()->status_return);
        $this->assertStok(55, $telur);
    }

    #[TestDox('S14 Stok opname menyamakan stok sistem dengan stok fisik')]
    public function test_stok_opname_menyamakan_stok(): void
    {
        $telur  = $this->buatBarang('Telur Kiloan', '1412-00', stok: 50);
        $jagung = $this->buatBarang('Jagung', '1500-01', stok: 100);

        $halaman = Livewire::test(StockOpnamePage::class)->call('mulaiOpname');
        $indeks  = collect($halaman->get('details'))->search(fn ($d) => $d['barang_id'] === $telur->id);

        $halaman->set("details.{$indeks}.stok_aktual", '47')
            ->call('submitApproval')
            ->call('approve');
        $this->selesaikanTransaksi();

        $this->assertStok(47, $telur);
        $this->assertStok(100, $jagung);
    }

    // ── Data awal ───────────────────────────────────────────────────────────

    /** Buat barang yang terhubung ke akun persediaan, dengan stok awal di Jurnal Umum. */
    private function buatBarang(string $nama, string $kodeAkun, float $stok, string $kategori = 'Umum'): Barang
    {
        $induk = IndukAkun::firstOrCreate(['kode_induk_akun' => '1000'], ['nama_induk_akun' => 'Aset']);
        $anak  = AnakAkun::firstOrCreate(
            ['kode_anak_akun' => '1400'],
            ['id_induk_akun' => $induk->id, 'nama_anak_akun' => 'Persediaan'],
        );
        $akun = SubAnakAkun::create([
            'id_anak_akun'       => $anak->id,
            'kode_sub_anak_akun' => $kodeAkun,
            'nama_sub_anak_akun' => $nama,
        ]);

        $barang = Barang::create([
            'kode_barang'      => 'UJI-' . ++$this->nomorBarang,
            'nama_barang'      => $nama,
            'id_sub_anak_akun' => $akun->id,
            'id_kategori'      => Kategori::firstOrCreate(['nama_kategori' => $kategori])->id,
            'id_satuan'        => Satuan::firstOrCreate(['nama_satuan' => 'KG'])->id,
            'harga_beli'       => 20000,
            'harga_jual'       => 25000,
        ]);

        if ($stok > 0) {
            JurnalUmum::create([
                'tgl' => today(), 'jurnal' => 0, 'no_akun' => $kodeAkun, 'nama_akun' => $nama,
                'keterangan' => 'Stok awal', 'banyak' => $stok, 'harga' => 20000, 'map' => 'd',
            ]);
        }

        $this->assertStok($stok, $barang);

        return $barang;
    }

    private function buatPenjualan(Barang $barang, float $qty): Penjualan
    {
        $total     = $qty * 25000;
        $penjualan = Penjualan::create([
            'no_nota'           => 'INV-UJI-' . (Penjualan::count() + 1),
            'tanggal'           => now(),
            'nama_customer'     => 'Pelanggan Uji',
            'metode_pembayaran' => 'TUNAI',
            'total'             => $total,
            'bayar'             => $total,
            'bayar_tunai'       => $total,
            'user_id'           => auth()->id(),
        ]);
        $penjualan->details()->create([
            'barang_id' => $barang->id, 'nama_barang' => $barang->nama_barang, 'satuan' => 'KG',
            'qty' => $qty, 'harga_awal' => 25000, 'harga_jual' => 25000, 'potongan' => 0, 'subtotal' => $total,
        ]);

        return $penjualan;
    }

    private function buatPembelian(Barang $barang, float $qty, float $diskon = 0): Pembelian
    {
        $total     = $qty * 20000 - $diskon;
        $pembelian = Pembelian::create([
            'created_by' => auth()->id(), 'nomor_nota' => 'BELI-UJI-1', 'tanggal' => today(),
            'supplier_name' => 'Pemasok Uji', 'sub_total' => $total, 'grand_total' => $total,
            'status' => Pembelian::STATUS_DRAFT,
        ]);
        $pembelian->detailPembelians()->create([
            'barang_id' => $barang->id, 'nama_barang' => $barang->nama_barang, 'satuan' => 'KG',
            'qty' => $qty, 'harga_beli' => 20000, 'diskon' => $diskon, 'subtotal' => $total,
        ]);

        return $pembelian;
    }

    private function buatRetur(Barang $barang, float $qty): ReturnPenjualan
    {
        $retur = ReturnPenjualan::create([
            'no_nota' => 'RETUR-UJI-1', 'tanggal' => now(), 'nama_customer' => 'Pelanggan Uji',
            'is_member' => false, 'metode_pembayaran' => 'TUNAI', 'total' => $qty * 25000,
            'status_return' => 'PENDING', 'created_by' => auth()->id(),
        ]);
        $retur->details_return()->create([
            'id_barang' => $barang->id, 'nama_barang' => $barang->nama_barang, 'satuan' => 'KG',
            'qty' => $qty, 'harga_awal' => 25000, 'harga_jual' => 25000, 'potongan' => 0, 'subtotal' => $qty * 25000,
        ]);

        return $retur;
    }

    // ── Tombol yang ditekan pengguna ────────────────────────────────────────

    private function validasiPembelian(Pembelian $pembelian, string $status): void
    {
        Livewire::test(ViewPembelians::class, ['record' => $pembelian->getKey()])
            ->callAction('validasi_pembelian', ['status' => $status])
            ->assertHasNoActionErrors();

        $this->assertNotNull($pembelian->refresh()->validated_by);
    }

    private function validasiPenjualan(Penjualan $penjualan): Testable
    {
        return Livewire::test(ViewPenjualan::class, ['record' => $penjualan->getKey()])
            ->callAction('validasi_transaksi', ['status_transaksi' => 'LUNAS']);
    }

    private function batalValidasiPenjualan(Penjualan $penjualan): void
    {
        Livewire::test(ViewPenjualan::class, ['record' => $penjualan->getKey()])
            ->callAction('batal_validasi')
            ->assertNotified('Batal Validasi Berhasil');
    }

    /**
     * Selesaikan pemrosesan transaksi yang sudah divalidasi.
     *
     * Di aplikasi, langkah ini adalah memposting jurnal pembantu yang masih
     * draft di menu Akuntansi. Tanpa langkah ini stok tidak berubah.
     */
    private function selesaikanTransaksi(): void
    {
        $idPertama = JurnalPembantuHeader::draft()->selectRaw('MIN(id) as id')->groupBy('jurnal')->pluck('id');

        foreach ($idPertama as $id) {
            Livewire::test(ListJurnalPembantuHeaders::class)
                ->callTableAction('posting', JurnalPembantuHeader::find($id));
        }
    }

    private function assertStok(float $diharapkan, Barang $barang): void
    {
        $this->assertEqualsWithDelta(
            $diharapkan,
            Barang::find($barang->id)->stok_buku_besar,
            0.001,
            "Stok {$barang->nama_barang} tidak sesuai.",
        );
    }
}
