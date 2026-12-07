# Panduan Live Demo End-to-End, Simulasi Error & Penanganan Masalah — CIDP Dry Port

Dokumen ini adalah skenario demonstrasi operasional lengkap sekaligus **panduan lengkap simulasi gangguan/error, interlock proteksi, dan cara mengatasinya** yang selaras dengan aplikasi bersih terbaru (**7 Tahap + Depo Kosong**), [`PANDUAN_MASTER_PRESENTASI_FINAL_CIDP.md`](PANDUAN_MASTER_PRESENTASI_FINAL_CIDP.md), [`STATUS_IMPLEMENTASI.md`](STATUS_IMPLEMENTASI.md), dan [`TABEL_ASUMSI_DEMO.md`](TABEL_ASUMSI_DEMO.md).

> **Catatan Kejujuran Akademik:** Seluruh aturan bisnis, validasi barcode Gate IN/OUT 1x, interlock alat berat/Reefer/Bea Cukai/Billing, antrean DLQ, milestone truk, tagihan faktur otomatis, dan histori event tersimpan nyata di **MySQL** (lokal XAMPP & InfinityFree), sedangkan perangkat keras fisik lapangan dan sistem eksternal produksi (`CEISA 4.0`, `PT KAI`, `Odoo Cloud`) direpresentasikan lewat antarmuka web prototipe.

---

## 1. Persiapan Sebelum Demo (30 Detik)

1. Pastikan **Apache** dan **MySQL** di XAMPP dalam status **Running** (atau gunakan URL live hosting **InfinityFree** bila demo daring).
2. Buka portal dan klik **`Masuk Portal`**, login menggunakan **`admin@cidp.ac.id` / `admin123`**.
3. *(Disarankan)* Buka **`Dashboard & KPI`** di tab 1 dan **`Peta 3D (Live)`** di tab 2 agar penguji dapat melihat perubahan posisi kontainer dan status alert 3D secara langsung.

---

## 2. Alur Operasional Normal (End-to-End 7 Tahap + Jalur Khusus)

### A. Jalur Utama FCL (`MSKU9182374` / Booking Baru)
1. **Control Tower (`Dashboard & KPI` & `Peta 3D (Live)`):**
   * Tunjukkan KPI utama, **Pita Alur 7 Tahap**, **`Pusat Pengecualian Operasional`** *(banner kuning/merah pengumpul seluruh masalah aktif)*, serta **Inspeksi Slot Live 3D (`KOSONG` vs `TERISI`)**.
2. **Tahap 1 — `Pre-Advice & Booking`:**
   * Daftarkan booking baru pada **`Registrasi Pre-Advice / Booking`** (`3.1 Inbound Impor`, `3.2 Outbound Ekspor`, atau `3.3 Empty Return`).
   * Klik ikon **Barcode** pada baris untuk memperlihatkan **Tiket Barcode Gate Pass** + timestamp WIB, lalu klik **`Scan Gate-In ->`**.
3. **Tahap 2A — `Gate & EIR Digital` (`Kamera Barcode Gate-In`):**
   * Di panel **`Pemindai Kamera Barcode / QR Gate-In & Gate-Out`**, pastikan mode **`Gate-In (Masuk)`** aktif pada lajur **`IN-01..06`**.
   * Pindai barcode tiket via kamera/foto/input scanner -> Gate-In sukses `1x`, EIR masuk tercatat, tiket otomatis terkunci dari scan masuk ulang (**anti-double scan**), dan biaya **`[SRV-GATE-IN]` (`Rp 50.000 + PPN`)** otomatis berstatus **`PAID`** untuk Odoo. *(Panel trigger manual disembunyikan terlipat khusus keadaan darurat kamera rusak)*.
   * Buka **`Milestone Truk`** *(pengganti Appointment Truk)* untuk memperlihatkan progres 5 tahap nyata truk dan armada langsir internal **`KTT-01..03`** lengkap dengan timestamp WIB yang responsif.
