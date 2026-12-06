{{-- Section "Penilaian Tamu": ringkasan skor + sebaran persentase per bintang + kotak komentar. --}}
{{-- Variabel dari controller: $ratingLabels, $ratingScores, $ratingAverages, $ratingTotal,
     $ratingAnswerCounts, $ratingComments, $ratingJenis --}}
{{-- Penilaian berupa skor bintang tunggal (1–5) + ulasan opsional, bukan skala per pertanyaan. --}}
{{-- Kartu kiri berisi ringkasan & sebaran (jumlah + persentase); kartu kanan berisi komentar terbaru.
     Donut chart sengaja tidak dipakai agar distribusi tidak tampil dua kali. --}}
{{-- $ratingJenis ('uji'|'historis') menentukan label badge & pesan empty state; defaultnya ikut ?data=uji pada URL. --}}
{{-- Opsional: $showAgentName (default true) — false untuk dashboard agent agar tidak menampilkan nama agent sendiri. --}}
@php
    $ratingLabels = collect($ratingLabels ?? []);
    // Urutan tampil baris sebaran: skor tertinggi (Sangat Baik) di atas,
    // turun ke skor terendah (Sangat Buruk) di bawah.
    $ratingScores = collect($ratingScores ?? [5, 4, 3, 2, 1])->sortDesc()->values();
    $ratingAnswerCounts = $ratingAnswerCounts ?? null;
    $ratingTotal = (int) ($ratingTotal ?? 0);
    $ratingComments = collect($ratingComments ?? []);
    $showAgentName = $showAgentName ?? true;

    // Jenis data yang sedang ditampilkan (ikut filter "Jenis Data" dashboard).
    $ratingJenis = $ratingJenis ?? (request()->query('data') === 'uji' ? 'uji' : 'historis');
    $isHistoricalData = $ratingJenis !== 'uji';
    $ratingDataLabel = $isHistoricalData ? 'Data Historis' : 'Data Uji';
    $ratingDataBadgeClass = $isHistoricalData
        ? 'bg-stone-100 text-stone-500'
        : 'bg-red-50 text-red-600';
@endphp

