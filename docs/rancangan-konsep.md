# SIMRS DIKOM - Pemeriksaan Mata Pandang

Rancangan modul konektor mandiri: konsep UI/UX, skema MySQL, arsitektur, kontrak JSON, dan daftar fungsi.

Repo: `https://github.com/icaluwu/SIMRS-DIKOM-Mata-Pandang` (kosong saat rancangan dibuat).

---

## 1. Ringkasan & Ruang Lingkup

Modul ini adalah *standalone connector* yang menerima file hasil pemeriksaan dari dua alat diagnostik mata, mengekstrak angka klinis secara otomatis (*auto-fill*), lalu menyajikannya ke dokter untuk verifikasi. Modul tidak menyimpan data master pasien sendiri; identitas pasien diambil dari No. RM (`patient_mrn`) dan opsional dicocokkan ke tabel `patients` milik SIMRS penuh.

| Alat | Modality | Driver | Jalur integrasi |
|---|---|---|---|
| Heidelberg Engineering Spectralis OCT (RNFL Single Exam Report OU) | `OCT_RNFL` | `heidelberg_oct` | HEYEX export PDF/JPG ke Shared Folder -> watcher Windows 11 |
| Zeiss Humphrey Field Analyzer 3 (Central 24-2 Threshold) | `VISUAL_FIELD` | `zeiss_hfa` | Virtual PDF Printer / Export ke folder pantau -> watcher; atau upload manual |

Prinsip desain: **Hybrid Relasional + JSON**. Kolom relasional untuk data yang difilter/dilacak (status, pasien, waktu, modality, klasifikasi, flag reliabilitas); kolom JSON untuk angka klinis yang bentuknya berbeda antar merek alat. Penambahan merek baru (Oculus, Haag-Streit Octopus) cukup menambah `schema_driver` + parser baru, tanpa migrasi tabel.

### 1.1 Tech Stack

- Laravel 13, PHP 8.5 (Backed Enum, Readonly Class, typed properties, `match`).
- MySQL 8 (kolom `json`, index komposit).
- Tailwind CSS + Blade + Alpine.js.
  - **Pilihan UI:** Blade + Alpine.js, bukan Livewire/Inertia. Halaman hanya dua (dashboard & viewer) dan form verifikasi butuh kontrol penuh atas viewer PDF (zoom/rotate) di DOM yang sama. Tanpa dependency JS build tambahan, paling ringan untuk modul standalone, dan view Blade bisa disalin langsung ke repo SIMRS penuh (Inertia/Livewire tidak perlu dibongkar). Jika nanti butuh reaktivitas form lebih kompleks, form kanan bisa ditingkatkan ke Livewire tanpa mengubah backend.
- PDF text extraction: `smalot/pdfparser` (satu dependency composer; PDF hasil HEYEX/Zeiss adalah PDF berbasis teks).
- Auth API watcher: Bearer token statis (`config('eye.connector_token')`), timing-safe compare. Di repo penuh dapat diganti Laravel Sanctum.
- Queue: database/redis driver; parsing berjalan di `ProcessEyeScanJob`.

---

## 2. Arsitektur & Alur Data End-to-End

```text
+---------------------------+          +---------------------------+
| PC Windows 11 (Ruang Alat)|          | Server SIMRS DIKOM (Laravel 13)
|                           |          |                           |
|  Heidelberg HEYEX         |          |  POST /api/eye-scans/ingest
|    -> export PDF/JPG      |  HTTPS   |        |                  |
|    -> Shared Folder ------+--------->|  EyeIngestController::receive()
|                           |  Bearer  |        | validate + hash  |
|  Zeiss HFA 3 (tanpa DICOM)|  token   |        | store private    |
|    -> Virtual PDF Printer |          |        v                  |
|    -> folder pantau ------+--------->|  MySQL: eye_diagnostic_exams
|    (atau upload manual)   |          |        (status=draft, parsed_at=NULL)
|                           |          |        | dispatch          |
|  watch-export.ps1         |          |        v                  |
|    polling folder tiap 5s |          |  Queue: ProcessEyeScanJob |
|    POST multipart         |          |        | extract text     |
+---------------------------+          |        v                  |
                                       |  EyeParserRegistry
                                       |    |-- HeidelbergOctParser
                                       |    |-- ZeissHfaParser
                                       |        |                   |
                                       |        v                   |
                                       |  EyeExamPayload (DTO)      |
                                       |  match patient_mrn -> patient_id
                                       |        |                   |
                                       |        v                   |
                                       |  UPDATE exam: metrics_od/os,
                                       |  asymmetry_data, classifications,
                                       |  is_low_reliability, status:
                                       |    draft | needs_review | failed
                                       |        |                   |
                                       |        v                   |
                                       |  UI Dashboard (Blade + Alpine)
                                       |    -> Verifikasi Dokter
                                       |       viewer PDF | form autofill
                                       |       simpan koreksi -> verify
                                       |       status=verified
+---------------------------+          +---------------------------+
```

### 2.1 Alur Data Detail

