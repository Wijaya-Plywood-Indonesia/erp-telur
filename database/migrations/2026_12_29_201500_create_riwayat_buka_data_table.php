<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('riwayat_buka_data', function (Blueprint $table) {
            $table->id();

            // Siapa. Nama disalin agar tetap terbaca bila akun diganti nama atau dihapus.
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('nama_pengguna');

            // Data apa
            $table->string('aksi', 30);
            $table->string('jenis_data', 30);
            $table->unsignedBigInteger('data_id');
            $table->string('nomor_data')->nullable();
            $table->date('tanggal_data')->nullable();
            $table->string('bagian')->nullable();

            // Validator dihapus dari data asal saat validasi dibatalkan, jadi disimpan di sini.
            $table->string('validator_sebelumnya')->nullable();

            // Kapan
            $table->timestamp('created_at')->useCurrent()->index();

            $table->index(['jenis_data', 'data_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('riwayat_buka_data');
    }
};
