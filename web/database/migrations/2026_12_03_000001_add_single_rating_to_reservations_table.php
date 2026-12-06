<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const LEGACY_RATING_COLUMNS = [
        'rating_kemudahan',
        'rating_efisiensi',
        'rating_sikap',
        'rating_kejelasan',
        'rating_kepuasan',
    ];

    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->unsignedTinyInteger('rating')->nullable()->after('catatan_tatap_muka');
        });

        // Backfill: skor bintang tunggal = rata-rata kelima kolom skala lama,
        // dibulatkan ke integer terdekat (1–5). Baris yang skalanya tidak
        // lengkap (ada kolom null) dibiarkan null supaya tidak mengarang penilaian.
        $legacyColumnCount = count(self::LEGACY_RATING_COLUMNS);
        $legacyColumnSum = implode(' + ', self::LEGACY_RATING_COLUMNS);
        $legacyColumnsComplete = implode(' AND ', array_map(
            fn (string $column) => "{$column} IS NOT NULL",
            self::LEGACY_RATING_COLUMNS,
        ));

        DB::statement(
            "UPDATE reservations
             SET rating = ROUND((({$legacyColumnSum}) * 1.0 / {$legacyColumnCount}))
             WHERE {$legacyColumnsComplete}"
        );

        Schema::table('reservations', function (Blueprint $table) {
            $table->dropColumn(self::LEGACY_RATING_COLUMNS);
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            foreach (self::LEGACY_RATING_COLUMNS as $column) {
                $table->unsignedTinyInteger($column)->nullable()->after('catatan_tatap_muka');
            }
        });

        // Kembalikan skor lama: kelima kolom diisi dari rating tunggal karena
        // skala per pertanyaan tidak bisa direkonstruksi dari satu angka saja.
        $updateSql = implode(', ', array_map(
            fn (string $column) => "{$column} = rating",
            self::LEGACY_RATING_COLUMNS,
        ));

        DB::statement("UPDATE reservations SET {$updateSql} WHERE rating IS NOT NULL");

        Schema::table('reservations', function (Blueprint $table) {
            $table->dropColumn('rating');
        });
    }
};