1. **Alat -> Folder.** Operator alat mengekspor hasil. HEYEX: ikon Export/save PDF ke folder bersama (SMB share). Zeiss: print ke *Virtual PDF Printer* (mis. "PDF24"/"Microsoft Print to PDF" dengan output folder tetap) atau export PDF. Nama file disarankan diawali No. RM, mis. `123456_OCT_20261229.pdf`.
2. **Watcher Windows 11.** `watch-export.ps1` polling tiap 5 detik (lebih andal daripada `FileSystemWatcher` untuk file yang ditulis bertahap, karena SMB). File dianggap siap jika ukuran > 0 dan `LastWriteTime` lebih tua dari interval. Script mengekstrak No. RM dari nama file (opsional), lalu `POST /api/eye-scans/ingest` multipart (`file`, `device`, `patient_mrn`, `exam_at`, `notes`). Sukses -> dipindah ke `_processed`; gagal setelah 5 percobaan -> `_failed`.
3. **API ingest.** Validasi token, ukuran file (maks 20 MB), MIME (`pdf,jpg,jpeg,png,txt`), device aktif. Hitung SHA-256 file: duplikat (retry watcher) mengembalikan record yang sudah ada (`200 duplicate`). File disimpan di disk privat (`storage/app/private/eye-reports/YYYY/MM/`). Record `eye_diagnostic_exams` dibuat dengan `status=draft`, `parsed_at=null`, kolom metrik kosong, lalu `ProcessEyeScanJob` di-dispatch setelah transaksi commit. Respons `202 Accepted`.
4. **Queue job.** Ambil teks PDF (smalot/pdfparser) atau isi `.txt`. Pilih parser dari `medical_devices.schema_driver` lewat `EyeParserRegistry`. Parser mengembalikan `EyeExamPayload` (readonly DTO). Job mencocokkan `patient_mrn` ke tabel `patients` (bila model pasien dikonfigurasi), menulis metrik JSON + klasifikasi + flag reliabilitas. Status akhir: `needs_review` bila low reliability / ada warning parser / pasien belum ketemu / tidak ada angka terbaca; `draft` bila bersih; `failed` bila teks tidak bisa dibaca atau parser melempar error.
5. **Dashboard.** Petugas/dokter melihat antrean. Filter modality/status/rentang tanggal/pencarian RM. Badge kuning untuk `needs_review`, hijau untuk `verified`, abu untuk draft, merah untuk `failed`. Indikator peringatan kualitas tampil langsung di baris (mis. `FN 41%`, `Q 12`, `Seg unconfirmed`).
6. **Verifikasi dokter.** Halaman *side-by-side*: kiri PDF asli (zoom/rotate, dirender via `<iframe>`/`<embed>` atau `pdf.js`; endpoint file privat memakai signed URL berumur pendek), kanan form autofill berdasarkan `fields()` parser. Dokter boleh mengoreksi angka, menulis interpretasi, lalu klik **Verify**. Sistem menolak verify bila `parsed_at=null` atau sudah verified; bila `is_low_reliability=true` wajib centang konfirmasi telaah. `verified_by`, `verified_at`, `status=verified` tersimpan; record terkunci dari edit.
7. **Integrasi SIMRS penuh.** `patient_id` dan `encounter_id` sudah tersedia di tabel (nullable). Job mengisi `patient_id` otomatis lewat konfigurasi model pasien. Repo penuh cukup menyalin migration, model, enum, DTO, parser, job, controller, policy, route; tambahkan link dari modul poliklinik mata memakai `patient_id`/`encounter_id`.

### 2.2 Keputusan Arsitektur

- **Parsing di queue, bukan di request API** — file 1-5 MB dan PDF parsing bisa memakan 1-3 detik; watcher tidak boleh timeout, API cukup 202.
- **Idempotensi lewat `file_hash` unik** — retry watcher/upload ganda tidak membuat data rangkap.
- **Tidak ada status "parsing" terpisah** — `parsed_at = NULL` berarti masih diproses/dalam antrean; UI menampilkan "Memproses...".
- **`metrics_od`/`metrics_os` JSON** — bentuk angka berbeda antar alat; kolom yang dipakai untuk filter/statistik tetap kolom nyata.
- **Parser membaca teks, bukan OCR** — PDF keluaran HEYEX dan Virtual Printer Zeiss berbasis teks. Untuk upload JPG hasil scan alat, job menandai `needs_review` dengan `parse_error` = OCR belum tersedia (upgrade path: Tesseract / vision model di `EyeTextExtractor`).
- **Regex per versi template** — tiap versi HEYEX/Zeiss dapat mengubah tata letak teks. Parser menyimpan daftar pola bervarian; tambahkan varian saat menemukan template baru, dan simpan `parser_version` di log. Wajib uji dengan sampel PDF nyata dari rumah sakit sebelum go-live.

---

## 3. Konsep Desain UI/UX (Tema RSPAD Gatot Soebroto)

### 3.1 Palet Warna

| Peran | Hex | Pemakaian |
|---|---|---|
| Primary | `#1B4332` | Navbar, sidebar, tombol primer, heading |
| Primary dark | `#14532D` | Hover/active tombol primer, sidebar active |
| Secondary | `#2D6A4F` | Hover link, border fokus, header card |
| Accent medis | `#40916C` | Badge normal, progress, highlight |
| Background | `#F8FAF9` | Latar halaman |
| Surface | `#FFFFFF` | Card, panel form, modal |
| Border | `#E2E8F0` | Garis pemisah, input |
| Text primary | `#0F172A` | Teks utama |
| Text muted | `#64748B` | Label, keterangan |
| Sukses | `#16A34A` | `Within Normal Limits (>5%)`, `Verified`, reliabilitas baik |
| Warning | `#D97706` | `Borderline (<5%)`, `Draft`, `Needs Review` |
| Danger | `#DC2626` | `Outside Normal Limits (<1%)`, `Low Test Reliability`, `Segmentation unconfirmed`, `Failed` |