4. **Tahap 3 & 4 — `Yard Planning` -> `Alat & Work Order`:**
   * Di **`Yard Planning`**, tetapkan slot kosong `Blok–Bay–Row–Tier` pada `Meja Kerja Yard Planner` -> klik **Tetapkan Slot (`-> Alat Berat`)**.
   * Di **`Alat & Work Order`**, eksekusi **`Lift-Off`** -> box berpindah ke Yard (`in_yard`) dan tampil di **`Peta 3D (Live)`**. Truk pengantar otomatis masuk daftar **`Siap Gate-Out` (Chassis Kosong)**.
5. **Tahap 5 & 6 (Paralel) — `Bea Cukai & D/O` + `Billing & Tarif`:**
   * Di **`Bea Cukai & D/O`** (1 layar): klik **`Analisis Risiko Semua (CEISA)`** / **`Cek CEISA`** untuk menerbitkan **SPPB**, klik **`Rilis D/O`**, dan tunjukkan **Gantry X-Ray 6 MeV (`HW #19`)** + tabel **Smart GPS E-Seal (`JT701`)** & **`Cetak BAP E-Seal (A4)`**.
   * Di **`Billing & Tarif`**: tunjukkan komponen biaya otomatis (*Gate-In, LOLO, Storage/Reefer/CFS*), klik **`Bayar Lunas`** pada faktur **`PENDING`** (melepas hold **`BILLING_UNPAID`**), dan tunjukkan tab **Integrasi Odoo ERP**.
6. **Tahap 7 & 2B — Keluar Terminal (`Kamera Barcode Gate-Out` atau `Kereta & Manifest`):**
   * **Keluar Truk (Impor):** Truk penjemput masuk **`Gate-In`** -> **`Alat & Work Order`** eksekusi **`Lift-On`** -> kembali ke **`Gate & EIR Digital`**, pilih mode **`Gate-Out (Keluar)`**, pindai barcode tiket (`Gate-Out Rp 0`). Palang terbuka karena semua syarat tuntas, lalu tiket terkunci permanen!
   * **Keluar Kereta (Ekspor — `Kereta & Manifest`):** Perlihatkan **Peta GIS Koridor Rel `Cikarang (IDCKG) ↔ Tanjung Priok (IDJKT)`**, muat ekspor `SPPB_CLEARED` ke **`KA 2519`**, berangkatkan manifest, kelola **Gerbong Siding** + tautan **`Eksekusi Alat Berat (WO) ->`**, & unduh/salin **BAPLIE UN/EDIFACT**.

### B. Jalur Khusus Terpadu
* **Gudang CFS (LCL) (1 Layar):** Masuk via `Kamera Gate-In` -> di **`Gudang CFS (LCL)`** gunakan deteksi otomatis **`Auto HW-06`** pada **5 Pintu Rampa (`D1–D5`)** -> **`Selesai Bongkar -> Gate-Out`** (muatan LCL otomatis berstatus **`Siap Diambil`**, box kosong bekas LCL otomatis pindah ke **`Blok EMPTY`**). Truk lokal penjemput klik **`Ambil di Rampa ->`** -> **`Selesai Ambil -> Gate-Out`** -> keluar lewat **`Kamera Gate-Out` (`Rp 0`)**.
* **Pendingin (Reefer) (2 Tab):** `Lift-Off RS-03` ke **`Blok REEFER`** otomatis menyambungkan listrik **`380V` (`HW-23`)** -> pantau suhu, tagihan kWh, & **Peta 300 Soket 380V** -> wajib tekan **`Un-Plug` K3** sebelum **`Lift-On`** diizinkan.
* **Kontainer Kosong (`Kontainer Kosong`, 1 Layar):** **Cuci/Repair (`Selesai -> Siap Pakai`)** -> **Daftar Stok & Chip Pelayaran** -> **Release Order Ekspor (FIFO)** / **Street Turn** / **Order Reposisi**.
* **Lacak & AI:** **`Lacak Kontainer`** *(khusus pantau read-only + tautan Next Action)*, **`Scan QR / Box`** *(Kamera Langsung, Unggah Gambar, Galeri DB)*, & **`AI Agent Otonom`** *(analitik MySQL + Chart.js + HITL Guardrail)*.

