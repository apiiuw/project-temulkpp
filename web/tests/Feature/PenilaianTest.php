<?php

use App\Models\Agent;
use App\Models\Reservation;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makePenilaianReservation(array $overrides = []): Reservation
{
    return Reservation::create(array_merge([
        'nama_lengkap' => 'Rafi Rizqallah Andila',
        'jabatan' => 'Staf Pengadaan',
        'asal_pt' => 'PT Millenio Amerta Data',
        'jenis_layanan' => 'Konsultasi SPSE / Pengadaan Elektronik',
        'detail_keperluan' => 'Diskusi terkait pengadaan barang',
        'tanggal_jam' => '2026-04-13 08:00:00',
        'kode_reservasi' => 'RES-20260413-AAAA',
        'status' => 'completed',
        'waktu_selesai_tatap_muka' => '2026-04-13 08:40:00',
    ], $overrides));
}

/**
 * Payload penilaian bintang tunggal (skor 1–5).
 */
function validRatingPayload(array $overrides = []): array
{
    return array_merge([
        'rating' => 5,
    ], $overrides);
}

test('rating page can be opened without login', function () {
    $response = $this->get(route('penilaian'));

    $response->assertOk();
    $response->assertSee('Kode Reservasi');
    $response->assertSee('Ketentuan Penilaian');
});

test('valid reservation code redirects to its rating page', function () {
    $reservation = makePenilaianReservation();

    $response = $this->get(route('penilaian', [
        'kode_reservasi' => $reservation->kode_reservasi,
    ]));

    $response->assertRedirect(route('penilaian.show', [
        'kodeReservasi' => $reservation->kode_reservasi,
    ]));
});

test('unknown reservation code redirects back with an error', function () {
    $response = $this->get(route('penilaian', [
        'kode_reservasi' => 'RES-20260413-ZZZZ',
    ]));

    // Kode yang diketik diarahkan dulu ke halaman penilaian yang bisa dibagikan.
    $response->assertRedirect(route('penilaian.show', [
        'kodeReservasi' => 'RES-20260413-ZZZZ',
    ]));

    // Kode yang tidak dikenal kembali ke form penilaian dengan error.
    $followUp = $this->get(route('penilaian.show', [
        'kodeReservasi' => 'RES-20260413-ZZZZ',
    ]));

    $followUp->assertRedirect(route('penilaian'));
    $followUp->assertSessionHasErrors('kode_reservasi');
});

test('rating page shows guest and agent details', function () {
    $agent = Agent::create([
        'name' => 'Agent 7',
        'email' => 'agent.rating.test@temulkpp.com',
        'password' => 'password',
        'is_active' => true,
    ]);

    $reservation = makePenilaianReservation([
        'agent_id' => $agent->id,
        'asal_pt' => 'PT Bangun Negeri Sentosa',
    ]);

    $response = $this->get(route('penilaian.show', $reservation->kode_reservasi));

    $response->assertOk();
    $response->assertSee($reservation->kode_reservasi);
    $response->assertSee($reservation->nama_lengkap);
    $response->assertSee($reservation->jabatan);
    $response->assertSee('PT Bangun Negeri Sentosa');
    $response->assertSee('Agent 7');
    $response->assertSee($reservation->jenis_layanan);
});

test('rating form shows the star score picker with labels', function () {
    Carbon::setTestNow('2026-04-13 15:30:00');

    $reservation = makePenilaianReservation();

    $response = $this->get(route('penilaian.show', $reservation->kode_reservasi));

    $response->assertOk();
    $response->assertSee('Kirim Penilaian');

    // Satu input bintang bernama "rating" dengan 5 pilihan skor.
    $response->assertSee('name="rating"', false);

    for ($score = 1; $score <= 5; $score++) {
        $response->assertSee('value="' . $score . '"', false);
    }

    // Label skor 1–5 tampil di form.
    foreach (Reservation::RATING_LABELS as $label) {
        $response->assertSee($label);
    }

    Carbon::setTestNow();
});

test('rating form is hidden when the service is not completed yet', function () {
    Carbon::setTestNow('2026-04-13 09:00:00');

    $reservation = makePenilaianReservation([
        'status' => 'pending',
        'waktu_selesai_tatap_muka' => null,
    ]);

    $response = $this->get(route('penilaian.show', $reservation->kode_reservasi));

    $response->assertOk();
    $response->assertSee('hanya tersedia setelah sesi tatap muka');
    $response->assertDontSee('Kirim Penilaian');

    Carbon::setTestNow();
});

test('rating form is shown when the service is completed on the same day', function () {
    Carbon::setTestNow('2026-04-13 15:30:00');

    $reservation = makePenilaianReservation();

    $response = $this->get(route('penilaian.show', $reservation->kode_reservasi));

    $response->assertOk();
    $response->assertSee('Beri Penilaian');
    $response->assertSee('Kirim Penilaian');

    Carbon::setTestNow();
});

