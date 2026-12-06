# Chart Penilaian Tamu di Superset

Status: **sudah terpasang** (dibuat lewat Superset API, 23 Okt 2026).
Semuanya chart Superset biasa, jadi bebas diedit di UI Superset.

## Yang sudah ada

| Objek | Id | Keterangan |
|---|---|---|
| Dataset `rating_rata_rata` | 5 | Virtual (SQL), database MySQL, schema `temulkpp` |
| Dataset `rating_skor` | 6 | Virtual (SQL), database MySQL, schema `temulkpp` |
| Chart "Distribusi Rata-rata Penilaian" | 36 | Pie/Donut, dimension `skor_rata_rata`, metric `COUNT(*)` |
| Chart "Sebaran Skala Penilaian (1-5)" | 37 | Pie/Donut, dimension `skor`, metric `COUNT(*)` |
| Row `ROW-RATING` | – | Berisi kedua chart, width 6 + 6, height 30, di akhir grid |

Dashboard: `Dashboard Superadmin Overview` (id 3,
uuid `da1f9b3b-8911-4eb7-a7eb-9df03b41bb1c`).

Backup layout sebelum diubah:
`%TEMP%\opencode\superadmin_position_backup.json` dan
`superadmin_meta_backup.json`.

## SQL yang dipakai

Dataset virtual dipilih karena dataset `reservations` (id 1) masih memakai
metadata lama — kolom rating tidak muncul di daftar kolomnya.

> **PENTING (Des 2026):** kolom `rating_kemudahan` … `rating_kepuasan` sudah
> di-drop oleh migrasi `2026_12_03_000001_add_single_rating_to_reservations_table`
> dan diganti satu kolom `rating` (bintang 1–5). **Kedua dataset virtual di
> Superset wajib di-update SQL-nya** (Datasets → Edit → SQL → Save), kalau tidak
> chart penilaian akan error "Unknown column".

**`rating_rata_rata`** — satu baris per reservasi yang sudah dinilai:

```sql
SELECT
    id                  AS id,
    kode_reservasi      AS kode_reservasi,
    tahun               AS tahun,
    agent_id            AS agent_id,
    rated_at            AS rated_at,
    rating              AS skor_rata_rata
FROM reservations
WHERE rating IS NOT NULL
```

`skor_rata_rata` sudah integer (`1`–`5`), jadi label potongan chart tetap
tampil bersih tanpa `CAST`.

**`rating_skor`** — satu baris per reservasi yang sudah dinilai:

```sql
SELECT
    tahun          AS tahun,
    kode_reservasi AS kode_reservasi,
    rating         AS skor
FROM reservations
WHERE rating IS NOT NULL
```

Kolom `pertanyaan` (rata-rata per pertanyaan Likert) tidak ada lagi karena
skalanya kini satu skor bintang per reservasi. Dua chart utama memakai `skor`.

## Filter Tahun

Native filter **Tahun** diarahkan ke `dataset 1: tahun`. Karena native filter
Superset menyaring semua chart di dashboard yang memiliki kolom bernama sama,
dan **kedua dataset virtual di atas memuat `tahun`**, chart baru ikut
tersaring otomatis tanpa konfigurasi tambahan.

## Filter Triwulan

Native filter **Triwulan** (`Triwulan I`–`Triwulan IV`) dibuat oleh
`apache/add_triwulan_filter.py` dengan pola yang sama seperti filter **Tahun**:
`filter_select`, `controlValues` identik, tanpa default, dan target dataset
mengikuti target Tahun di dashboard tsb (dashboard 2 & 3 → dataset 1;
dashboard 4 → dataset 1 + 4; dashboard 5 → dataset 5).

Kolomnya `triwulan` = `CASE QUARTER(tanggal_jam)` dihitung di SQL dataset
(calculated column di dataset 1, ditambahkan ke SQL dataset 4 & 5):

| Label | Rentang |
|---|---|
| Triwulan I | Januari – Maret |
| Triwulan II | April – Juni |
| Triwulan III | Juli – September |
| Triwulan IV | Oktober – Desember |

Filter **Tahun** dan **Triwulan** digabung Superset dengan AND, jadi
**Tahun 2024 + Triwulan I = Januari–Maret 2024**. Tanpa pilihan tahun,
Triwulan I berarti Januari–Maret di seluruh tahun. Baris dengan
`tanggal_jam IS NULL` tidak ikut ketika salah satu triwulan dipilih.

## Mengedit

Buka Superset (`http://localhost:8088`, `admin`/`admin`) → **Charts** → pilih
chart → ubah di Explore → Save. Untuk mengubah SQL dataset: **Datasets** →
pilih dataset → **Edit** → ubah SQL → **Save**. Karena semuanya chart Superset
asli, tidak ada perubahan kode Laravel yang diperlukan — halaman memakai
embedded dashboard + guest token, jadi perubahan langsung tampil di
`localhost:8000`.

## Catatan

- `reservations.tahun` terisi `2024`, `2025`, `2026`.
- Hanya baris dengan `rating IS NOT NULL` (sudah dinilai tamu) yang ikut
  dihitung — skor 1–5 per reservasi, ulasan `rating_comment` bersifat opsional.
- Embedding dashboard tetap aktif: `allowed_domains = ["http://localhost:8000"]`.