<div class="mt-6">
    <section class="rounded-[28px] border border-stone-200/80 bg-white p-4 shadow-[0_18px_45px_rgba(28,25,23,0.06)]">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <p class="text-xs font-bold uppercase tracking-[0.22em] text-red-600">Penilaian Tamu</p>
                <h2 class="mt-1.5 text-lg font-black text-stone-900">Ringkasan &amp; Ulasan Penilaian</h2>
            </div>
            <span class="rounded-full px-3 py-1 text-[11px] font-bold {{ $ratingDataBadgeClass }}">{{ $ratingDataLabel }}</span>
        </div>

        <div class="mt-3 grid gap-3 lg:grid-cols-2">
            {{-- Kartu kiri: skor keseluruhan + sebaran jumlah & persentase per bintang --}}
            <div class="flex flex-col rounded-2xl border border-stone-200 bg-stone-50/60 p-4">
                <div class="flex items-center justify-between">
                    <p class="text-[11px] font-bold uppercase tracking-[0.16em] text-stone-500">Ringkasan Penilaian</p>
                    <span class="text-[11px] text-stone-400">Skala 1 – 5</span>
                </div>

                @php
                    $overallAvg = (float) ($ratingAverages->rata_rata ?? 0);
                    $hasAnyRating = $ratingTotal > 0 && $overallAvg > 0;

                    // Palet senada dengan chart Superset (supersetColors) supaya satu irama warna.
                    $starPalette = [
                        5 => '#1FA8C9',
                        4 => '#454E7C',
                        3 => '#5AC189',
                        2 => '#FF7F44',
                        1 => '#E04355',
                    ];

                    $satisfiedCount = (int) (($ratingAnswerCounts?->skor_4 ?? 0) + ($ratingAnswerCounts?->skor_5 ?? 0));
                    $satisfiedPct = $ratingTotal > 0 ? ($satisfiedCount / $ratingTotal) * 100 : 0;
                @endphp

                @if (! $hasAnyRating)
                    <div class="flex flex-1 flex-col items-center justify-center px-4 py-8 text-center">
                        <div class="flex h-12 w-12 items-center justify-center rounded-full bg-stone-100 text-stone-400 text-lg font-bold">★</div>
                        <p class="mt-3 text-xs font-bold text-stone-600">Belum ada penilaian masuk.</p>
                        <p class="mt-1 text-[11px] text-stone-400">
                            @if ($isHistoricalData)
                                Data historis diimpor sebelum fitur penilaian, jadi belum ada rating yang tercatat.
                            @else
                                Diagram otomatis terisi begitu tamu menyelesaikan penilaian.
                            @endif
                        </p>
                    </div>
                @else
                    {{-- Skor keseluruhan --}}
                    <div class="mt-3 flex flex-col items-center rounded-2xl border border-stone-200 bg-white px-4 py-3.5 text-center">
                        <span class="text-3xl font-black leading-none text-stone-900">{{ number_format($overallAvg, 2) }}</span>
                        <div class="mt-2 flex items-center gap-0.5" aria-label="Rata-rata {{ number_format($overallAvg, 1) }} dari 5">
                            @for ($star = 1; $star <= 5; $star++)
                                <span class="text-sm leading-none" style="color: {{ $star <= (int) round($overallAvg) ? '#FCC700' : '#e7e5e4' }};">★</span>
                            @endfor
                        </div>
                        <span class="mt-1.5 text-[11px] font-bold text-stone-600">{{ number_format($ratingTotal) }} ulasan</span>
                    </div>

                    {{-- Jumlah reservasi yang dinilai + porsi skor memuaskan (4–5) --}}
                    <p class="mt-2.5 text-center text-[11px] leading-relaxed text-stone-400">
                        Dari {{ number_format($ratingTotal) }} reservasi yang telah dinilai
                        @if ($satisfiedCount > 0)
                            <span class="whitespace-nowrap">·</span>
                            <span class="font-bold text-stone-600">{{ number_format($satisfiedCount) }} ({{ number_format($satisfiedPct, 1) }}%)</span>
                            memberi 4–5 bintang
                        @endif
                    </p>

                    {{-- Sebaran jumlah + persentase per bintang (5 → 1) --}}
                    <div class="mt-3 flex-1 space-y-1.5">
                        @foreach ($ratingScores as $score)
                            @php
                                $count = (int) ($ratingAnswerCounts?->{"skor_{$score}"} ?? 0);
                                $pct = $ratingTotal > 0 ? ($count / $ratingTotal) * 100 : 0;
                                $color = $starPalette[$score] ?? '#dc2626';
                            @endphp
                            <div class="flex items-center gap-2">
                                <div class="flex w-16 shrink-0 items-center gap-0.5" aria-label="{{ $score }} bintang">
                                    @for ($star = 1; $star <= 5; $star++)
                                        <span class="text-[11px] leading-none" style="color: {{ $star <= $score ? $color : '#e7e5e4' }};">★</span>
                                    @endfor
                                </div>
                                <span class="w-20 shrink-0 truncate text-[11px] font-medium text-stone-700">{{ $ratingLabels[$score] ?? '-' }}</span>
                                <div class="h-1.5 flex-1 overflow-hidden rounded-full bg-stone-200">
                                    <div class="h-full rounded-full transition-all duration-500" style="width: {{ number_format($pct, 2) }}%; background-color: {{ $color }};"></div>
                                </div>
                                <span class="w-7 shrink-0 text-right text-[11px] font-bold text-stone-900">{{ number_format($count) }}</span>
                                <span class="w-14 shrink-0 text-right text-[11px] font-medium text-stone-400">({{ number_format($pct, 1) }}%)</span>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>

            {{-- Kartu kanan: komentar/ulasan tamu terbaru --}}
            <div class="flex flex-col rounded-2xl border border-stone-200 bg-stone-50/60 p-4">
                <div class="flex items-center justify-between">
                    <p class="text-[11px] font-bold uppercase tracking-[0.16em] text-stone-500">Komentar Terbaru</p>
                    @if ($ratingComments->count() > 0)
                        <span class="text-[11px] text-stone-400">{{ number_format($ratingComments->count()) }} komentar</span>
                    @endif
                </div>

                <div class="mt-3 flex min-h-0 flex-1 flex-col">
                    @if ($ratingComments->isNotEmpty())
                        {{-- Tinggi dibatasi ±3 baris komentar; sisanya lewat scroll vertical. --}}
                        <div class="max-h-[300px] flex-1 space-y-1.5 overflow-y-auto pr-1">
                            @foreach ($ratingComments as $ratingComment)
                                <article class="rounded-xl border border-stone-200 bg-white p-2.5">
                                    <div class="flex items-center justify-between gap-2">
                                        <div class="flex items-center gap-0.5" aria-label="Skor {{ (int) $ratingComment->rating }} dari 5">
                                            @for ($star = 1; $star <= 5; $star++)
                                                <span class="text-xs" style="color: {{ $star <= (int) $ratingComment->rating ? '#FCC700' : '#e7e5e4' }};">★</span>
                                            @endfor
                                            @if ($ratingComment->rating !== null)
                                                <span class="ml-1 text-[11px] font-bold text-stone-700">
                                                    {{ $ratingLabels[(int) $ratingComment->rating] ?? '-' }}
                                                </span>
                                            @endif
                                        </div>
                                        <span class="shrink-0 text-[11px] font-medium text-stone-400">{{ optional($ratingComment->rated_at)->format('d M Y, H:i') ?? '-' }}</span>
                                    </div>

                                    <p class="mt-1.5 text-xs leading-relaxed text-stone-700">"{{ $ratingComment->rating_comment }}"</p>

                                    <div class="mt-2 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[11px] text-stone-500">
                                        <span class="font-bold text-stone-700">{{ $ratingComment->nama_lengkap }}</span>
                                        @if ($showAgentName)
                                            <span>{{ $ratingComment->agent->name ?? 'Tanpa Agent' }}</span>
                                        @endif
                                        <span class="font-medium tracking-wide">{{ $ratingComment->kode_reservasi }}</span>
                                    </div>
                                </article>
                            @endforeach
                        </div>
                    @else
                        <div class="flex flex-1 flex-col items-center justify-center rounded-2xl border border-dashed border-stone-200 bg-white/60 px-4 py-8 text-center">
                            <p class="text-xs font-bold text-stone-500">Belum ada komentar masuk.</p>
                            <p class="mt-0.5 text-[11px] text-stone-400">
                                @if ($isHistoricalData)
                                    Data historis belum memiliki komentar dari tamu.
                                @else
                                    Komentar tamu tampil otomatis di kotak ini.
                                @endif
                            </p>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </section>
</div>