Turunan badge: background 10% opacity + border 30% opacity + text warna penuh (mis. `bg-amber-50 text-amber-700 border-amber-200`).

### 3.2 Tipografi & Satuan

- Sans: **Inter** (system fallback `ui-sans-serif`). Heading 20/16px semibold; body 14px.
- Monospace: **JetBrains Mono** untuk semua angka klinis, No. RM, ID exam, timestamp; angka pakai `tabular-nums` agar kolom sejajar.
- Satuan selalu menempel dengan spasi tipis: `93 µm`, `−2.34 dB`, `98%`, `4%`. Gunakan minus tipografis (`−`) di tampilan; data tetap `-`.

### 3.3 Komponen Kunci

- **Status pill**: Draft (abu), Needs Review (amber), Verified (hijau), Failed (merah); ikon kecil (titik/centang/segitiga).
- **Badge klasifikasi**: Normal = hijau, Borderline = amber, Outside = merah; teks asli alat di tooltip (`Within Normal Limits`, dst.).
- **Warning chip**: `Q 12 < 15`, `FN 41% > 33%`, `Segmentation unconfirmed`, `Pasien belum cocok`. Warna merah, selalu tampil di baris antrean dan header form.
- **Nilai abnormal**: sel form berisi angka di-highlight merah bila klasifikasi outside; input tetap bisa diedit.
- **Focus state**: ring 2px `#40916C`; semua tombol/input punya label.

### 3.4 Wireframe Dashboard Antrean Scan

```text
+------------------------------------------------------------------------------------+
| [Logo] SIMRS DIKOM - Pemeriksaan Mata Pandang         dr. Andi (Dokter)  [Keluar]  |  <- #1B4332
+----------------+-------------------------------------------------------------------+
|  [Dashboard]   |  Antrean Hasil Pemeriksaan                     [+ Upload Manual]  |
|  Verifikasi    |  +----------------+  +----------------+  +----------------+        |
|  Perangkat     |  | Perlu Review 3 |  | Draft Autofill |  | Terverifikasi  |        |
|  Pengaturan    |  | (amber)        |  | 5              |  | 18             |        |
+----------------+  +----------------+  +----------------+  +----------------+        |
|                |  [Semua Modality v] [Semua Status v] [Dari tgl] [s/d tgl] [Cari RM]|
|                |  +------------------------------------------------------------+  |
|                |  | Modality | Pasien (RM) | Alat          | Klasifikasi |     |  |
|                |  | Status   | Waktu       | Peringatan Q  | Aksi        |     |  |
|                |  +------------------------------------------------------------+  |
|                |  | [OCT]    | Siti (123456)| Spectralis    | OD Normal   |     |  |
|                |  | DRAFT    | 29-12 09:12 | Q 31 (OK)     | [Lihat]     |     |  |
|                |  +------------------------------------------------------------+  |
|                |  | [HFA]    | Budi (778899)| HFA 3 24-2    | OS Outside  |     |  |
|                |  | REVIEW   | 29-12 09:20 | FN 41% > 33%  | [Verifikasi]|     |  |
|                |  +------------------------------------------------------------+  |
|                |  | [OCT]    | Ani (445566) | Spectralis    | OD Border.. |     |  |
|                |  | REVIEW   | 29-12 09:40 | Seg unconfirmed| [Verifikasi]|     |  |
|                |  +------------------------------------------------------------+  |
|                |  Menampilkan 1-20 dari 26                         [<] 1 2 [>]      |
+----------------+-------------------------------------------------------------------+
```

Keterangan:
- Kartu ringkasan hanya hitungan dari query status yang sama (tanpa API tambahan).
- Modality pill: `OCT_RNFL` hijau tua outline; `VISUAL_FIELD` biru-abu outline.
- Baris `needs_review` punya garis kiri amber 3px; `failed` garis kiri merah.
- Mobile/tablet: kartu ringkasan 1 kolom, tabel berubah jadi daftar kartu (modality + pasien + status + warning), filter dalam satu baris scroll horizontal.

### 3.5 Wireframe Halaman Verifikasi (Side-by-Side Viewer)

