<?php

declare(strict_types=1);

use App\Models\Agent;
use App\Models\Pimpinan;
use App\Models\Reservation;
use App\Models\Superadmin;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('rating dashboard renders star breakdown, percentages, and comments', function () {
    $pimpinan = Pimpinan::create([
        'name' => 'Pimpinan Rating',
        'email' => 'pimpinan.rating@temulkpp.com',
        'password' => 'Pimpinan@12345',
        'is_active' => true,
    ]);

    $this->actingAs($pimpinan, 'pimpinan');

    $agent = Agent::create([
        'name' => 'Agent Rating',
        'email' => 'agent.rating.smoke@temulkpp.com',
        'password' => 'Agent@12345',
        'is_active' => true,
    ]);

    foreach ([5, 5, 4, 4, 3] as $index => $score) {
        Reservation::create([
            'nama_lengkap' => 'Tamu Rating ' . $index,
            'jabatan' => 'Staf Pengadaan',
            'asal_pt' => 'PT Uji Coba',
            'jenis_layanan' => 'Konsultasi SPSE / Pengadaan Elektronik',
            'detail_keperluan' => 'Uji tampilan dashboard penilaian',
            'tanggal_jam' => '2026-11-05 09:00:00',
            'kode_reservasi' => 'RES-20261105-SM0' . $index,
            'status' => 'completed',
            'source' => 'data-uji',
            'agent_id' => $agent->id,
            'rating' => $score,
            'rating_comment' => $index === 0 ? 'Pelayanan sangat membantu.' : null,
            'rated_at' => '2026-11-05 10:00:00',
        ]);
    }

    $response = $this->get(route('pimpinan.dashboard', ['data' => 'uji']));

    $response->assertOk();
    $response->assertSee('Ringkasan Penilaian');
    $response->assertSee('4.20'); // rata-rata (5+5+4+4+3)/5
    $response->assertSee('5 ulasan');
    $response->assertSee('Dari 5 reservasi yang telah dinilai');
    $response->assertSee('40.0%'); // 2 dari 5 skor untuk bintang 4 dan 5
    $response->assertSee('80.0%'); // porsi skor memuaskan (4–5 bintang)
    $response->assertSee('Sangat Baik');
    $response->assertSee('Sangat Buruk');
    // Urutan baris sebaran: dari Sangat Baik (atas) ke Sangat Buruk (bawah).
    $response->assertSeeInOrder(['Sangat Baik', 'Cukup', 'Sangat Buruk']);
    $response->assertSee('Pelayanan sangat membantu.');
});

test('rating dashboard orders comments from newest to oldest and keeps them scrollable', function () {
    $pimpinan = Pimpinan::create([
        'name' => 'Pimpinan Urut Komentar',
        'email' => 'pimpinan.urut@temulkpp.com',
        'password' => 'Pimpinan@12345',
        'is_active' => true,
    ]);

    $this->actingAs($pimpinan, 'pimpinan');

    $agent = Agent::create([
        'name' => 'Agent Urut Komentar',
        'email' => 'agent.urut@temulkpp.com',
        'password' => 'Agent@12345',
        'is_active' => true,
    ]);

    // rated_at sengaja tidak mengikuti urutan skor (skor 1 paling baru)
    // supaya urutan tampilan terbukti mengikuti waktu penilaian.
    $comments = [
        ['score' => 3, 'text' => 'Komentar skor tiga.', 'rated_at' => '2026-11-05 10:00:00'],
        ['score' => 5, 'text' => 'Komentar skor lima.', 'rated_at' => '2026-11-05 08:00:00'],
        ['score' => 1, 'text' => 'Komentar skor satu.', 'rated_at' => '2026-11-05 11:00:00'],
        ['score' => 4, 'text' => 'Komentar skor empat.', 'rated_at' => '2026-11-05 09:00:00'],
    ];

    foreach ($comments as $index => $row) {
        Reservation::create([
            'nama_lengkap' => 'Tamu Urut ' . $index,
            'jabatan' => 'Staf Pengadaan',
            'asal_pt' => 'PT Uji Coba',
            'jenis_layanan' => 'Konsultasi SPSE / Pengadaan Elektronik',
            'detail_keperluan' => 'Uji urutan komentar dashboard penilaian',
            'tanggal_jam' => '2026-11-05 09:00:00',
            'kode_reservasi' => 'RES-20261105-OR0' . $index,
            'status' => 'completed',
            'source' => 'data-uji',
            'agent_id' => $agent->id,
            'rating' => $row['score'],
            'rating_comment' => $row['text'],
            'rated_at' => $row['rated_at'],
        ]);
    }

    $this->get(route('pimpinan.dashboard', ['data' => 'uji']))
        ->assertOk()
        // Semua komentar tampil, urut dari yang paling baru dinilai
        // (11:00 → 10:00 → 09:00 → 08:00), dan daftarnya tetap scrollable
        // karena tinggi kartu dibatasi ±3 baris.
        ->assertSeeInOrder(['Komentar skor satu.', 'Komentar skor tiga.', 'Komentar skor empat.', 'Komentar skor lima.'])
        ->assertSee('overflow-y-auto', false);
});

test('rating dashboard keeps 2-card empty state on historical data', function () {
    $pimpinan = Pimpinan::create([
        'name' => 'Pimpinan Kosong',
        'email' => 'pimpinan.kosong@temulkpp.com',
        'password' => 'Pimpinan@12345',
        'is_active' => true,
    ]);

    $this->actingAs($pimpinan, 'pimpinan');

    $response = $this->get(route('pimpinan.dashboard'));

    $response->assertOk();
    $response->assertSee('Belum ada penilaian masuk.');
});

test('superadmin dashboard and agent performance page render with ratings', function () {
    $superadmin = Superadmin::create([
        'name' => 'Superadmin Rating',
        'email' => 'superadmin.rating@temulkpp.com',
        'password' => 'Superadmin@12345',
        'is_active' => true,
    ]);

    $this->actingAs($superadmin, 'superadmin');

    $agent = Agent::create([
        'name' => 'Agent Performa',
        'email' => 'agent.performa@temulkpp.com',
        'password' => 'Agent@12345',
        'is_active' => true,
    ]);

    Reservation::create([
        'nama_lengkap' => 'Tamu Superadmin',
        'jabatan' => 'Staf Pengadaan',
        'asal_pt' => 'PT Uji Coba',
        'jenis_layanan' => 'Konsultasi SPSE / Pengadaan Elektronik',
        'detail_keperluan' => 'Uji tampilan dashboard penilaian',
        'tanggal_jam' => '2026-11-05 09:00:00',
        'kode_reservasi' => 'RES-20261105-SA01',
        'status' => 'completed',
        'source' => 'data-uji',
        'agent_id' => $agent->id,
        'rating' => 4,
        'rated_at' => '2026-11-05 10:00:00',
    ]);

    $this->get(route('superadmin.dashboard', ['data' => 'uji']))
        ->assertOk()
        ->assertSee('Ringkasan Penilaian')
        ->assertSee('4.00');

    $this->get(route('superadmin.performa-agent', ['data' => 'uji']))
        ->assertOk()
        ->assertSee('Agent Performa');
});