---

## 3. Panduan Lengkap Simulasi Error, Anomali, Interlock & Cara Mengatasinya

Bagian ini menjawab pertanyaan penguji *"Bagaimana kalau terjadi error, pelanggaran dokumen, alat/listrik lupa dicabut, double scan, atau gangguan server?"*. Seluruh skenario di bawah **benar-benar dijalankan langsung di aplikasi** menggunakan aturan validasi MySQL yang aktif:

### Skenario Error 1 — Truk Datang Bermasalah di Awal (e-DO Kadaluarsa, Salah Kontainer OCR, Overload VGM, Segel Putus, BC 2.3 Mismatch)
* **Menu:** **`Pre-Advice & Booking`** *(bisa langsung dilihat juga di badge alert **`Dashboard & KPI`** -> **`Anomali Pre-Advice / DLQ`**)*
* **Cara Memicu / Menunjukkan Error di Layar:**
  1. Pada panel **`Antrean Pre-Advice & Anomali`**, ubah dropdown filter status dari `Di Luar & Hold Gate` menjadi **`Hanya Data Anomali (6 Kasus)`**.
  2. Tunjukkan kepada penguji kondisi error nyata yang terdata (misal `DOC_DO_EXPIRED`, `CONTAINER_MISMATCH`, `VGM_OVERWEIGHT`, `SEAL_TAMPERED`, `OCR_CHECKDIGIT_ERROR`, `CUSTOMS_DOC_MISMATCH`).
  3. *(Uji Blokir di Gerbang)* Ambil salah satu kode Pre-Gate bermasalah tersebut (misal `PG-002`) lalu coba pindai/kirim di **`Gate & EIR Digital` (`Kamera Barcode Gate-In`)** -> palang **otomatis menolak masuk** karena antrean berstatus `HOLD / ANOMALI`.
* **Apa yang Terjadi:** Status baris terkunci **`HOLD GATE` / `Siap Uji Anomali`**, tombol **`Scan Gate-In ->`** disembunyikan sehingga sopir tidak bisa lolos masuk diam-diam.
* **Cara Mengatasinya Step-by-Step:**
  1. Klik tombol kuning **`SOP`** pada baris bermasalah di **`Pre-Advice & Booking`** -> panel merah **`INTERLOCK AKTIF — TERTAHAN`** muncul bersama rincian penyebab & dampaknya.
  2. Pilih salah satu dari **2 Keputusan SOP Resmi**:
     * **Opsi A — `Tolak & Putar Balik`:** Sistem menerbitkan slip Berita Acara Penolakan **`BA-TOLAK/CIDP/...`** dan mengunci armada (`Putar Balik / REJECTED`).
     * **Opsi B — `Atasi Masalah Sesuai SOP`:** Setelah dokumen/segel/berat diperbaiki (perpanjang e-DO, amandemen kontainer, atau timbang ulang SOLAS VGM), sistem melepas hold (`SOP OK`) sehingga tombol **`Scan Gate-In ->`** aktif kembali.

---

### Skenario Error 2 — Double Scan Barcode (`409 ALREADY_SCANNED`) & Barcode/Check-Digit Palsu
* **Bagian A — Uji Double Scan Tiket di Gerbang (`Gate & EIR Digital`):**
  * **Cara Simulasi Error:**
    1. Lakukan **Scan Masuk (`Gate-In`)** yang sah untuk satu kode tiket `PG-...`.
    2. Segera ulangi memindai / mengirim **kode tiket `PG-...` yang sama persis** pada mode **`Gate-In (Masuk)`**.
  * **Apa yang Terjadi:** Pemindai menampilkan peringatan tolak **`409 ALREADY_SCANNED`** (*tiket sudah digunakan masuk & terkunci*); tidak terjadi *double gate-in* maupun penagihan `[SRV-GATE-IN]` ganda.
  * **Cara Mengatasinya:** Sopir wajib menyelesaikan siklus hingga selesai lalu menggunakan **mode `Gate-Out (Keluar)`**, atau gunakan tiket/siklus baru dari **`Pre-Advice & Booking`** bila armada benar-benar melakukan kunjungan baru.