```text
+------------------------------------------------------------------------------------+
| <- Kembali ke Antrean  |  Verifikasi Hasil: Siti Aminah - 123456 - OCT RNFL       |
| Status: [NEEDS REVIEW]  Peringatan: [Q 12 < 15] [Segmentation unconfirmed]         |
+---------------------------------------------------+--------------------------------+
|  DOKUMEN ASLI (50%)                                |  FORM TER-AUTOFILL (50%)       |
|  +---------------------------------------------+   |  [x] Kualitas & Reliabilitas   |
|  |  [ - ] [ 100% ] [ + ] [ Rotasi 90 ]          |   |  Quality Score (Q)  [ 12 ]     |
|  |                                              |   |  Global RNFL (G)    [ 71 µm]  |
|  |          (halaman PDF / gambar)              |   |  Segmentation unconfirmed [ ]  |
|  |                                              |   |                                |
|  |                                              |   |  [x] Sektor Kuadran            |
|  |                                              |   |  S [112] I [104] N [71] T [63] |
|  |                                              |   |                                |
|  |                                              |   |  [x] 6 Region                  |
|  |                                              |   |  TS [128] NS [98] NI [104]     |
|  |                                              |   |  TI [88]  N [71]  T [63]      |
|  |                                              |   |  Klasifikasi OD: (Outside v)   |
|  |                                              |   |  Klasifikasi OS: (Normal v)    |
|  +---------------------------------------------+   |  ----------------------------  |
|  [Tab: Hal 1] [Buka di tab baru] [Unduh]           |  [x] Metrik Kontralateral (OS) |
|                                                    |  ----------------------------  |
|                                                    |  Interpretasi Dokter           |
|                                                    |  +---------------------------+ |
|                                                    |  | ...                       | |
|                                                    |  +---------------------------+ |
|                                                    |  [ ] Saya sudah menelaah       |
|                                                    |      peringatan reliabilitas   |
|                                                    |  [ Simpan Koreksi ] [ Verifikasi ]
+---------------------------------------------------+--------------------------------+
```

Catatan UX:
- Viewer memakai `<iframe src="{{ signed report url }}">` (native PDF viewer Edge/Chrome sudah punya zoom/scroll); tombol zoom/rotate kustom menampilkan toolbar overlay untuk gambar atau PDF lewat parameter `#page`/CSS transform. Untuk kontrol lebih jauh (zoom sinkron dua panel) upgrade ke `pdf.js`; tidak perlu di v1.
- Form kanan dibangun dinamis dari `fields()` parser: list `{key, label, unit, type, group, options}` dirender loop Blade; nilai diambil dari `data_get($exam->metrics_od, $key)`.
- Peringatan di header selalu terlihat saat scroll (sticky).
- Selisih antar mata (`asymmetry_data`) ditampilkan kecil di bawah grup kuadran: `Δ OD−OS: G −4 µm`.
- Setelah verifikasi sukses: redirect ke `show` mode baca (semua input disabled, badge hijau Verified, nama dokter + waktu).
- Responsif: tablet lanskap tetap 50/50; tablet potret/mobile viewer jadi tab "Dokumen" / "Form".
- Aksesibilitas: kontras teks minimal AA pada semua badge, label eksplisit, tombol punya area klik 40px, fokus terlihat, error validasi diumumkan `aria-live`.

---

## 4. Skema Database MySQL

### 4.1 ERD Ringkas

```text
patients (SIMRS penuh) 1 --- n eye_diagnostic_exams n --- 1 medical_devices
encounters (SIMRS penuh) 1 --- n eye_diagnostic_exams
users 1 --- n eye_diagnostic_exams (verified_by)
```

Modul standalone tetap jalan tanpa tabel `patients` (foreign key dibuat kondisional di migration; `patient_mrn` disimpan langsung).

### 4.2 `medical_devices` (master alat)

| Kolom | Tipe | Null | Keterangan |
|---|---|---|---|
| id | BIGINT UNSIGNED PK AI | no | |
| name | VARCHAR(100) | no | mis. "Spectralis OCT Ruang 1" |
| modality_type | VARCHAR(32) | no | `OCT_RNFL` / `VISUAL_FIELD`, index |
| brand | VARCHAR(64) | no | Heidelberg / Zeiss |
| model | VARCHAR(64) | no | Spectralis / HFA 3 |
| schema_driver | VARCHAR(64) | no | `heidelberg_oct` / `zeiss_hfa`, index |
| ae_title | VARCHAR(64) | yes | placeholder DICOM (HEYEX/Zeiss tanpa lisensi DICOM tidak dipakai) |
| is_active | TINYINT(1) | no | default 1 |
| created_at, updated_at | TIMESTAMP | yes | |

Contoh seed: (Spectralis OCT, `OCT_RNFL`, Heidelberg, Spectralis, `heidelberg_oct`, `HEYEX_OCT`, 1), (HFA 3, `VISUAL_FIELD`, Zeiss, HFA 3, `zeiss_hfa`, null, 1).

### 4.3 `eye_diagnostic_exams` (header + hasil JSON)

| Kolom | Tipe | Null | Keterangan |
|---|---|---|---|
| id | BIGINT UNSIGNED PK AI | no | |
| patient_id | BIGINT UNSIGNED | yes | FK `patients(id)` on delete null; diisi job bila cocok |
| encounter_id | BIGINT UNSIGNED | yes | FK `encounters(id)` opsional, dari request / integrasi penuh |
| medical_device_id | BIGINT UNSIGNED | no | FK `medical_devices(id)` restrict |
| modality_type | VARCHAR(32) | no | denormalisasi `modality_type` alat untuk filter cepat, index |
| laterality | VARCHAR(2) | no | `OU` / `OD` / `OS`, default `OU` |
| patient_mrn | VARCHAR(32) | yes | No. RM dari nama file/upload/teks; index |
| patient_name | VARCHAR(120) | yes | opsional, dari SIMRS saat match / isi manual |
| exam_at | DATETIME | yes | waktu pemeriksaan (dari parameter atau metadata file), index |
| classification_od | VARCHAR(16) | yes | `normal` / `borderline` / `outside` / null |
| classification_os | VARCHAR(16) | yes | idem |
| is_low_reliability | TINYINT(1) | no | default 0, index |
| metrics_od | JSON | yes | kontrak bagian 5 |
| metrics_os | JSON | yes | kontrak bagian 5 |
| asymmetry_data | JSON | yes | kontrak bagian 5 |
| report_file_path | VARCHAR(255) | no | path relatif di disk privat |
| file_hash | CHAR(64) | yes | SHA-256 file, UNIQUE (idempotensi) |
| technician_notes | TEXT | yes | catatan teknisi / `Comments` alat / catatan upload |
| doctor_interpretation | TEXT | yes | kesimpulan dokter |
| status | VARCHAR(24) | no | `draft` / `needs_review` / `verified` / `failed`, default `draft`, index |
| parsed_at | TIMESTAMP | yes | null = belum diproses; terisi = job selesai (sukses/gagal) |
| parse_error | TEXT | yes | alasan gagal/peringatan ekstraksi |
| verified_by | BIGINT UNSIGNED | yes | FK `users(id)` nullOnDelete |
| verified_at | TIMESTAMP | yes | |
| created_at, updated_at | TIMESTAMP | yes | |

