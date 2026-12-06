<?php

declare(strict_types=1);

namespace App\Http\Controllers\Concerns;

use App\Models\Reservation;
use Illuminate\Database\Eloquent\Builder;

/**
 * Menyiapkan data untuk section "Penilaian Tamu" (distribusi rating + komentar terbaru)
 * yang ditampilkan di dashboard superadmin, pimpinan, dan agent.
 *
 * Penilaian tamu kini berupa skor bintang tunggal (kolom `rating`, 1–5)
 * plus ulasan opsional — bukan lagi skala Likert per pertanyaan.
 */
trait BuildsRatingDashboard
{
    /**
     * Jenis data yang dipakai section penilaian, mengikuti filter "Jenis Data"
     * di dashboard: 'uji' (?data=uji) atau 'historis' (default).
     */
    private function ratingDataJenis(): string
    {
        return request()->query('data') === 'uji' ? 'uji' : 'historis';
    }

    /**
     * Reservasi yang sudah dinilai tamu (kolom rating terisi).
     *
     * @param  int|null  $agentId  null = seluruh agent, selain itu hanya reservasi milik agent tsb.
     * @param  string|null  $jenis  'uji' | 'historis' | null = ikut filter jenis data request.
     */
    private function ratedReservations(?int $agentId = null, ?string $jenis = null): Builder
    {
        $query = Reservation::query()->jenisData($jenis ?? $this->ratingDataJenis());

        if ($agentId !== null) {
            $query->where('agent_id', $agentId);
        }

        $query->whereNotNull('rating');

        return $query;
    }

    /**
     * Rata-rata skor bintang (1.00–5.00), sebagai stdClass tanpa cast model.
     *
     * toBase() sengaja dipakai: model Reservation meng-cast kolom rating ke integer,
     * sehingga AVG desimal (mis. 3.5) akan terpotong menjadi 3 bila lewat Eloquent.
     *
     * @param  int|null  $agentId  null = seluruh agent, selain itu hanya reservasi milik agent tsb.
     * @param  string|null  $jenis  'uji' | 'historis' | null = ikut filter jenis data request.
     * @return object|null
     */
    private function ratingAveragesFor(?int $agentId = null, ?string $jenis = null): ?object
    {
        return $this->ratedReservations($agentId, $jenis)
            ->toBase()
            ->selectRaw('AVG(rating) AS rata_rata')
            ->first();
    }

    /**
     * Jumlah reservasi per skor bintang 1–5, sebagai stdClass tanpa cast model.
     *
     * @param  int|null  $agentId  null = seluruh agent, selain itu hanya reservasi milik agent tsb.
     * @param  string|null  $jenis  'uji' | 'historis' | null = ikut filter jenis data request.
     * @return object|null
     */
    private function ratingAnswerCountsFor(?int $agentId = null, ?string $jenis = null): ?object
    {
        return $this->ratedReservations($agentId, $jenis)
            ->toBase()
            ->selectRaw(
                collect(Reservation::RATING_SCORES)
                    ->map(fn (int $score) => "SUM(CASE WHEN rating = {$score} THEN 1 ELSE 0 END) AS skor_{$score}")
                    ->implode(', ')
            )
            ->first();
    }

    /**
     * Data yang dibutuhkan view partial `partials.rating-dashboard`.
     *
     * Selalu diisi pada mode uji maupun historis: pada data historis rating
     * dan komentar masih kosong, sehingga partial menampilkan empty state.
     *
     * @param  int|null  $agentId  null = agregat semua agent, angka = hanya agent tersebut.
     * @param  string|null  $jenis  'uji' | 'historis' | null = ikut filter jenis data request.
     * @return array<string, mixed>
     */
    private function ratingDashboardData(?int $agentId = null, ?string $jenis = null): array
    {
        $jenis = $jenis ?? $this->ratingDataJenis();

        $commentQuery = Reservation::query()
            ->jenisData($jenis)
            ->whereNotNull('rating_comment')
            ->where('rating_comment', '!=', '');

        if ($agentId !== null) {
            $commentQuery->where('agent_id', $agentId);
        }

        // Semua komentar dengan ulasan ditampilkan, diurutkan dari komentar
        // terbaru (rated_at). Jumlah baris yang terlihat dibatasi oleh view
        // (±3 baris + scroll), bukan oleh limit query.
        $ratingComments = $commentQuery
            ->with('agent:id,name')
            ->latest('rated_at')
            ->get();

        $ratingAverages = $this->ratingAveragesFor($agentId, $jenis);
        $ratingAnswerCounts = $this->ratingAnswerCountsFor($agentId, $jenis);

        return [
            'ratingJenis' => $jenis,
            'ratingLabels' => Reservation::RATING_LABELS,
            'ratingScores' => Reservation::RATING_SCORES,
            'ratingAverages' => $ratingAverages,
            // Total reservasi yang sudah dinilai (bukan total jawaban skala).
            'ratingTotal' => $ratingAverages === null ? 0 : (int) collect(Reservation::RATING_SCORES)
                ->sum(fn (int $score) => (int) ($ratingAnswerCounts?->{"skor_{$score}"} ?? 0)),
            'ratingAnswerCounts' => $ratingAnswerCounts,
            'ratingComments' => $ratingComments,
        ];
    }
}