test('the star rating is stored on the reservation', function () {
    Carbon::setTestNow('2026-04-13 16:00:00');

    $reservation = makePenilaianReservation();

    $response = $this->post(route('penilaian.store', $reservation->kode_reservasi), [
        ...validRatingPayload(),
        'rating_comment' => 'Pelayanan sangat membantu.',
    ]);

    $response->assertRedirect(route('penilaian.show', $reservation->kode_reservasi));
    $response->assertSessionHas('rating_success');

    $this->assertDatabaseHas('reservations', [
        'kode_reservasi' => $reservation->kode_reservasi,
        'rating' => 5,
        'rating_comment' => 'Pelayanan sangat membantu.',
    ]);

    $refreshed = $reservation->refresh();

    expect($refreshed->rated_at)->not->toBeNull();
    expect($refreshed->has_complete_rating)->toBeTrue();
    expect($refreshed->average_rating)->toEqualWithDelta(5.0, 0.01);

    Carbon::setTestNow();
});

test('rating score is required', function () {
    Carbon::setTestNow('2026-04-13 16:00:00');

    $reservation = makePenilaianReservation();

    $response = $this->from(route('penilaian.show', $reservation->kode_reservasi))
        ->post(route('penilaian.store', $reservation->kode_reservasi), [
            'rating_comment' => 'Tanpa nilai.',
        ]);

    $response->assertSessionHasErrors('rating');

    expect($reservation->refresh()->has_complete_rating)->toBeFalse();
    expect($reservation->refresh()->rated_at)->toBeNull();

    Carbon::setTestNow();
});

test('rating score must be between one and five', function () {
    Carbon::setTestNow('2026-04-13 16:00:00');

    $reservation = makePenilaianReservation();

    $response = $this->post(route('penilaian.store', $reservation->kode_reservasi), [
        ...validRatingPayload(['rating' => 9]),
    ]);

    $response->assertSessionHasErrors('rating');

    expect($reservation->refresh()->has_complete_rating)->toBeFalse();
    expect($reservation->refresh()->rating)->toBeNull();

    Carbon::setTestNow();
});

test('rating comment is optional', function () {
    Carbon::setTestNow('2026-04-13 16:00:00');

    $reservation = makePenilaianReservation();

    $response = $this->post(route('penilaian.store', $reservation->kode_reservasi), validRatingPayload());

    $response->assertSessionHasNoErrors();

    $this->assertDatabaseHas('reservations', [
        'kode_reservasi' => $reservation->kode_reservasi,
        'rating' => 5,
        'rating_comment' => null,
    ]);

    Carbon::setTestNow();
});

test('rating cannot be submitted on a different day than the service finished', function () {
    Carbon::setTestNow('2026-04-14 09:00:00');

    $reservation = makePenilaianReservation([
        'waktu_selesai_tatap_muka' => '2026-04-13 08:40:00',
    ]);

    $response = $this->post(route('penilaian.store', $reservation->kode_reservasi), validRatingPayload());

    $response->assertRedirect(route('penilaian.show', $reservation->kode_reservasi));
    $response->assertSessionHasErrors('rating');

    expect($reservation->refresh()->has_complete_rating)->toBeFalse();
    expect($reservation->refresh()->rated_at)->toBeNull();

    Carbon::setTestNow();
});

test('already rated reservation cannot be rated again', function () {
    Carbon::setTestNow('2026-04-13 16:00:00');

    $reservation = makePenilaianReservation([
        'rating' => 3,
        'rating_comment' => 'Penilaian pertama.',
        'rated_at' => '2026-04-13 12:00:00',
    ]);

    $page = $this->get(route('penilaian.show', $reservation->kode_reservasi));

    $page->assertOk();
    $page->assertSee('sudah Anda berikan sebelumnya');
    $page->assertDontSee('Kirim Penilaian');

    $response = $this->post(route('penilaian.store', $reservation->kode_reservasi), [
        ...validRatingPayload(['rating' => 1]),
        'rating_comment' => 'Penilaian kedua.',
    ]);

    $response->assertSessionHasErrors('rating');

    $this->assertDatabaseHas('reservations', [
        'kode_reservasi' => $reservation->kode_reservasi,
        'rating' => 3,
        'rating_comment' => 'Penilaian pertama.',
    ]);

    Carbon::setTestNow();
});

test('rating a service without a recorded finish time is not allowed', function () {
    Carbon::setTestNow('2026-04-13 09:00:00');

    $reservation = makePenilaianReservation([
        'status' => 'completed',
        'waktu_selesai_tatap_muka' => null,
        'tanggal_jam' => '2026-04-10 08:00:00',
    ]);

    $response = $this->post(route('penilaian.store', $reservation->kode_reservasi), validRatingPayload());

    $response->assertSessionHasErrors('rating');

    expect($reservation->refresh()->has_complete_rating)->toBeFalse();

    Carbon::setTestNow();
});

test('submitting a rating does not change the reservation status', function () {
    Carbon::setTestNow('2026-04-13 16:00:00');

    $reservation = makePenilaianReservation();

    $this->post(route('penilaian.store', $reservation->kode_reservasi), validRatingPayload());

    $this->assertDatabaseHas('reservations', [
        'kode_reservasi' => $reservation->kode_reservasi,
        'status' => 'completed',
    ]);

    Carbon::setTestNow();
});