Index komposit: `(status, exam_at)`, `(modality_type, exam_at)`, `(patient_mrn, exam_at)`, `(is_low_reliability)`.

Aturan transisi status:

```text
receive()            -> draft (parsed_at NULL)
job selesai bersih   -> draft
job ada warning/low  -> needs_review
job gagal            -> failed
update()             -> status tetap (selama != verified)
verify()             -> verified (final, terkunci)
```

---

## 5. Kontrak JSON Payload

Semua nilai angka adalah number (bukan string) atau `null` bila tidak terbaca. Kunci stabil; penambahan kunci baru bersifat aditif. Titik desimal `.`; tampilan lokal boleh menampilkan koma.

### 5.1 `metrics_od` / `metrics_os` — `heidelberg_oct`

```json
{
  "quality_score": 31,
  "global_rnfl_um": 93,
  "quadrants_um": { "S": 118, "I": 112, "N": 74, "T": 62 },
  "six_regions_um": { "TS": 130, "NS": 101, "NI": 89, "TI": 90, "N": 74, "T": 62 },
  "segmentation_unconfirmed": false,
  "warnings": []
}
```

| Kunci | Tipe | Satuan | Keterangan |
|---|---|---|---|
| quality_score | int\|null | - | `Quality Score (Q)` |
| global_rnfl_um | number\|null | µm | `Global RNFL (G)` |
| quadrants_um.S/I/N/T | number\|null | µm | 4 kuadran (Superior, Inferior, Nasal, Temporal) |
| six_regions_um.TS/NS/NI/TI/N/T | number\|null | µm | 6 region |
| segmentation_unconfirmed | bool | - | true bila teks memuat peringatan segmentasi belum dikonfirmasi |
| warnings | string[] | - | `quality_below_min`, `quality_not_found`, `segmentation_unconfirmed` |

`classification_od` / `classification_os` diisi dari teks klasifikasi per mata. Bila laporan tidak memecah OD/OS, nilai satu mata dipakai untuk keduanya dan `laterality = OU`.

### 5.2 `metrics_od` / `metrics_os` — `zeiss_hfa`

Hanya mata yang diperiksa terisi; sisi lain `null` (single field analysis).

```json
{
  "strategy": "SITA Standard",
  "stimulus": "III, White",
  "duration_seconds": 332,
  "rx": "+1.50 DS -0.50 DC x 180",
  "reliability": {
    "fixation_losses": "2/15",
    "fixation_losses_pct": 13.3,
    "false_pos_pct": 4.0,
    "false_neg_pct": 7.0,
    "flags": []
  },
  "indices": {
    "ght_label": "Within Normal Limits",
    "vfi_pct": 98.0,
    "md_db": -2.34,
    "md_p_value": "P<5%",
    "psd_db": 2.11,
    "psd_p_value": "P<2%"
  },
  "warnings": []
}
```

| Kunci | Tipe | Satuan | Keterangan |
|---|---|---|---|
| strategy | string\|null | - | `SITA Standard` / `SITA Fast` / `SITA Faster` / `Full Threshold` |
| stimulus | string\|null | - | mis. `III, White` |
| duration_seconds | int\|null | detik | `Test Duration mm:ss` dikonversi |
| rx | string\|null | - | resep koreksi saat tes, teks asli |
| reliability.fixation_losses | string\|null | - | teks asli `n/total` |
| reliability.fixation_losses_pct | number\|null | % | persen; dihitung dari n/total bila tidak tercetak |
| reliability.false_pos_pct | number\|null | % | `False POS Errors` |
| reliability.false_neg_pct | number\|null | % | `False NEG Errors` |
| reliability.flags | string[] | - | `fixation_losses_gt_20`, `false_pos_gt_15`, `false_neg_gt_33`, `reliability_data_missing` |
| indices.ght_label | string\|null | - | teks asli GHT |
| indices.vfi_pct | number\|null | % | Visual Field Index |
| indices.md_db | number\|null | dB | Mean Deviation (negatif = depresi) |
| indices.md_p_value | string\|null | - | teks P asli, mis. `P<5%` |
| indices.psd_db | number\|null | dB | Pattern Standard Deviation |
| indices.psd_p_value | string\|null | - | |
| warnings | string[] | - | sama dengan `reliability.flags` untuk kemudahan badge |