* **Bagian B — Uji Barcode Cacat / Salah Check Digit / E-Seal Putus (`Scan QR / Box`):**
  * **Cara Simulasi Error:**
    1. Buka menu **`Scan QR / Box`**.
    2. Pada **Galeri Kode Barcode & QR**, klik tab merah **`Anomali Pre-Advice DB`**.
    3. Klik tombol **`Pindai & Uji`** pada kartu **`OCR ERROR`** *(digit ke-11 salah)*, **`SEAL PUTUS`** (`TAMPERED-BROKEN`), atau tiket bermasalah. *(Atau unggah gambar/pindai barcode yang tidak terdaftar via `Unggah Gambar / Dokumen`)*.
  * **Apa yang Terjadi:** Inspector kanan menampilkan status **`FAILED / ANOMALI`** dengan pembuktian perhitungan matematis **ISO 6346 Modulo-11** / **GS1 SSCC Modulo-10**.
  * **Cara Mengatasinya:** Jika kesalahannya hanya pada digit ke-11 OCR, klik tautan biru **`Koreksi ke ... ->`** pada kartu Inspector untuk memverifikasi kode ISO yang benar; jika masalahnya segel putus atau tanpa booking, arahkan petugas menyelesaikan **SOP** di **`Pre-Advice & Booking`**.

---

### Skenario Error 3 — Truk Mencoba Gate-Out Sebelum Proses Selesai (`409 PROCESS_NOT_COMPLETED` & Dual-Clearance Lock)
* **Menu:** **`Gate & EIR Digital`**
* **Cara Simulasi Error:**
  1. Setelah truk & kontainer **baru masuk Gate-In** (belum **`Lift-Off`** / belum **`Lift-On`**, atau masih ada kewajiban **`SPPB`**, **`D/O`**, **`Billing Belum Lunas`**, **`Rampa CFS`**, atau **`Reefer 380V`**):
  2. Pindahkan pemindai kamera ke mode **`Gate-Out (Keluar)`**, masukkan kode tiket **`PG-...`** atau nomor kontainer yang belum selesai tersebut, lalu klik **`Scan Keluar`**. *(Atau pada tabel **Log Transaksi Gerbang Real-Time**, klik tombol kuning **`Lock`** pada baris armada yang belum cleared)*.
* **Apa yang Terjadi:** Palang tetap terkunci! Sistem menolak dengan pesan **`409 PROCESS_NOT_COMPLETED`** atau popup **`Dual-Clearance Interlock Gate-Out`** yang menyebut persis dokumen/tahap apa yang masih kurang. *(Jika truk sudah sah Gate-Out lalu discan Out lagi, sistem juga menolak dengan **`409 ALREADY_GATED_OUT`**)*.
* **Cara Mengatasinya:**
  1. Ikuti checklist syarat yang disebut sistem: selesaikan **`Lift-Off`/`Lift-On`** di **`Alat & Work Order`** (atau **`Selesai Bongkar/Ambil`** di **`Gudang CFS`**), terbitkan **`SPPB` + `Rilis D/O`** di **`Bea Cukai & D/O`**, lunasi faktur di **`Billing & Tarif`**, dan **`Un-Plug` 380V** bila Reefer.
  2. Ulangi scan pada mode **`Gate-Out (Keluar)`** -> status berhasil **`Gate-Out Rp 0`**.

---

