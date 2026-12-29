<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use LogicException;

/**
 * Riwayat pembukaan kembali data yang sudah terkunci atau tervalidasi.
 * Hanya bisa ditambah; baris yang sudah tersimpan tidak bisa diubah atau dihapus.
 */
class RiwayatBukaData extends Model
{
    public const UPDATED_AT = null;

    public const AKSI_BUKA = 'buka_data';
    public const AKSI_BATAL_VALIDASI = 'batal_validasi';

    public const LABEL_AKSI = [
        self::AKSI_BUKA           => 'Buka Data',
        self::AKSI_BATAL_VALIDASI => 'Batal Validasi',
    ];

    public const LABEL_JENIS = [
        'produksi_telur' => 'Produksi Telur',
        'produksi_pakan' => 'Produksi Pakan',
        'penjualan'      => 'Penjualan',
        'pembelian'      => 'Pembelian',
        'retur'          => 'Retur Penjualan',
        'surat_jalan'    => 'Surat Jalan',
    ];

    protected $table = 'riwayat_buka_data';

    protected $fillable = [
        'user_id',
        'nama_pengguna',
        'aksi',
        'jenis_data',
        'data_id',
        'nomor_data',
        'tanggal_data',
        'bagian',
        'validator_sebelumnya',
    ];

    protected $casts = [
        'tanggal_data' => 'date',
        'created_at'   => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Riwayat buka data tidak boleh diubah.'));
        static::deleting(fn () => throw new LogicException('Riwayat buka data tidak boleh dihapus.'));
    }

    /**
     * Catat pembukaan data oleh pengguna yang sedang login.
     *
     * Panggil di dalam transaksi database yang sama dan SEBELUM kolom validator
     * dikosongkan, supaya validator sebelumnya ikut tercatat dan riwayat tidak
     * tersimpan bila pembukaan datanya gagal.
     */
    public static function catat(Model $data, string $aksi, ?string $bagian = null): self
    {
        [$jenis, $nomor, $tanggal, $validator] = match (true) {
            $data instanceof ProduksiTelur   => ['produksi_telur', null, $data->tanggal, $data->validated_by],
            $data instanceof ProduksiPakan   => ['produksi_pakan', null, $data->tanggal_produksi, $data->validated_by],
            $data instanceof Penjualan       => ['penjualan', $data->no_nota, $data->tanggal, self::namaUser($data->validated_by)],
            $data instanceof Pembelian       => ['pembelian', $data->nomor_nota, $data->tanggal, self::namaUser($data->validated_by)],
            $data instanceof ReturnPenjualan => ['retur', $data->no_nota, $data->tanggal, self::namaUser($data->validate_by)],
            $data instanceof SuratJalan      => ['surat_jalan', $data->no_surat_jalan, $data->tanggal_kirim, self::namaUser($data->validated_by)],
            default => throw new InvalidArgumentException('Jenis data tidak dikenal: ' . $data::class),
        };

        $pengguna = Auth::user();

        return self::create([
            'user_id'              => $pengguna?->id,
            'nama_pengguna'        => $pengguna?->name ?? 'Sistem',
            'aksi'                 => $aksi,
            'jenis_data'           => $jenis,
            'data_id'              => $data->getKey(),
            'nomor_data'           => $nomor,
            'tanggal_data'         => $tanggal,
            'bagian'               => $bagian,
            'validator_sebelumnya' => $validator,
        ]);
    }

    private static function namaUser(int|string|null $id): ?string
    {
        return $id ? User::whereKey($id)->value('name') : null;
    }
}
