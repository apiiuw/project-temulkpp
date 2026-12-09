# Olah Data di Apache Superset → Dashboard Global & RLS Dashboard Agent

Dokumentasi teknis alur data TemuLKPP di **Apache Superset 6.1.0**: mulai dari
database MySQL, diolah jadi dataset & chart, disusun menjadi **dashboard
global** (Superadmin/Pimpinan), sampai **Row Level Security (RLS)** yang
membuat dashboard Agent hanya menampilkan baris miliknya sendiri.

| Item | Nilai |
|---|---|
| Tanggal cek metadata | 9 Des 2026 |
| Sumber fakta | `apache/superset-data/superset.db` (metadata Superset), `apache/*.py`, `web/app/Http/Controllers/SupersetController.php` |
| Lokasi Superset | `http://localhost:8088` (dev: `admin` / `admin`) |
| Dokumen terkait | `DOKUMENTASI_SISTEM.md` §10, `docs/SUPERSET_RATING_CHARTS.md`, `apache/DOCKER_SUPERSET.md` |

---

## Daftar Isi

1. [Ringkasan alur](#1-ringkasan-alur)
2. [Persiapan: koneksi data](#2-persiapan-koneksi-data)
3. [Olah data menjadi dataset](#3-olah-data-menjadi-dataset)
4. [Pembuatan chart](#4-pembuatan-chart)
5. [Dashboard global (Superadmin & Pimpinan)](#5-dashboard-global-superadmin--pimpinan)
6. [RLS di dashboard Agent](#6-rls-di-dashboard-agent)
7. [Checklist verifikasi & troubleshooting](#7-checklist-verifikasi--troubleshooting)

---

## 1. Ringkasan alur

Tujuh tahap dari data mentah sampai tampil di browser user:

1. **MySQL `temulkpp`** — satu-satunya sumber data. Tabel utama: `reservations`,
   `agents`, `pimpinans`, `superadmins`, `service_types`.
2. **Koneksi database di Superset** — satu connection bernama `MySQL`
   (id 2) yang menunjuk ke `host.docker.internal:3306`.
3. **Dataset** — dua bentuk:
   - *fisik* (physical): membaca tabel MySQL langsung, kolom di-sync dari skema;
   - *virtual*: membungkus SQL kustom (`SELECT ... FROM ...`) supaya bisa
     menambah kolom turunan tanpa mengubah tabel asli.
4. **Olah data di dalam dataset** — kolom **calculated** (`triwulan`,
   `jenis_data`, `status_kategori`, `durasi`) dan **metrik** (`count`,
   `avg_durasi`, dst.) yang dipakai semua chart sebagai pembawa angka.
5. **Chart (Slice)** — satu objek berisi `viz_type` + `params` (dimension,
   metric, filter, format). Satu chart bisa dipasang di beberapa dashboard.
6. **Dashboard** — `position_json` (layout baris/kolom) + `json_metadata`
   (native filter, skema warna).
7. **Embed ke Laravel** — halaman Blade memanggil
   `supersetEmbeddedSdk.embedDashboard()`, mengambil **guest token** dari
   `/superset/guest-token`, lalu iframe memuat dashboard beserta **klausul RLS**.

> Prinsip yang dipegang sepanjang script di `apache/`: **idempotent &
> non-destruktif**. Script provisioning hanya menambah objek yang belum ada dan
> tidak pernah menimpa hasil edit manual di UI Superset.

---

## 2. Persiapan: koneksi data

### 2.1 Connection

Tabel metadata `dbs` di `superset.db` berisi:

| id | database_name | sqlalchemy_uri | expose_in_sqllab |
|---:|---|---|---|
| 2 | `MySQL` | `mysql+pymysql://root:@host.docker.internal:3306/temulkpp` | ✅ |

- Container Superset berjalan di Docker, MySQL berjalan di **host Windows**, maka
  host-nya selalu `host.docker.internal` (di-bantu `extra_hosts:
  host.docker.internal:host-gateway` di `apache/docker-compose.yml`).
- `MYSQL_URI` dibaca dari `apache/.env.docker`. Setiap boot container,
  `sync_mysql_connection.py` menimpa `sqlalchemy_uri` semua connection yang
  namanya mengandung "mysql" dengan nilai `MYSQL_URI` terbaru — jadi pindah
  environment tidak perlu edit lewat UI.

```python
# apache/sync_mysql_connection.py (ringkas)
databases = db.session.query(Database).filter(Database.database_name.ilike("%mysql%")).all()
for database in databases:
    database.sqlalchemy_uri = mysql_uri   # dari env MYSQL_URI
```

### 2.2 Rantai boot container

Dari `apache/docker-compose.yml` (`command`):

```
superset db upgrade
  → python /app/sync_mysql_connection.py   # sinkron URI MySQL dari MYSQL_URI
  → superset init                          # role & permission bawaan
  → python /app/add_pimpinan_charts.py     # dataset analitik + chart (idempoten)
  → python /app/add_triwulan_filter.py     # kolom triwulan + native filter (idempoten)
  → python /app/fix_dashboard_layouts.py   # rapikan layout KPI/chart (idempoten)
  → gunicorn --bind 0.0.0.0:8088 ...      # serve Superset
```

Script yang **tidak** ikut rantai boot (jalankan manual di dalam container):

```bash
docker compose exec superset python /app/add_jenis_data_filter.py   # native filter "Jenis Data"
docker compose exec superset python /app/provision_superset.py      # verifikasi embed + RLS (host)
docker compose exec superset python /app/fix_dashboard_layouts.py --force  # rebuild layout dashboard 3
```

### 2.3 Konfigurasi yang berkaitan dengan data (`apache/superset_config.py`)

| Konfigurasi | Nilai | Efek ke data |
|---|---|---|
| `SQLALCHEMY_DATABASE_URI` | `sqlite:///$SUPERSET_HOME/superset.db` | Metadata Superset (dataset/chart/dashboard) terpisah dari data bisnis |
| `PREVENT_UNSAFE_DB_CONNECTIONS` | `False` | Mengizinkan koneksi URI berbasis host non-standar (dev) |
| `ENABLE_ROW_LEVEL_SECURITY` | `True` | Mengaktifkan mekanisme RLS |
| `FEATURE_FLAGS.EMBEDDED_SUPERSET` | `True` | Wajib untuk guest token + iframe |
| `GUEST_ROLE_NAME` | `Admin` | Guest token memakai permission role Admin |
| `head_custom_extra.html` | bind-mount | CSS kustom: tombol filter rapat, angka KPI tebal |

---

## 3. Olah data menjadi dataset

### 3.1 Daftar dataset

| id | table_name | Jenis | Sumber SQL / tabel | Kolom | Dipakai oleh |
|---:|---|---|---|---:|---|
| 1 | `reservations` | fisik (`sql = NULL`) | tabel `temulkpp.reservations` | 22 | Dashboard 2, 3, 4 |
| 2 | `agents` | fisik | tabel `temulkpp.agents` | 8 | chart Agent |
| 3 | `virtual_roles` | virtual / SQL Lab view | `SELECT 'Agent' ... UNION ALL SELECT 'Pimpinan' ...` | 2 | Komposisi Role (dashboard 3) |
| 4 | `reservation_agent_analytics` | virtual | JOIN `reservations` + `agents` + kolom turunan | 8 | Tren Permasalahan, Kinerja Agent (dashboard 3 & 4) |
| 5 | `rating_answers` | virtual | UNION ALL 5 pertanyaan Likert dari `reservations` | 12 | Dashboard Rating (5) |

> **Status SQL dataset 5 (perlu perbaikan):** SQL `rating_answers` di metadata
> masih memakai kolom lama `rating_kemudahan` … `rating_kepuasan` yang sudah
> **di-drop** oleh migrasi
> `2026_12_03_000001_add_single_rating_to_reservations_table` (diganti satu
> kolom `rating`). Bila belum diperbarui, chart rating akan error
> `Unknown column 'rating_kemudahan'`. Perbarui lewat
> **Datasets → rating_answers → Edit → SQL → Save**. Detailnya ada di
> `docs/SUPERSET_RATING_CHARTS.md`.

### 3.2 Kenapa pakai dataset virtual?

Dataset fisik `reservations` (id 1) membaca kolom apa adanya dari MySQL.
Sedangkan kebutuhan analitik menuntut kolom yang **tidak ada di tabel asli**:

- `agent_name` (harus `LEFT JOIN agents`, plus label "Tanpa Agent")
- `status_kategori` (`completed` → "Selesai", selainnya → "Tidak Selesai")
- `triwulan` (`QUARTER(tanggal_jam)` → "Triwulan I"…)
- `jenis_data` (`source = 'data-uji'` atau `tanggal_jam >= 2026-10-01`)

Dua pilihan: **calculated column di dataset fisik** (hanya untuk ekspresi satu
tabel, tanpa JOIN) atau **dataset virtual** (SQL penuh, bebas JOIN/UNION).

### 3.3 SQL dataset virtual

**`virtual_roles` (id 3)** — ringkasan jumlah user per role:

```sql
SELECT 'Agent' as role, COUNT(*) as total FROM agents
UNION ALL
SELECT 'Pimpinan' as role, COUNT(*) as total FROM pimpinans
```

**`reservation_agent_analytics` (id 4)** — dipakai chart tren & kinerja:

```sql
SELECT
    r.id,
    r.tanggal_jam,
    r.agent_id,
    COALESCE(a.name, 'Tanpa Agent') AS agent_name,
    YEAR(r.tanggal_jam) AS tahun,
    CASE WHEN QUARTER(r.tanggal_jam) = 1 THEN 'Triwulan I'
         WHEN QUARTER(r.tanggal_jam) = 2 THEN 'Triwulan II'
         WHEN QUARTER(r.tanggal_jam) = 3 THEN 'Triwulan III'
         WHEN QUARTER(r.tanggal_jam) = 4 THEN 'Triwulan IV' END AS triwulan,
    CASE WHEN r.status = 'completed' THEN 'Selesai'
         ELSE 'Tidak Selesai' END AS status_kategori,
    CASE WHEN r.source = 'data-uji' OR r.tanggal_jam >= '2026-10-01'
         THEN 'Data Uji' ELSE 'Historis' END AS jenis_data
FROM reservations AS r
LEFT JOIN agents AS a ON a.id = r.agent_id
```

**`rating_answers` (id 5)** — bentuk dasarnya subquery UNION ALL per pertanyaan,
lalu SELECT luar menambahkan label:

```sql
SELECT
  t.*,
  CASE t.skor WHEN 5 THEN 'Sangat Baik (5)' ... ELSE 'Sangat Kurang (1)' END AS label_skor,
  CASE WHEN t.source = 'data-uji' OR t.tanggal_jam >= '2026-10-01'
       THEN 'Data Uji' ELSE 'Historis' END AS jenis_data,
  CASE WHEN QUARTER(t.tanggal_jam) = 1 THEN 'Triwulan I' ... END AS triwulan
FROM (
  SELECT r.id, r.kode_reservasi, r.agent_id, r.tanggal_jam, r.tahun, r.rated_at, r.source,
         'Kemudahan Verifikasi' AS pertanyaan, 1 AS urutan, r.rating_kemudahan AS skor
    FROM reservations r WHERE r.rating_kemudahan IS NOT NULL
  UNION ALL
  ... -- 4 pertanyaan Likert lainnya
) t
```

### 3.4 Kolom calculated di dataset fisik (id 1)

Tersimpan di `table_columns` dengan kolom `expression` terisi — dievaluasi
Superset saat query, **tanpa mengubah tabel MySQL**:

| Kolom | Tipe | Ekspresi |
|---|---|---|
| `durasi` | INT | `TIMESTAMPDIFF(MINUTE, waktu_mulai_tatap_muka, waktu_selesai_tatap_muka)` |
| `status_kategori` | VARCHAR | `CASE WHEN status = 'completed' THEN 'Selesai' ELSE 'Tidak Selesai' END` |
| `jenis_data` | VARCHAR | `CASE WHEN source = 'data-uji' OR tanggal_jam >= '2026-10-01' THEN 'Data Uji' ELSE 'Historis' END` |
| `triwulan` | VARCHAR | `CASE WHEN QUARTER(tanggal_jam) = 1 THEN 'Triwulan I' ... END` |

Kolom fisik dari MySQL yang ikut di-sync dan penting untuk filter:
`tanggal_jam` (is_dttm), `tahun`, `status`, `jenis_layanan`, `agent_id`,
`kode_reservasi`, `waktu_mulai_tatap_muka`, `waktu_selesai_tatap_muka`.

### 3.5 Metrik

Metrik adalah "angka yang bisa di-aggregate" oleh chart:

| Dataset | Metrik | Ekspresi |
|---:|---|---|
| 1 | `count` | `count(*)` |
| 1 | `avg_durasi` | `AVG(CASE WHEN TIMESTAMPDIFF(...) BETWEEN 5 AND 80 THEN TIMESTAMPDIFF(...) END)` |
| 1 | `min_durasi` | `MIN(...)` dengan rentang yang sama |
| 1 | `max_durasi` | `MAX(...)` dengan rentang yang sama |
| 2 | `count` | `COUNT(*)` |
| 3 | `sum__total` | `SUM(total)` |
| 4 | `count` | `COUNT(*)` |
| 5 | `count` | `COUNT(*)` |

Catatan: `avg/min/max_durasi` **membuang durasi di luar 5–80 menit** (data
outlier) lewat `CASE ... BETWEEN 5 AND 80`. Metrik ad-hoc (SQL mentah) juga
bisa dibuat langsung di chart, contohnya `AVG(skor)` pada chart *Skor
Keseluruhan*.

### 3.6 Aturan script provisioning

Semua script di `apache/` mengikuti pola `ensure_*`:

```python
def ensure_column(dataset, name, column_type, is_dttm=False):
    column = db.session.query(TableColumn).filter_by(table_id=dataset.id, column_name=name).first()
    if column is None:                       # hanya tambah kalau belum ada
        db.session.add(TableColumn(...))
```

Konsekuensinya:

- Menjalankan ulang script **tidak menghapus** chart/filter/layout yang sudah ada.
- Edit manual di UI Superset (SQL dataset, `params` chart, `position_json`)
  **selamat** dari restart container.
- Perubahan struktural yang disengaja (mis. menambah kolom baru) tetap harus
  ditulis di script **atau** di UI, karena script tidak menimpa yang sudah ada.

---

## 4. Pembuatan chart

### 4.1 Tiga jalur

| Jalur | Cocok untuk | Persistensi |
|---|---|---|
| **A. Superset UI (Explore)** | Eksplorasi, iterasi cepat, sekali buat | Langsung tersimpan di `superset.db` |
| **B. Script Python** | Bootstrap awal, perbaikan berulang tiap boot | Dibuat hanya bila belum ada (idempoten) |
| **C. REST API** | Otomasi dari luar (CI, script Laravel) | Sama seperti UI |

### 4.2 Jalur A — lewat Superset UI (step-by-step)

**Membuat dataset baru (virtual):**

1. Buka `http://localhost:8088` → **Data → Datasets → ＋ Add Dataset**.
2. Pilih database **MySQL**, schema `temulkpp`.
3. Untuk SQL kustom: **SQL Lab** → tulis query → **Create → Dataset**.
   (Centang *Save as a dataset* lalu **Save**.)
4. Di halaman dataset: tab **Columns** → tambah kolom turunan dengan
   **Add calculated column** (isi *Column Name*, *Type*, *SQL Expression*).
5. Tab **Metrics** → **Add Metric** (isi nama + SQL aggregate).
6. **Save**. Kolom & metrik baru langsung tersedia di Explore.

**Membuat chart:**

1. **Charts → ＋ Chart → ＋ New Chart** → pilih dataset → **Create**.
2. Di halaman **Explore**, atur di panel kiri:
   - **Data → Time Range** (mis. `No filter` atau `Last year`)
   - **Data → Dimensions / Group by** (kolom kategorikal)
   - **Data → Metrics** (pilih metrik bawaan atau *SQL* untuk ad-hoc)
   - **Data → Row Limit**
3. Panel kanan → pilih **Visualization type** (Big Number Total, Table, Pie,
   ECharts Timeseries Line/Bar, dll).
4. Tab **Customize** → label sumbu, format angka (`SMART_NUMBER`, `.1f`),
   legenda, skema warna `supersetColors`.
5. Klik **Run** untuk pratinjau, lalu **Save → Save as…** → beri nama →
   **Save**. Centang *Add to dashboard* bila ingin langsung menempel.

**Memasukkan chart ke dashboard:**

1. Buka **Dashboards → pilih dashboard** → **Edit** (ikon pensil).
2. Tarik chart dari panel **＋ CHART** di sisi kanan, atau klik chart lalu
   pilih *Add to dashboard*.
3. Atur **width** (satuan kolom grid, total 12 per baris) dan **height** dengan
   menyeret tepi chart.
4. Klik **Save**.

### 4.3 Jalur B — lewat script Python

Representasi chart di metadata adalah tabel `slices`; secara program dibuat
dengan objek `Slice`:

```python
from superset.models.slice import Slice

def ensure_chart(name, viz_type, dataset, params):
    chart = db.session.query(Slice).filter_by(slice_name=name).first()
    if chart is not None:          # sudah ada -> JANGAN ditimpa
        return chart
    chart = Slice(
        slice_name=name,
        viz_type=viz_type,
        datasource_id=dataset.id,
        datasource_type="table",
        created_by_fk=1,
        params=json.dumps({**params,
                           "datasource": f"{dataset.id}__table",
                           "viz_type": viz_type}),
    )
    db.session.add(chart)
    db.session.flush()
    return chart
```

Kunci pemahaman `params`: **isi `params` inilah yang secara efektif menjadi
"konfigurasi chart"** — dimension (`groupby`), metric (`metrics` / `metric`),
filter bawaan (`adhoc_filters`), dan opsi tampilan.

**Contoh 1 — Big Number / KPI** (`big_number_total`, dataset 1):

```json
{
  "viz_type": "big_number_total",
  "metric": "avg_durasi",
  "time_range": "No filter",
  "y_axis_format": ".1f",
  "header_font_size": 0.6,
  "adhoc_filters": [
    { "expressionType": "SIMPLE", "subject": "tanggal_jam",
      "operator": "TEMPORAL_RANGE", "comparator": "No filter",
      "clause": "WHERE" }
  ]
}
```

> `adhoc_filters` dengan `operator: TEMPORAL_RANGE` wajib ada supaya chart
> mengikuti filter **Time Range** di dashboard.

**Contoh 2 — Pie / Donut** (`pie`, dataset 1):

```json
{
  "viz_type": "pie",
  "groupby": ["jenis_layanan"],
  "metric": "count",
  "row_limit": 100,
  "sort_by_metric": true,
  "donut": true,
  "innerRadius": 30,
  "outerRadius": 70,
  "show_legend": true,
  "legendOrientation": "top",
  "label_type": "key",
  "labels_outside": true,
  "show_labels_threshold": 5,
  "number_format": "SMART_NUMBER",
  "color_scheme": "supersetColors"
}
```

**Contoh 3 — Table agregat** (`table`, dataset 1):

```json
{
  "viz_type": "table",
  "query_mode": "aggregate",
  "groupby": ["jenis_layanan"],
  "metrics": ["count"],
  "row_limit": 1,
  "order_by_cols": [],
  "show_cell_bars": true,
  "table_timestamp_format": "smart_date"
}
```

`row_limit: 1` pada contoh ini dipakai untuk chart *Kategori Terbanyak*
(hanya menampilkan satu baris teratas).

**Contoh 4 — Timeseries Bar horizontal** (`echarts_timeseries_bar`, dataset 4):

```json
{
  "viz_type": "echarts_timeseries_bar",
  "metrics": ["count"],
  "groupby": ["status_kategori"],
  "x_axis": "agent_id",
  "orientation": "horizontal",
  "stack": "Stack",
  "show_legend": true,
  "show_value": true,
  "x_axis_label": "Agent",
  "y_axis_label": "Jumlah Reservasi",
  "y_axis_format": "SMART_NUMBER",
  "adhoc_filters": [
    { "clause": "WHERE", "subject": "agent_name",
      "operator": "!=", "comparator": "Tanpa Agent",
      "expressionType": "SIMPLE", "fromFormData": true }
  ],
  "label_colors": { "Selesai": "#16a34a", "Tidak Selesai": "#dc2626" },
  "color_scheme": "supersetColors",
  "row_limit": 1000,
  "time_range": "No filter"
}
```

**Contoh 5 — Timeseries Line** (`echarts_timeseries_line`, dataset 1):

```json
{
  "viz_type": "echarts_timeseries_line",
  "x_axis": "tanggal_jam",
  "granularity_sqla": "tanggal_jam",
  "time_grain_sqla": "P1D",
  "metrics": ["count"],
  "groupby": [],
  "time_range": "No filter",
  "row_limit": 10000,
  "show_legend": true,
  "legendOrientation": "top",
  "x_axis_time_format": "%d %b",
  "tooltipTimeFormat": "%d %b %Y",
  "y_axis_format": "SMART_NUMBER",
  "color_scheme": "supersetColors"
}
```

`time_grain_sqla: "P1D"` = grain harian (per hari). Ganti `P1W` / `P1M` untuk
mingguan / bulanan.

### 4.4 Jalur C — lewat REST API

```bash
# 1. Login
curl -X POST http://localhost:8088/api/v1/security/login \
  -H "Content-Type: application/json" \
  -d '{"username":"admin","password":"admin","provider":"db","refresh":true}'

# 2. Buat chart (Authorization: Bearer <access_token>)
curl -X POST http://localhost:8088/api/v1/chart/ \
  -H "Authorization: Bearer <token>" -H "Content-Type: application/json" \
  -d '{"slice_name":"Chart Baru","viz_type":"pie",
       "datasource_id":1,"datasource_type":"table",
       "params":"{\"groupby\":[\"jenis_layanan\"],\"metric\":\"count\"}"}'

# 3. Pasang ke dashboard
curl -X PUT http://localhost:8088/api/v1/dashboard/3 \
  -H "Authorization: Bearer <token>" -H "Content-Type: application/json" \
  -d '{"position_json":{ ... }}'
```

Endpoint lain yang berguna: `GET /api/v1/chart/`, `GET /api/v1/dataset/`,
`GET /api/v1/dashboard/`, `POST /api/v1/security/guest_token/`.

### 4.5 Daftar chart yang terpasang

| id | Chart | `viz_type` | Dataset | Dashboard |
|---:|---|---|---:|---|
| 25 | Total Reservasi | `big_number_total` | 1 | 2, 3, 4 |
| 5 / 14 / 23 | Rata-rata Durasi | `big_number_total` (metrik `avg_durasi`) | 1 | 2 / 3 / 4 |
| 7 / 16 / 26 | Durasi Tercepat | `big_number_total` (`min_durasi`) | 1 | 2 / 3 / 4 |
| 8 / 17 / 27 | Durasi Terlama | `big_number_total` (`max_durasi`) | 1 | 2 / 3 / 4 |
| 3 / 12 / 21 | Tren Kedatangan | `echarts_timeseries_line` | 1 | 2 / 3 / 4 |
| 4 / 19 | Distribusi Layanan | `pie` (donut) | 1 | 2 / 3 |
| 6 / 20 / 29 | Status Reservasi | `pie` / `echarts_pie` | 1 | 2 / 3 / 4 |
| 28 | Beban Agent | `pie` | 1 | 3, 4 |
| 33 | Komposisi Role | `pie` | 3 | 3 |
| 34 | Kinerja Semua Agent | `echarts_timeseries_bar` | 4 | 3, 4 |
| 35 | Tren Permasalahan per Tahun | `echarts_timeseries_bar` | 4 | 3, 4 |
| 36 | Skor Keseluruhan | `big_number_total` (ad-hoc `AVG(skor)`) | 5 | 5 |
| 37 | Reservasi Dinilai | `big_number_total` | 5 | 5 |
| 38 | Total Jawaban | `big_number_total` | 5 | 5 |
| 39 | Rata-rata per Pertanyaan | `table` | 5 | 5 |
| 40 | Sebaran Jawaban Skala (1-5) | `pie` | 5 | 5 |

> Satu chart (mis. *Total Reservasi* id 25) dipakai di beberapa dashboard.
> Saat chart diedit, semua dashboard yang memakainya ikut berubah — itulah
> sebabnya script layout `fix_dashboard_layouts.py` menangani tiap dashboard
> secara terpisah.

### 4.6 Native filter

Native filter disimpan di `json_metadata.native_filter_configuration` pada
dashboard. Saat ini:

| Dashboard | Filter | id | `filterType` | Target dataset |
|---:|---|---|---|---|
| 2 (Agent) | Tahun | `NATIVE_FILTER-TEMU_TAHUN` | `filter_select` | ds1 |
| 2 (Agent) | Triwulan | `NATIVE_FILTER-TEMU_TRIWULAN` | `filter_select` | ds1 |
| 3 (Superadmin) | Tahun | `NATIVE_FILTER-TEMU_TAHUN` | `filter_select` | ds1, ds4 |
| 3 (Superadmin) | Triwulan | `NATIVE_FILTER-TEMU_TRIWULAN` | `filter_select` | ds1, ds4 |
| 4 (Pimpinan) | Tahun | `NATIVE_FILTER-TEMU_TAHUN` | `filter_select` | ds1, ds4 |
| 4 (Pimpinan) | Triwulan | `NATIVE_FILTER-TEMU_TRIWULAN` | `filter_select` | ds1, ds4 |
| 5 (Rating) | Jenis Data | `NATIVE_FILTER-TEMU_JENIS_DATA` | `filter_select` | ds5 |
| 5 (Rating) | Triwulan | `NATIVE_FILTER-TEMU_TRIWULAN` | `filter_select` | ds5 |

Struktur satu filter (dari `add_triwulan_filter.py`):

```json
{
  "id": "NATIVE_FILTER-TEMU_TRIWULAN",
  "name": "Triwulan",
  "title": "Triwulan",
  "filterType": "filter_select",
  "targets": [
    { "datasetId": 1, "column": { "name": "triwulan" } }
  ],
  "defaultDataMask": { "extraFormData": {}, "filterState": {}, "ownState": {} },
  "controlValues": {
    "enableEmptyFilter": false, "defaultToFirstItem": false,
    "multiSelect": true, "searchAllOptions": false, "inverseSelection": false
  },
  "cascadeParentIds": [],
  "scope": { "rootPath": ["ROOT_ID"], "excluded": [] },
  "type": "NATIVE_FILTER",
  "chartsInScope": [3, 4, 5, 6, 7, 8, 25],
  "tabsInScope": []
}
```

Aturan penting:

- **`targets` = daftar `{datasetId, column}`.** Filter hanya menjangkau chart
  yang memakai dataset tersebut **dan** dataset itu punya kolom bernama sama.
  Menambahkan kolom baru ke suatu dataset **tidak otomatis** memasukkannya ke
  `targets` — harus ditambah manual (di script atau UI).
- **Default kosong** = semua nilai ditampilkan (Tahun & Triwulan).
  "Jenis Data" di dashboard 5 memakai default `"Data Uji"`.
- **Kombinasi filter memakai AND.** Tahun 2024 + Triwulan I = Januari–Maret
  2024. Tanpa pilihan tahun, Triwulan I berarti Januari–Maret di semua tahun.
- **Baris dengan `tanggal_jam IS NULL`** tidak ikut ketika salah satu triwulan
  dipilih.
- **Kolom wajib ada di SQL dataset.** Dataset yang tidak punya kolom target
  (mis. `tanggal_jam`) tidak boleh dimasukkan ke `targets` — akan error
  `Unknown column 'tanggal_jam' in 'where clause'`.

Pembuat script filter:

| Script | Fungsi | Cara jalankan |
|---|---|---|
| `add_triwulan_filter.py` | Kolom `triwulan` (ds1 calculated, ds4/ds5 di SQL) + native filter "Triwulan" | otomatis saat boot |
| `add_jenis_data_filter.py` | Kolom `jenis_data` + native filter "Jenis Data" (default Historis) | manual di container |
| `remove_jenis_data_filter_34.py` | Menghapus filter "Jenis Data" dari dashboard 3 & 4 | manual |
| `fix_dashboard_layouts.py` (C3) | Mengembalikan target filter Tahun/Triwulan dashboard 3 ke `ds1 + ds4` | otomatis saat boot |

> **Kenapa C3 perlu jalan tiap start:** `add_triwulan_filter.py` menulis ulang
> filter "Triwulan" dashboard 3 dengan target `[ds1]` saja setiap restart, lalu
> `fix_dashboard_layouts.py` mengembalikannya ke `[ds1, ds4]`.

---

## 5. Dashboard global (Superadmin & Pimpinan)

Istilah **dashboard global** = dashboard yang menampilkan **seluruh baris**
tanpa isolasi per user (hanya dibatasi filter Tahun/Triwulan/Jenis Data).
Dipakai Superadmin dan Pimpinan.

| id | Judul | UUID | Embedded | Peran |
|---:|---|---|---|---|
| 2 | Dashboard Agent Performance | `dbd88673-b705-40cc-8fa0-b8b8a26e9afd` | ✅ | **RLS per agent** (bukan global) |
| 3 | Dashboard Superadmin Overview | `da1f9b3b-8911-4eb7-a7eb-9df03b41bb1c` | ✅ | Global |
| 4 | Dashboard Pimpinan Overview | `1a2b3c4d-5e6f-7a8b-9c0d-1e2f3a4b5c6d` | ✅ | Global |
| 5 | Dashboard Rating | `fea3779a-…7b74` | ❌ | Global (belum di-embed) |

### 5.1 Struktur `position_json`

Layout disimpan sebagai dict berpohon:

```
DASHBOARD_VERSION_KEY: "v2"
ROOT_ID      → GRID_ID
GRID_ID      → [ROW-KPI, ROW-TREN, ROW-ANALISIS, ...]
ROW-xxx      → ["CHART-1", "CHART-2", ...]
CHART-x      → meta: { chartId, width, height, sliceName }
HEADER_ID    → meta: { text: judul dashboard }
```

- `width` berjumlah 12 per baris (grid 12 kolom). `width: 3` × 4 kartu KPI =
  satu baris penuh.
- `height` dalam satuan baris internal Superset (mis. 15 untuk kartu KPI,
  25 untuk timeseries, 44–50 untuk pie/table).
- Setiap node `CHART` wajib punya `meta.chartId` yang menunjuk `slices.id`
  valid; node yatim (chart-nya sudah dihapus / tidak terjangkau dari `ROOT_ID`)
  akan dibersihkan oleh `prune_orphan_charts()`.

### 5.2 Layout aktif saat ini

**Dashboard 3 — Superadmin Overview** (5 baris / 11 chart):

| Baris | Isi (width × height) |
|---|---|
| `ROW-KPI` | Total Reservasi (3×15), Rata-rata Durasi (3×15), Durasi Tercepat (3×15), Durasi Terlama (3×15) |
| `ROW-TREN` | Tren Kedatangan (12×25) |
| `ROW-ANALISIS` | Tren Permasalahan per Tahun (6×50), Kinerja Semua Agent (6×50) |
| `ROW-PIE-1` | Distribusi Layanan (6×50), Status Reservasi (6×50) |
| `ROW-PIE-2` | Komposisi Role (6×50), Beban Agent (6×50) |

**Dashboard 4 — Pimpinan Overview:**

| Baris | Isi (width × height) |
|---|---|
| `ROW-1` | Total Reservasi, Rata-rata Durasi, Durasi Tercepat, Durasi Terlama (3×15 masing-masing) |
| `ROW-2` | Tren Kedatangan (12×25) |
| `ROW-4` | Tren Permasalahan per Tahun (12×30) |
| `ROW-KINERJA` | Kinerja Semua Agent (12×50) |
| `ROW-frNPxvFThIc1bya-9pLcT` | Beban Agent (6×50), Status Reservasi (6×50) |

**Dashboard 2 — Agent Performance** (template yang sama dipakai semua agent):

| Baris | Isi (width × height) |
|---|---|
| `ROW-KPI` | Total Reservasi, Rata-rata Durasi, Durasi Tercepat, Durasi Terlama (3×15) |
| `ROW-2` | Tren Kedatangan (12×25) |
| `ROW-3` | Distribusi Layanan (6×44), Status Reservasi (6×44) |

**Dashboard 5 — Rating:**

| Baris | Isi (width × height) |
|---|---|
| `ROW-KPI` | Skor Keseluruhan, Reservasi Dinilai, Total Jawaban (4×30 masing-masing) |
| `ROW-DETAIL` | Rata-rata per Pertanyaan (6×50), Sebaran Jawaban Skala (1-5) (6×50) |

### 5.3 `fix_dashboard_layouts.py`

Script boot terakhir, empat perilaku (semua idempotent):

| Kode | Target | Perilaku |
|---|---|---|
| **C1** | Dashboard 2 & 4 | Normalisasi baris KPI: pindahkan 4 kartu ke `ROW-KPI` sebagai anak pertama GRID, urutan tetap, `width=3`, `height=15`. Baris lain tidak disentuh. |
| **C2** | Dashboard 3 | Rebuild penuh menjadi 5 baris / 11 chart — **sekali saja**, dikunci oleh penanda `temulkpp_layout_v` di `json_metadata` (ulangi dengan `--force`). |
| **C3** | Dashboard 3 | Kembalikan target filter Tahun & Triwulan ke `ds1 + ds4`, `chartsInScope` = 11 chart. Dijalankan setiap start. |
| **C4** | Dashboard 2, 3, 4 | Bersihkan `map_label_colors` yang bertabrakan supaya warna kembali mengikuti urutan palet `supersetColors` (cyan → navy → green → orange → gray → red). |

### 5.4 Embedding

Tabel `embedded_dashboards` (kolom `allow_domain_list`):

| dashboard_id | allow_domain_list |
|---:|---|
| 2 | `http://localhost:8000` |
| 3 | `http://localhost:8000` |
| 4 | `http://localhost:8000` |

Di sisi Laravel (`resources/views/roles/*/dashboard/index.blade.php`):

```js
await supersetEmbeddedSdk.embedDashboard({
  id: DASHBOARD_ID,                       // dari config('superset.dashboards.<role>')
  supersetDomain: SUPERSET_DOMAIN,        // config('superset.public_url')
  mountPoint: container,
  fetchGuestToken: async () => {
    const r = await fetch(`/superset/guest-token?dashboardId=${DASHBOARD_ID}&data=...`);
    return (await r.json()).token;
  },
  dashboardUiConfig: { hideTitle: true, hideControls: true, hideChartControls: true },
});
```

Pengaman di sisi server:

- `TALISMAN_CONFIG.content_security_policy["frame-ancestors"]` = hanya
  `http://localhost:8000` yang boleh membingkai Superset.
- `CORS_OPTIONS.origins` = `http://localhost:8000`.
- `embedded_dashboards.allowed_domains` juga harus memuat origin tersebut.

---

## 6. RLS di dashboard Agent

### 6.1 Pola: satu dashboard untuk semua agent

Pendekatan yang dipakai adalah **single-dashboard-per-role**:

- **Bukan** membuat satu dashboard per agent (akan beranak-pinak dan mahal
  dirawat).
- **Tetapi** satu dashboard template `Dashboard Agent Performance` (id 2)
  dibagikan ke semua agent.
- **Isolasi baris** dilakukan di **guest token**: setiap request token
  menyertakan klausul `agent_id = <id user yang login>`, sehingga Superset
  menyisipkan `WHERE agent_id = N` ke semua query chart dashboard tersebut.

Tidak ada dashboard per agent, tidak ada user Superset per agent.

### 6.2 Alur guest token

1. Browser (halaman dashboard Blade) memanggil
   `GET /superset/guest-token?dashboardId=<uuid>&data=uji|historis`.
   Route ada di `web/routes/web.php`, guard apa pun (agent/pimpinan/superadmin)
   boleh mengaksesnya.
2. `SupersetController::authenticatedRoleUser($dashboardId)` menentukan **aktor**
   yang cocok: mencari guard yang sedang login **dan** `config("superset.dashboards.$role")`
   sama dengan `dashboardId` yang diminta. Ini mencegah salah RLS saat satu
   browser login beberapa role sekaligus.
3. Controller memvalidasi: `dashboardId` **wajib** sama dengan
   `config("superset.dashboards.{$role}")`, kalau tidak → `403 Dashboard not allowed for this role`.
4. Login ke Superset sebagai `admin` → `POST /api/v1/security/login` → `access_token`.
5. Membangun array `rls` sesuai role (lihat 6.3).
6. `POST /api/v1/security/guest_token/` dengan payload:

   ```json
   {
     "user": { "username": "<id user>", "first_name": "<nama>", "last_name": "User" },
     "resources": [ { "type": "dashboard", "id": "<uuid>" } ],
     "rls": [ { "clause": "agent_id = 7" }, ... ]
   }
   ```

7. `guest_token` dikembalikan ke browser → SDK memuat iframe
   `/embedded/<uuid>` dengan token tersebut → Superset mengeksekusi query
   dengan klausul RLS.

### 6.3 Klausul RLS per role

Dari `SupersetController::getGuestToken`:

```php
$jenisUji = $request->query('data') === 'uji';
$jenisClause = $jenisUji
    ? "tanggal_jam >= '2026-10-01'"
    : "(tanggal_jam < '2026-10-01' OR tanggal_jam IS NULL)";

$rls = [];
if ($role === 'agent') {
    // (1) isolasi baris per agent — TANPA key "dataset" -> berlaku untuk semua dataset
    $rls[] = ['clause' => 'agent_id = '.(int) $user->id];

    // (2) filter Jenis Data, di-scope ke dataset yang punya kolom tanggal_jam
    foreach ([1, 4, 5] as $reservationDatasetId) {
        $rls[] = ['clause' => $jenisClause, 'dataset' => $reservationDatasetId];
    }
} elseif (in_array($role, ['superadmin', 'pimpinan'], true)) {
    foreach ([1, 4, 5] as $reservationDatasetId) {
        $rls[] = ['clause' => $jenisClause, 'dataset' => $reservationDatasetId];
    }
}
```

Matriksnya:

| Role | Klausul `agent_id = <id>` | Klausul "Jenis Data" | Dataset yang tersaring |
|---|---|---|---|
| **agent** | ✅ (cast `(int)` — mencegah injeksi klausa) | ✅ | `agent_id` → semua dataset; Jenis Data → ds1, ds4, ds5 |
| **pimpinan** | ❌ (melihat semua agent) | ✅ | ds1, ds4, ds5 |
| **superadmin** | ❌ (global) | ✅ | ds1, ds4, ds5 |

Aturan scope yang wajib dipatuhi:

- **Klausul tanpa key `dataset`** berlaku untuk **semua dataset** yang ikut
  di-query. Klausul `agent_id` memang sengaja global, tapi aman karena seluruh
  chart di dashboard Agent hanya memakai **dataset 1 (`reservations`)** yang
  punya kolom `agent_id`.
- **Klausul "Jenis Data" di-scope ke ds1, ds4, ds5** — satu-satunya dataset
  yang punya kolom `tanggal_jam`. Dataset 2 (`agents`) dan 3 (`virtual_roles`)
  **tidak boleh** dimasukkan: akan error
  `Unknown column 'tanggal_jam' in 'where clause'`.
- Nilai `data=uji|historis` dikirim dari halaman Laravel
  (`?data=uji`), sehingga kontrol "Data Uji/Historis" di UI Laravel ikut
  menyaring grafik Superset.

### 6.4 Kenapa tidak memakai native RLS Superset

Superset punya fitur **Row Level Security** bawaan (tabel
`row_level_security_filters`, `rls_filter_tables`, `rls_filter_roles`) dengan
klausul Jinja seperti:

```sql
agent_id = '{{ current_username() }}'
```

Pada metadata saat ini **ketiga tabel tersebut kosong** — pendekatan native RLS
tidak dipakai, karena:

1. Guest token bukan user bernama; `current_username()` tidak memberi nilai
   `agent_id` yang berguna untuk tiap agent.
2. Native RLS terikat ke **role Superset**, sedangkan di sini semua agent
   berbagi guest token yang sama role-nya (`Admin`).
3. Klausul dari guest token bisa dibedakan **per request**, sehingga satu
   dashboard bisa melayani semua agent.

Rujukan historis (tidak dipakai, disimpan di `apache/scripts_backup/`):
`create_native_rls.py`, `setup_native_rls.py`, `check_all_rls.py`,
`delete_rls.py`, `fix_rls_clause.py`.

### 6.5 Konfigurasi pendukung

| Berkas | Konfigurasi | Nilai | Catatan |
|---|---|---|---|
| `superset_config.py` | `ENABLE_ROW_LEVEL_SECURITY` | `True` | RLS aktif |
| `superset_config.py` | `GUEST_ROLE_NAME` | `Admin` | Permission guest token |
| `superset_config.py` | `GUEST_TOKEN_JWT_EXP_SECONDS` | `3600` | Token berlaku 1 jam |
| `superset_config.py` | `CUSTOM_SECURITY_MANAGER` | `CustomSecurityManager` | Menahan error *"Guest user cannot modify chart payload"* |
| `superset_config.py` | `ALLOW_DASHBOARD_EXPORT_FOR_GUESTS` | `True` | Tamu boleh ekspor dashboard |
| `config/superset.php` | `dashboards.agent/pimpinan/superadmin` | env `SUPERSET_*_DASHBOARD_ID` | Sumber UUID dashboard per role |

`CustomSecurityManager` di `superset_config.py`:

```python
class CustomSecurityManager(SupersetSecurityManager):
    def raise_for_access(self, *args, **kwargs) -> None:
        try:
            super().raise_for_access(*args, **kwargs)
        except SupersetSecurityException as e:
            if "Guest user cannot modify chart payload" in str(e):
                return          # guest boleh memuat ulang payload chart
            raise e
```

### 6.6 Verifikasi

**A. Script provisioning** (`apache/provision_superset.py`, dijalankan dari host):

```bash
cd apache
python provision_superset.py --check-only          # verifikasi saja, tidak mengubah apa pun
python provision_superset.py                        # verifikasi + tulis .provisioned.json
python provision_superset.py --agent-ids 1,2,5-8    # batasi agent tertentu
```

Yang dicek: connection MySQL ada, `allowed_domains` tiap dashboard sudah
memuat URL Laravel, dan **guest token bisa dibuat untuk setiap agent** dengan
klausul `agent_id = <id>` (daftar id diambil dari tabel `agents` di MySQL).
Ringkasan ditulis ke `apache/.provisioned.json`.

**B. Uji manual lewat API:**

```bash
# ambil access_token admin, lalu:
curl -X POST http://localhost:8088/api/v1/security/guest_token/ \
  -H "Authorization: Bearer <token>" -H "Content-Type: application/json" \
  -d '{"user":{"username":"7","first_name":"Agent","last_name":"User"},
       "resources":[{"type":"dashboard","id":"dbd88673-b705-40cc-8fa0-b8b8a26e9afd"}],
       "rls":[{"clause":"agent_id = 7"}]}'
```

**C. Uji lewat UI:** login Superset → buka dashboard Agent → menu
**Share → Embed dashboard** → lihat konfigurasi embed & daftar RLS.

**D. Uji lewat aplikasi:** login sebagai agent A, buka halaman dashboard,
pastikan hanya reservasi milik agent A yang tampil; ulangi dengan agent B.

---

## 7. Checklist verifikasi & troubleshooting

### Checklist sebelum rilis perubahan data/chart

- [ ] Connection `MySQL` menunjuk `host.docker.internal:3306/temulkpp`
      (cek: **Settings → Database Connections**).
- [ ] Kolom baru sudah ada di dataset (Columns) **dan** di `targets` native
      filter bila ingin bisa difilter.
- [ ] Setiap dataset virtual SQL-nya valid (uji dulu di SQL Lab).
- [ ] Chart baru sudah dipasang ke dashboard dan masuk `chartsInScope` filter.
- [ ] `allowed_domains` dashboard memuat origin Laravel + `frame-ancestors`.
- [ ] Guest token per agent berhasil dibuat (`provision_superset.py --check-only`).
- [ ] Klausul "Jenis Data" hanya menarget ds1/ds4/ds5.

### Troubleshooting

| Gejala | Penyebab | Solusi |
|---|---|---|
| Chart error `Unknown column 'rating_kemudahan'` | SQL dataset 5 belum disesuaikan dengan migrasi kolom `rating` tunggal | Update SQL **Datasets → rating_answers → Edit → SQL → Save** (lihat `docs/SUPERSET_RATING_CHARTS.md`) |
| Chart error `Unknown column 'tanggal_jam' in 'where clause'` | Klausul "Jenis Data" atau filter di-scope ke dataset tanpa `tanggal_jam` (ds2/ds3) | Hapus dataset itu dari `targets` filter / dari daftar `[1, 4, 5]` |
| Grafik kosong di dashboard agent | Klausul RLS menyaring semua baris — id agent tidak cocok dengan `agents.id`, atau `agent_id` NULL | Cek `agents.id` vs `reservations.agent_id` di MySQL |
| Grafik global (superadmin) menampilkan data uji padahal harusnya historis | Native filter "Jenis Data" tidak ada di dashboard tersebut, atau default-nya berbeda | Jalankan `add_jenis_data_filter.py` / cek `DASHBOARD_DEFAULT` |
| Filter Tahun/Triwulan tidak memengaruhi salah satu chart | Chart memakai dataset yang tidak ada di `targets` filter | Tambah `datasetId` ke `targets` + pastikan kolomnya ada di SQL dataset |
| Chart tidak muncul setelah restart | Node `CHART` yatim di `position_json` (chartId tidak valid) | Dijalankan otomatis oleh `prune_orphan_charts()` di `add_pimpinan_charts.py`; atau pasang ulang chart di UI |
| Edit layout dashboard 3 di-revert | Rebuild C2 belum terkunci | Pastikan `json_metadata.temulkpp_layout_v` terisi, atau jalankan sekali dengan `--force` lalu edit lagi |
| iframe kosong / console `403` | Origin halaman bukan `http://localhost:8000` | Buka site dari `http://localhost:8000`, atau tambahkan origin ke `allowed_domains` + `frame-ancestors` |
| `Guest user cannot modify chart payload` | Tamu memuat ulang payload chart | Sudah ditangani `CustomSecurityManager`; bila muncul lagi, cek `GUEST_ROLE_NAME` |
| `Invalid decryption key` | `SUPERSET_SECRET_KEY` berubah | Kembalikan key lama di `apache/.env.docker` |
| Data terlihat "bergeser 7 jam" | `tanggal_jam` (WIB) vs `waktu_mulai_tatap_muka` (UTC) | Selalu filter pada `tanggal_jam`, bukan kolom waktu lain |

---

## Lampiran — perintah cepat

```bash
# Jalankan Superset
cd apache && docker compose up -d --build

# Masuk ke container
docker compose exec superset bash

# Jalankan script provisioning di dalam container
python /app/add_pimpinan_charts.py
python /app/add_triwulan_filter.py
python /app/fix_dashboard_layouts.py
python /app/add_jenis_data_filter.py

# Verifikasi embed + RLS dari host
python provision_superset.py --check-only

# Dump metadata (dataset, chart, layout) dari host
python -c "import sqlite3;c=sqlite3.connect('superset-data/superset.db');\
print(list(c.execute('select id,table_name from tables')));\
print(list(c.execute('select id,slice_name,viz_type from slices')))"

# Buka Superset
http://localhost:8088   # admin / admin
```