### Skenario Error 4 — Penahanan Bea Cukai Jalur Merah (`NHI P2`), Gantry X-Ray 6 MeV, & Buka E-Seal
* **Menu:** **`Bea Cukai & D/O`** -> **`Alat & Work Order`**
* **Cara Simulasi Error:**
  1. Di **Bagian 1 (`Daftar Tunggal Dokumen & D/O`)**, pilih kontainer berstatus isi (*full*) lalu klik tombol merah **`NHI P2`**.
  2. Pilih alasan penahanan (mis. *Selisih Berat VGM / Indikasi Barang Larangan Pembatasan*) -> klik **`Terbitkan NHI & WO Blok E`**.
* **Apa yang Terjadi:** Kontainer otomatis masuk **Jalur Merah (Hold Pabean)**, status di **`Peta 3D (Live)`** & **`Dashboard & KPI`** (`Customs Hold`) langsung berubah merah, **`Gate-Out` & `Muat KA` terkunci**, dan muncul perintah pemindahan pemeriksaan ke **Blok E (Behandle)**.
* **Cara Mengatasinya Step-by-Step:**
  1. Jika di baris dokumen muncul **`WO Blok E ->`**, buka **`Alat & Work Order`** dan jalankan pemindahan ke Blok E (*Behandle*).
  2. Kembali ke **`Bea Cukai & D/O`**, gulir ke **Bagian 2 (`Gantry X-Ray 6 MeV — HW #19`)**, pilih kontainer Jalur Merah tersebut -> klik **`Pindai X-Ray 6 MeV`** untuk merekam hasil radiografi ke database.
  3. Di **4 Bay Pemeriksaan Behandle (`B1–B4`)** / baris dokumen, klik **`Input LHP ->`** dan simpan Laporan Hasil Pemeriksaan (*Sesuai / Bersih*) -> status berubah **`SPPB_CLEARED`** -> klik **`Rilis D/O`**.
  4. Untuk kontainer dengan segel elektronik di **Bagian 3 (`Smart GPS E-Seal JT701`)**, klik **`Buka Kunci`** saat rilis resmi & **`Cetak BAP E-Seal (A4)`**.

---

### Skenario Error 5 — Lupa Cabut Kabel Listrik `380V` Reefer Sebelum Lift-On (Interlock K3)
* **Menu:** **`Alat & Work Order`** <-> **`Pendingin (Reefer)`**
* **Cara Simulasi Error:**
  1. Pilih kontainer **Reefer** yang baru masuk **`Blok REEFER`** (*pasca `Lift-Off RS-03`, otomatis colok `380V HW-23`*), lalu selesaikan SPPB, D/O, dan Billing Lunas hingga muncul Work Order **`Lift-On`** di **`Alat & Work Order`**.
  2. Buka **`Alat & Work Order`** tab **`Muat Keluar (Lift-On)`** dan lihat tombol eksekusi pada kontainer Reefer tersebut.
* **Apa yang Terjadi:** Tombol **`Lift-On`** otomatis **diblokir K3** dengan label **`Steker 380V Aktif`** agar kabel 380V tidak putus tertarik Reach Stacker! Tersedia tautan pintasan **`Reefer: Cabut Steker 380V ->`**.
* **Cara Mengatasinya:** Klik tautan tersebut menuju **`Pendingin (Reefer)`** -> klik tombol merah **`Un-Plug` (`Lepas Steker 380V`)** pada kontainer terkait (tagihan kWh otomatis terkunci ke Billing) -> kembali ke **`Alat & Work Order`**, tombol **`Lift-On`** kini aktif siap dijalankan! *(Jika terdapat unit Reefer bersuhu **`ALARM`**, operator juga dapat menjalankan **`Cold Chain Rescue`** di **`AI Agent Otonom`**)*.

---

### Skenario Error 6 — Kontainer Rusak / Kotor di Depo Kosong & Hold Kargo di Gudang CFS (LCL)
* **Depo Kosong (`Kontainer Kosong`):**
  * **Kondisi Error/Hold:** Box bekas bongkaran atau return memiliki status **`Cuci / Perbaikan (MAINTENANCE / WASHING)`**. Sistem mencegah box tersebut tampil di daftar **`Siap Pakai (AVAILABLE)`** sehingga tidak bisa dialokasikan ke **Order Ekspor (FIFO)** atau **Street Turn** sebelum perbaikan selesai.
  * **Cara Mengatasi:** Pada **Bagian 1 (`Box yang Perlu Cuci / Perbaikan`)**, klik **`Selesai -> Siap Pakai`** agar box bersih kembali ke stok edar `Blok EMPTY`.