Threshold reliabilitas default (dapat diubah di `config/eye.php`): FL > 20%, FP > 15%, FN > 33%. Satu flag terpicu -> `is_low_reliability = true`, status `needs_review`.

### 5.3 `asymmetry_data` (OCT)

```json
{
  "global_rnfl_diff_um": -4.0,
  "quadrant_diff_um": { "S": -6.0, "I": 2.0, "N": -5.0, "T": 3.0 },
  "six_region_diff_um": { "TS": -8.0, "NS": -3.0, "NI": -5.0, "TI": 1.0, "N": -5.0, "T": 3.0 },
  "computed": true
}
```

Konvensi: `OD - OS`. Nilai null bila salah satu mata tidak punya angka. `computed=false` bila tidak lengkap. HFA single-eye: `asymmetry_data = null` (atau `{ "computed": false }`).

### 5.4 API `POST /api/eye-scans/ingest`

Request: `multipart/form-data`

| Field | Wajib | Tipe | Keterangan |
|---|---|---|---|
| device | ya* | string | `schema_driver` (mis. `heidelberg_oct`) |
| device_id | ya* | integer | alternatif: ID `medical_devices` (salah satu dari device/device_id) |
| file | ya | file | pdf/jpg/jpeg/png/txt, maks 20 MB |
| patient_mrn | tidak | string(32) | No. RM |
| exam_at | tidak | date | ISO-8601; default `now()` |
| notes | tidak | string(2000) | catatan teknisi |

Header: `Authorization: Bearer <token>`, `Accept: application/json`.

Respons sukses `202`:

```json
{ "id": 101, "status": "draft", "parsed": false, "duplicate": false, "message": "File diterima, parsing dijadwalkan." }
```

Duplikat `200`:

```json
{ "id": 101, "status": "draft", "parsed": false, "duplicate": true, "message": "File sudah pernah diterima." }
```

Error: `401` token salah; `422` validasi (mis. device tidak aktif, mime ditolak); `413` file terlalu besar.

`show` JSON (dipakai viewer / polling status):

```json
{
  "id": 101,
  "status": "needs_review",
  "modality_type": "OCT_RNFL",
  "laterality": "OU",
  "exam_at": "2026-12-29T09:12:00+07:00",
  "is_low_reliability": true,
  "classification_od": "outside",
  "classification_os": "normal",
  "metrics_od": { "...": "..." },
  "metrics_os": { "...": "..." },
  "asymmetry_data": { "...": "..." },
  "warnings": ["quality_below_min", "segmentation_unconfirmed"],
  "report_url": "/eye-exams/101/report?expires=...&signature=...",
  "verified_by": null,
  "verified_at": null
}
```

---

## 6. Daftar Fungsi & Alur Data

### 6.1 `EyeIngestController::receive()`

Endpoint tunggal `POST /api/eye-scans/ingest` untuk watcher maupun upload manual.

Alur: cek token Bearer (`hash_equals`) -> validasi field + file -> resolusi device (aktif) -> hitung `hash_file('sha256')` -> cek `file_hash` unik; bila ada kembalikan `200 duplicate` -> simpan file di disk privat -> insert record `draft` -> dispatch `ProcessEyeScanJob` (setelah commit) -> `202`.

Edge: dua request identik bersamaan dapat lolos cek hash; unique index `file_hash` menangkap, controller menangkap `UniqueConstraintViolationException`, ambil record yang ada, kembalikan `200 duplicate`. File yatim di disk dihapus bila insert gagal.

### 6.2 `ProcessEyeScanJob`

Queue job (`ShouldQueue`, `tries=3`, `backoff=10s`, `timeout=120`).

Alur: muat exam + device -> keluar bila `parsed_at` sudah terisi (idempoten) -> ekstrak teks (`EyeTextExtractor`: PDF -> smalot, txt -> file_get_contents, gambar -> tandai gagal OCR) -> `EyeParserRegistry::for(schema_driver)->parse($text)` -> `EyeExamPayload` -> cocokkan `patient_mrn` ke model pasien (konfigurasi `eye.patient.model`, `eye.patient.mrn_column`; nullable bila tak ada) -> isi kolom klasifikasi, `metrics_od/os`, `asymmetry_data`, `is_low_reliability`, `technician_notes` (gabung notes request + `Comments` alat) -> `parsed_at=now()` -> tentukan status (`needs_review` bila low reliability / ada warning / pasien belum tertaut / tidak ada angka; selain itu `draft`). Error ekstraksi/parser ditangkap -> `status=failed`, `parse_error` diisi (tanpa rethrow agar tidak retry sia-sia untuk kegagalan permanen). Log terstruktur `Log::warning`.

### 6.3 `HeidelbergOctParser::parse()`

Input teks PDF RNFL Single Exam Report OU. Langkah:
1. Normalisasi teks (NBSP, spasi ganda, baris).
2. Pisah bagian per mata (`OD:` / `OS:` di awal baris). Tanpa penanda -> satu blok dipakai untuk OD dan OS (`laterality=OU`).
3. Per mata ekstrak: `Q` (Quality Score), `G` (Global RNFL), kuadran `S/I/N/T`, 6-region `TS/NS/NI/TI/N/T`, teks klasifikasi -> normal/borderline/outside, penanda `Segmentation unconfirmed`.
4. Warning: `quality_below_min` (Q < `min_quality_score`, default 15), `quality_not_found`, `segmentation_unconfirmed`.
5. `is_low_reliability` true bila warning kualitas/segmentasi ada.
6. Bangun `asymmetry_data` = `OD - OS` untuk nilai global/kuadran/6-region bila kedua mata lengkap.
7. Kembalikan `EyeExamPayload` (modality `OCT_RNFL`).

