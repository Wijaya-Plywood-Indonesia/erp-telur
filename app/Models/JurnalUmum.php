<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class JurnalUmum extends Model
{
    // Inisiasi table 
    protected $guarded = [];

    protected $fillable = [
        'tgl',
        'jurnal',
        'no_akun',
        'nama_akun',
        'map',  
        'nama',
        'banyak',
        'harga',
        'keterangan',
    ];

    // Database Casting
    protected $casts = [
        'tgl' => 'date',
        'jurnal' => 'integer',
        'no_akun' => 'string',
        'banyak' => 'decimal:4',
        'harga' => 'decimal:2',
    ];

    /**
     * Tentukan banyak & harga untuk satu baris jurnal dari total ASLI.
     * qty x harga(2 desimal) dipakai hanya jika hasilnya persis sama dengan total;
     * jika tidak, simpan banyak=1 dan harga=total asli agar jurnal tetap balance.
     *
     * @return array{0: float, 1: float} [banyak, harga]
     */
    public static function hitungBanyakHarga(float $totalBanyak, float $totalJumlah): array
    {
        $totalJumlah = round($totalJumlah, 2);

        if ($totalBanyak <= 0) {
            return [1.0, $totalJumlah];
        }

        $harga = round($totalJumlah / $totalBanyak, 2);

        if (abs(round($totalBanyak * $harga, 2) - $totalJumlah) < 0.005) {
            return [round($totalBanyak, 4), $harga];
        }

        return [1.0, $totalJumlah];
    }

    /**
     * Nilai satu baris jurnal (sama dengan aturan hitungTotal di halaman Jurnal Umum).
     */
    public function nilaiBaris(): float
    {
        $banyak = (float) $this->banyak;
        $harga  = (float) $this->harga;

        return $banyak > 0 ? round($banyak * $harga, 2) : round($harga, 2);
    }

    /**
     * Pastikan debit = kredit untuk satu nomor jurnal. Lempar exception jika tidak.
     * Panggil di dalam DB::transaction supaya posting otomatis dibatalkan.
     */
    public static function pastikanSeimbang(int|string $nomorJurnal): void
    {
        $selisih = 0.0;

        foreach (static::where('jurnal', $nomorJurnal)->get() as $row) {
            $selisih += in_array(strtolower((string) $row->map), ['d', 'debit'], true)
                ? $row->nilaiBaris()
                : -$row->nilaiBaris();
        }

        if (abs($selisih) >= 0.005) {
            throw new \RuntimeException(
                "Jurnal No. {$nomorJurnal} tidak seimbang (selisih Rp " . number_format($selisih, 2, ',', '.') . "). Posting dibatalkan."
            );
        }
    }

    // RelationShip
    public function subAkun()
    {
        return $this->belongsTo(
            SubAnakAkun::class,
            'no_akun',
            'kode_sub_anak_akun'
        );
    }
    public function anakAkun()
    {
        return $this->subAkun?->anakAkun();
    }

    public function indukAkun()
    {
        return $this->subAkun?->indukAkun();
    }

    // Perhitungan Debit dan Kredit
    public function getDebitAttribute()
    {
        return in_array(strtolower($this->map), ['d', 'debit'])
            ? $this->nilai
            : 0;
    }

    public function getKreditAttribute()
    {
        return in_array(strtolower($this->map), ['k', 'kredit'])
            ? $this->nilai
            : 0;
    }
}