* **Gudang CFS (`Gudang CFS (LCL)`):**
  * **Kondisi Error/Hold:** Truk LCL yang belum menyelesaikan proses di **`5 Pintu Rampa D1–D5`** tetap tertahan apabila mencoba **`Gate-Out`**.
  * **Cara Mengatasi:** Klik **`Selesai Bongkar -> Gate-Out`** (otomatis memindahkan box bekas LCL ke **`Blok EMPTY`** dan kargo menjadi **`Siap Diambil`**) atau **`Selesai Ambil -> Gate-Out`** -> baru truk bisa keluar lewat **`Kamera Gate-Out` (`Rp 0`)**.

---

### Skenario Error 7 — Gangguan Jaringan H2H (`CEISA` / `Odoo` Down), Antrean Error (`DLQ`), & Input Manual Ber-Audit
* **Menu:** **`Pre-Advice & Booking`** (`Tab 1 Mode Darurat`, `Tab 2 Proteksi Jaringan & Error (DLQ)`, `Tab 3 Koneksi Cloud Odoo`)
* **Cara Menunjukkan Error & Solusi Darurat:**
  1. **Saat CEISA / API Pelayaran Putus di Lapangan:** Klik panel terlipat **`Mode Darurat / Input Manual SPPB & D/O (Jejak Audit Wajib)`** di atas **`Pre-Advice & Booking`** -> pilih `SPPB_MANUAL` / `DO_MANUAL` / `NPE_MANUAL` -> isi nomor kontainer di Yard, nomor dokumen fisik resmi, nama petugas otorisasi, & alasan jejak audit -> klik **`Simpan + Jejak Audit`**. Kontainer langsung terproses tanpa menunggu API eksternal, tetapi seluruh perubahan tercatat di jejak audit permanen.
  2. **Saat Terdapat Pesan Gagal / Karantina di DLQ (`Tab 2`):** Tunjukkan KPI merah **`4. Antrean Error (Karantina DLQ)`** atau banner **`Pusat Pengecualian Operasional`** di Dashboard -> buka **Tab 2 (`2. Proteksi Jaringan & Error (DLQ)`)** -> klik **`Coba Ulang`** / **`Coba Ulang Semua Gagal`** atau selesaikan melalui tombol **`SOP`** hingga karantina kembali bersih (`0 Error`).
  3. **Saat Sinkronisasi Invoice Odoo Tertunda (`Tab 3`):** Buka **Tab 3 (`3. Koneksi Cloud Odoo & Token API`)** -> jalankan tombol **`Sinkronkan Semua Invoice`** / **`Coba Ulang Sync`** agar seluruh status faktur selaras 2 arah.

---

### Skenario Error 8 — Rem Pengaman Finansial AI Agent (`HITL_PENDING` untuk Transaksi `>= Rp 5 Jt`)
* **Menu:** **`AI Agent Otonom`**
* **Cara Simulasi Guardrail AI:**
  1. Pastikan kebijakan Guardrail di pojok kanan header chat disetel ke **`Seimbang (Auto + HITL)`** *(atau **`Strict HITL`**)*.
  2. Ketik perintah bernilai tinggi pada kotak prompt chat, misalnya:  
     `Terbitkan tagihan penalti koreksi penanganan kontainer MSKU9182374 senilai Rp 6.500.000`
* **Apa yang Terjadi:** AI **menahan eksekusi database secara otomatis** dan memunculkan kartu persetujuan manusia berstatus **`HITL_PENDING`**, sekaligus menyalakan badge **`HITL`** pada menu Sidebar dan **`Tata Kelola AI Agent -> Antrean HITL`**.
* **Cara Mengatasinya:** Supervisor mengklik **`Setujui`** *(menjalankan mutasi resmi + audit log)* atau **`Tolak`** *(membatalkan perintah aman tanpa mengubah data Billing)*.