### 6.4 `ZeissHfaParser::parse()`

Input teks PDF Central 24-2 Threshold (Single Field Analysis). Langkah:
1. Deteksi laterality dari `OD`/`OS`/`OU`; satu mata -> hanya `metrics_od` atau `metrics_os` yang diisi.
2. Ekstrak parameter uji: `Strategy`, `Stimulus`, `Test Duration` (mm:ss -> detik), `Rx`.
3. Ekstrak reliabilitas: `Fixation Losses` (n/total + %; hitung bila tak tercetak), `False POS Errors %`, `False NEG Errors %`.
4. Set flag: `fixation_losses_gt_20`, `false_pos_gt_15`, `false_neg_gt_33` (threshold dari config), `reliability_data_missing` bila ketiganya kosong. Ada flag -> `is_low_reliability=true`.
5. Ekstrak indeks global: `GHT` (label + klasifikasi), `VFI %`, `MD dB` + P, `PSD dB` + P.
6. `Comments` -> `technicianNotes` payload.
7. Klasifikasi: GHT mengandung `within normal` -> normal; `borderline` -> borderline; `outside` / `general reduction` -> outside; lainnya null.
8. Kembalikan `EyeExamPayload` (modality `VISUAL_FIELD`).

### 6.5 `EyeDiagnosticExamController`

- `index()` — daftar + filter (`modality_type`, `status`, `from`, `to`, `q` cari RM/nama, `attention=1` hanya low reliability/needs review). Eager load `device`, paginasi 20 dengan `withQueryString()`. Hitungan kartu ringkasan per status via satu query `groupBy('status')` + hitung `needs_review`.
- `show()` — eager load `device`, `verifier`; kirim `exam`, `fields` (dari `EyeParserRegistry` sesuai driver), `reportUrl` (URL sementara bertanda tangan untuk endpoint `report`), `warnings` (kumpulan warning/flag dari `metrics_od/os`), `asymmetry`. View side-by-side.
- `report()` — streaming file privat dari disk dengan `response()->file()` (hanya untuk user terautentikasi lewat signed URL / policy view).
- `update()` — tolak bila status `verified` (422) atau `parsed_at=null`. Validasi dinamis dari `fields()` parser: `metrics_od.<key>`, `metrics_os.<key>` numeric/string nullable; `classification_od/os` in `normal,borderline,outside` nullable; `doctor_interpretation` teks; `technician_notes`. Nilai baru di-set lewat `Arr::set` ke array metrik (kunci tak dikenal diabaikan), simpan, redirect balik dengan flash. Status tidak diubah; koreksi dicatat lewat `updated_at` (opsional: activity log di repo penuh).
- `verify()` — `Gate::authorize('verify', $exam)`. Tolak bila `parsed_at=null` (masih diproses) atau `failed` atau sudah `verified`. Bila `is_low_reliability` wajib `acknowledge_warnings` accepted. Simpan interpretasi bila dikirim, set `status=verified`, `verified_by=auth()->id()`, `verified_at=now()` dalam transaksi + `lockForUpdate` untuk mencegah verifikasi ganda. Redirect dengan flash sukses.

Policy `EyeDiagnosticExamPolicy::verify`: user role ada di `config('eye.verify_roles')` (default `['doctor','dokter']`) dan exam belum verified.

### 6.6 Watcher `watch-export.ps1` (Windows 11)

Polling loop (default 5 detik) atas dua folder: export HEYEX dan output Virtual PDF Printer Zeiss. Untuk tiap file `.pdf/.jpg/.jpeg/.png` yang stabil (size > 0, `LastWriteTime` lebih tua dari interval): ekstrak No. RM dari nama file via regex opsional -> kirim multipart ke `/api/eye-scans/ingest` memakai `System.Net.Http.HttpClient` (kompatibel PowerShell 5.1, tidak butuh modul eksternal) dengan header Bearer -> sukses/duplikat: pindah ke `_processed`; gagal: hitung di memori, setelah 5 kali pindah ke `_failed`, log ke `watch-export.log`. Didaftarkan lewat Task Scheduler saat startup (`powershell -ExecutionPolicy Bypass -File ... -ApiUrl ... -Token ...`; token sebaiknya dari variabel lingkungan mesin / file terproteksi, bukan argumen terlihat).

### 6.7 Pendukung

| Fungsi | Peran |
|---|---|
| `EyeParserRegistry::for()` | memilih parser dari `schema_driver` |
| `EyeExamPayload` | DTO readonly hasil parse (ui/API netral) |
| `EyeReportParserInterface` | kontrak `modality()`, `parse()`, `fields()` |
| `ParsesReportText` (trait) | normalisasi teks + helper regex |
| `EyeTextExtractor` | PDF/txt/gambar -> teks (titik upgrade OCR) |
| `MedicalDevice`, `EyeDiagnosticExam` | model Eloquent + cast enum/array |
| `EyeDiagnosticExamPolicy` | otorisasi verify |
| `routes`: api `POST /api/eye-scans/ingest`, web resource admin + `report` + `verify` | |

Route web:

