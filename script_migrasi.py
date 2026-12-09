import pandas as pd
import random
import string

# 1. Baca file Excel asal
file_path = 'temulkpp.xlsx'
df = pd.read_excel(file_path)

# Pastikan kolom tanggal diubah ke format datetime
df['tanggal'] = pd.to_datetime(df['tanggal'])

# 2. Urutkan data berdasarkan agent dan waktu
df['date_only'] = df['tanggal'].dt.date
df = df.sort_values(by=['agent', 'date_only', 'tanggal']).reset_index(drop=True)

sql_statements = []
used_codes = set()

def generate_reservation_code(tgl_str):
    """Format Laravel: RES-YYYYMMDD-XXXX (4 karakter alfanumerik kapital acak unik)"""
    characters = string.ascii_uppercase + string.digits
    while True:
        random_4 = ''.join(random.choices(characters, k=4))
        candidate_code = f"RES-{tgl_str}-{random_4}"
        if candidate_code not in used_codes:
            used_codes.add(candidate_code)
            return candidate_code

# 3. Looping SETIAP BARIS di Excel (1 baris Excel = 1 query INSERT)
total_rows = len(df)
for idx in range(total_rows):
    row_current = df.iloc[idx]
    
    # Ambil waktu mulai dari baris saat ini
    waktu_mulai_str = row_current['tanggal'].strftime('%Y-%m-%d %H:%M:%S')
    
    # Ambil waktu selesai dari baris berikutnya jika agent & tanggalnya sama
    if idx < total_rows - 1:
        row_next = df.iloc[idx + 1]
        if (row_current['agent'] == row_next['agent']) and (row_current['date_only'] == row_next['date_only']):
            waktu_selesai_str = row_next['tanggal'].strftime('%Y-%m-%d %H:%M:%S')
        else:
            waktu_selesai_str = waktu_mulai_str
    else:
        waktu_selesai_str = waktu_mulai_str

    tgl_obj = row_current['tanggal']
    tgl_str = tgl_obj.strftime('%Y%m%d')
    tgl_jam_str = row_current['tanggal'].strftime('%Y-%m-%d %H:%M:%S')
    created_at = pd.Timestamp.now().strftime('%Y-%m-%d %H:%M:%S')
    
    # Generator kode_reservasi unik per baris
    kode_reservasi_unik = generate_reservation_code(tgl_str)
    
    # Sanitasi petik tunggal
    jenis_layanan = str(row_current['jenis_layanan_konsultasi']).replace("'", "''")
    agent_clean = str(row_current['agent']).replace("'", "''")
    status_clean = str(row_current['status']).replace("'", "''")
    tahun_val = row_current['tahun']
    
    # Query Insert
    query = f"""INSERT INTO `reservations` (
    `nama_lengkap`, `jabatan`, `asal_pt`, `jenis_layanan`, `detail_keperluan`, 
    `lampiran`, `tanggal_jam`, `tahun`, `kode_reservasi`, `status`, 
    `source`, `source_agent_name`, `source_row`, `import_hash`, `checked_in_at`, 
    `created_at`, `updated_at`, `agent_id`, `waktu_mulai_tatap_muka`, `waktu_selesai_tatap_muka`, 
    `catatan_tatap_muka`, `rating`, `rating_comment`, `rated_at`
) VALUES (
    'Data Historis LKPP', 'Data Historis', 'LKPP', '{jenis_layanan}', '{jenis_layanan}', 
    NULL, '{tgl_jam_str}', {tahun_val}, '{kode_reservasi_unik}', '{status_clean}', 
    'EXCEL_IMPORT', '{agent_clean}', {idx + 1}, NULL, '{tgl_jam_str}', 
    '{created_at}', '{created_at}', NULL, '{waktu_mulai_str}', '{waktu_selesai_str}', 
    NULL, NULL, NULL, NULL
);"""
    sql_statements.append(query)

# 4. Simpan ke file SQL
output_file = 'data_temulkpp_clean.sql'
with open(output_file, 'w', encoding='utf-8') as f:
    f.write('\n'.join(sql_statements))

print(f"Berhasil! File SQL disimpan sebagai '{output_file}'. Total insert query: {len(sql_statements)}")