---

### Skenario 9 — Pemantauan Semua Error dari 1 Tempat (`Pusat Pengecualian Operasional`)
Jika dosen bertanya: *"Bagaimana kepala operasi memantau semua error di atas tanpa harus membuka satu per satu dari 16 menu?"*
* Buka **`Dashboard & KPI`** (atau **`Peta 3D (Live)`**) -> arahkan ke banner **`Operasi berjalan — perlu perhatian`** (**`Pusat Pengecualian Operasional`**) di bagian paling atas halaman. Semua kategori masalah aktif (`Anomali Pre-Advice / DLQ`, `Invoice Belum Lunas`, `Customs Hold / Jalur Merah`, `Alarm Reefer`, `Truk Antre di Gate`) berkumpul dengan tombol pintasan 1-klik langsung menuju halaman penyelesaiannya.

---

## 4. Tabel Ringkas Cepat (Cheat Sheet Tanya-Jawab Saat Demo)

| Masalah yang Ditanyakan Penguji | Buka Menu Ini | Cara Tunjukkan / Simulasikan | Cara Menyelesaikan |
| :--- | :--- | :--- | :--- |
| **Dokumen B/L / VGM / Segel bermasalah sebelum masuk?** | `Pre-Advice & Booking` | Filter `Hanya Data Anomali (6 Kasus)` -> coba scan di Gate ditolak | Klik `SOP` -> `Tolak & Putar Balik (BA-TOLAK)` atau `Atasi Masalah Sesuai SOP` |
| **Tiket Gate Pass discan 2x oleh sopir nakal?** | `Gate & EIR Digital` | Pindai tiket `PG-...` valid -> pindai ulang kode sama di mode Gate-In | Sistem tolak `409 ALREADY_SCANNED`; gunakan tiket baru atau mode `Gate-Out` |
| **Truk memaksa keluar sebelum bayar / SPPB / Lift-On?** | `Gate & EIR Digital` | Scan kontainer belum selesai di mode `Gate-Out` / klik ikon `Lock` | Sistem tolak `409 PROCESS_NOT_COMPLETED` & rinci syarat kurang |
| **Nomor kontainer palsu / salah check-digit ISO 6346?** | `Scan QR / Box` | Tab `Anomali Pre-Advice DB` -> klik kartu `OCR ERROR` / `SEAL PUTUS` | Sistem tampil `FAILED`; klik `Koreksi ke ... ->` (ISO) atau proses SOP |
| **Kontainer dicurigai Bea Cukai (Jalur Merah)?** | `Bea Cukai & D/O` | Klik `NHI P2` -> box merah ke Blok E & muncul di Peta 3D | `WO Blok E` -> `X-Ray 6 MeV` -> `Input LHP` -> `SPPB` & `Rilis D/O` |
| **Crane mengangkat Reefer saat kabel 380V masih nyolok?** | `Alat & Work Order` | Buka tab `Lift-On` pada kontainer Reefer aktif -> terkunci `Steker 380V Aktif` | Klik pintasan `Pendingin (Reefer)` -> klik `Un-Plug` -> lanjut `Lift-On` |
| **Server CEISA/Odoo mati saat truk sudah bawa SPPB fisik?** | `Pre-Advice & Booking` | Buka `Mode Darurat / Input Manual` atau `Tab 2 DLQ` | Input SPPB/D/O + Petugas + Alasan Audit -> saat pulih klik `Coba Ulang Semua Gagal` |
| **AI menyarankan atau menagih biaya > Rp 5 Juta?** | `AI Agent Otonom` | Kirim prompt tagihan `Rp 6.500.000` pada mode `Seimbang (Auto + HITL)` | Tertahan `HITL_PENDING`; supervisor klik `Setujui` atau `Tolak` |