```php
Route::middleware(['auth'])->group(function () {
    Route::get('/eye-exams', [EyeDiagnosticExamController::class, 'index'])->name('eye-exams.index');
    Route::get('/eye-exams/{exam}', [EyeDiagnosticExamController::class, 'show'])->name('eye-exams.show');
    Route::get('/eye-exams/{exam}/report', [EyeDiagnosticExamController::class, 'report'])->name('eye-exams.report');
    Route::put('/eye-exams/{exam}', [EyeDiagnosticExamController::class, 'update'])->name('eye-exams.update');
    Route::post('/eye-exams/{exam}/verify', [EyeDiagnosticExamController::class, 'verify'])->name('eye-exams.verify');
});
```

Route API (`routes/api.php`, prefix `/api` otomatis):

```php
Route::post('/eye-scans/ingest', [EyeIngestController::class, 'receive'])->name('api.eye-scans.ingest');
```

---

## 7. Instalasi & Konfigurasi Singkat

1. `composer require smalot/pdfparser`
2. Salin file di `app/`, `database/migrations/`, `config/eye.php`, `routes/`, `windows/`, `tests/`.
3. `.env`: `EYE_CONNECTOR_TOKEN=...`, `EYE_DISK=local`, `EYE_QUEUE_CONNECTION=database`, opsional `EYE_PATIENT_MODEL=App\Models\Patient`, `EYE_PATIENT_MRN_COLUMN=mrn`.
4. `php artisan migrate`; seed `medical_devices` (dua baris di bagian 4.2).
5. `php artisan storage:link` tidak diperlukan (file privat, disajikan controller).
6. Jalankan worker: `php artisan queue:work --queue=default` (supervisor / Task Scheduler).
7. Windows 11: simpan `watch-export.ps1`, set `EYE_INGEST_URL` dan `EYE_INGEST_TOKEN` (machine env), daftarkan scheduled task startup.
8. Validasi: unggah PDF sampel lewat UI upload manual / curl; cek `php tests/parser_check.php` untuk uji regex.

Catatan deployment: folder export HEYEX harus dapat ditulis oleh akun yang menjalankan HEYEX dan dibaca oleh akun watcher; hindari folder jaringan yang di-mount berbeda akun. Jangan arahkan folder `_processed`/`_failed` ke dalam folder yang dipantau (script hanya scan top-level).

---

## 8. Ekstensi: Merek Alat Baru (Oculus, Haag-Streit Octopus)

1. Insert `medical_devices` dengan `schema_driver` baru, mis. `oculus_pentacam`.
2. Buat class `OculusPentacamParser implements EyeReportParserInterface` (parse + fields()).
3. Tambahkan satu cabang `match` di `EyeParserRegistry::for()`.
4. Tambahkan `EyeModality` case bila modality benar-benar baru (mis. `CORNEAL_TOPOGRAPHY`).
5. Tidak ada perubahan tabel/migration. Tidak ada perubahan controller/view — form dinamis mengikuti `fields()`.

Integrasi ke repo SIMRS penuh: salin migration, model, enum, DTO, parser, job, controller, policy, config. Set `eye.patient.model` ke model pasien repo penuh dan `mrn_column` ke kolom No. RM. Simpan `encounter_id` dari modul asal saat membuat record (mis. dari tombol "Buat Pemeriksaan Mata" di encounter, atau update setelah ingest). Ganti token statis dengan Sanctum bila watcher dikelola terpusat.

---

## 9. Daftar File Kode di Repo Ini

| File | Isi |
|---|---|
| `database/migrations/2026_12_29_000001_create_medical_devices_table.php` | migrasi master alat |
| `database/migrations/2026_12_29_000002_create_eye_diagnostic_exams_table.php` | migrasi pemeriksaan + index |
| `app/Enums/EyeModality.php` | enum modality |
| `app/Enums/ExamStatus.php` | enum status |
| `app/Data/EyeExamPayload.php` | readonly DTO hasil parse |
| `app/Contracts/EyeReportParserInterface.php` | kontrak parser |
| `app/Services/Parsers/Concerns/ParsesReportText.php` | helper normalisasi/regex |
| `app/Services/Parsers/HeidelbergOctParser.php` | parser OCT RNFL |
| `app/Services/Parsers/ZeissHfaParser.php` | parser HFA 3 |
| `app/Services/EyeParserRegistry.php` | pemilih parser |
| `app/Services/EyeTextExtractor.php` | PDF/txt/gambar -> teks |
| `app/Models/MedicalDevice.php` | model alat |
| `app/Models/EyeDiagnosticExam.php` | model exam + cast |
| `app/Http/Controllers/Api/EyeIngestController.php` | endpoint ingest |
| `app/Http/Controllers/EyeDiagnosticExamController.php` | index/show/update/verify/report |
| `app/Jobs/ProcessEyeScanJob.php` | job parsing |
| `app/Policies/EyeDiagnosticExamPolicy.php` | otorisasi verify |
| `config/eye.php` | token, threshold, disk, model pasien, role |
| `windows/watch-export.ps1` | watcher Windows 11 |
| `tests/parser_check.php` | self-check parser tanpa framework |

Catatan: regex parser adalah **skeleton awal berbasis template laporan umum**. Wajib diuji dengan PDF asli dari HEYEX dan HFA 3 RS sebelum produksi; tambah varian pola di masing-masing parser bila teks berbeda.
