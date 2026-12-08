# PANDUAN MASTER PRESENTASI FINAL & ARSITEKTUR SISTEM
## Conclusion Intermodal Dry Port (CIDP) — Dry Port Management System 35 Ha

- **Mata Kuliah:** Teknologi dan Perangkat Lunak Logistik — ITL Trisakti (Semester 5)
- **Pembaruan Terakhir:** 8 Desember 2026 (Sinkron 100% dengan Kode Produksi & Live Deployment)
- **Ruang Lingkup:** Ringkasan Eksekutif, Peta Menu 5 Kluster (17 Modul Aktif), Arsitektur Real-Time & Alur FIFO / Kereta 2-Mode / Reefer / CFS / Gate-Out, Proteksi Keamanan & Error (DLQ, BCP, RBAC), Tanya-Jawab Sidang, serta Catatan Kejujuran Akademik.

---

## 1. Gambaran Umum & Masalah Logistik yang Diselesaikan

**Conclusion Intermodal Dry Port (CIDP)** adalah prototipe aplikasi web operasional **Dry Port / Inland Container Depot (ICD)** terpadu seluas **35 Hektare** (asumsi demo akademik) yang menjembatani arus kontainer antara **kawasan industri** (Cikarang/Bekasi/Karawang) dan **pelabuhan laut** (Tanjung Priok) melalui moda **Truk** dan **Kereta Api Intermodal**.

Empat hambatan utama di terminal darat konvensional yang dijawab oleh prototipe ini:
1. **Gerbang (Gate) Lambat & Risiko Duplikasi Masuk:** Diatasi dengan tiket **Pre-Advice & Label QR Gate Pass** berbasis validasi barcode **1x masuk** (`409 ALREADY_SCANNED`) serta pencatatan **VGM Timbangan 80 Ton** dan **EIR Digital**.
2. **Truk Menunggu Tanpa Kepastian & Keluar Tanpa Izin Lunas:** Diatasi dengan **Milestone Truk (Tahap 1–5)**, pembebasan truk pengantar pasca Lift-Off, penjemputan otomatis berbasis **FIFO** (First-In, First-Out berdasarkan waktu timbun terlama), serta **Strict Gate-Out Approval** (wajib **SPPB + D/O + Billing Lunas** + persetujuan operator Gate melalui tombol `Setujui Keluar`).
3. **Ketidaksinkronan Lapangan (Yard), Alat Berat, Kereta Api & Zona Khusus:** Diatasi dengan algoritma stacking vertikal bottom-up **Blok–Bay–Row–Tier** anti-bentrok, **Work Order Alat Berat** terintegrasi, **Kereta Api 2-Arah** (Strict Event-Driven), monitor suhu **Reefer 380V + Interlock K3 Un-Plug**, **Gudang CFS** (5 Rampa `D1–D5`), **Depo Kontainer Kosong** (`Blok EMPTY`), dan **Peta 3D** (`Digital Twin 3D WebGL`) yang tersinkron langsung ke database MySQL.
4. **Anomali Dokumen, Gangguan Jaringan & Celah Keamanan API:** Diatasi dengan Tab `Proteksi Jaringan & Error (DLQ)`, **BCP Edge Buffer** (`RPO=0`), verifikasi **OAuth 2.0 + HMAC SHA-256 + Rate Limiter + RBAC** per kapabilitas, dan pencetakan **Berita Acara Penolakan** (`Turn-Back Slip`) maupun resolusi SOP satu klik.

---

## 2. Rekap Pembaruan Menyeluruh Sistem (Update 7–8 Desember 2026)

Seluruh panduan ini telah disesuaikan dengan pembaruan kode aplikasi terbaru berikut:

| Area Pembaruan | Peningkatan Nyata di Sistem & Antarmuka (Code-Verified) |
|---|---|
| **Baseline Reset 200 Pre-Advice** | Endpoint `seed_200_pregate` menyiapkan 0 box aktif di yard + **200 Pre-Advice** (`PG-001`..`PG-200`) terbagi rata ke **12 skenario operasional** (Impor/Ekspor Dry Truk, Impor/Ekspor KA `2518–2522`, LCL CFS Impor/Ekspor, Reefer 380V Impor/Ekspor, Dangerous Goods Impor/Ekspor, Empty Return Depo, & Reposisi Empty Antar-Depo) + **5 jadwal KA reguler** (`scheduled`) + **6 Release Order Empty**. |
| **Strict Gate-Out & Label QR Gate Pass** | Cetak dari Gate & Milestone Truk menerbitkan **Label QR Gate Pass** (`print-engine.js` & `document.php`), sedangkan **Surat Jalan Resmi (A4)** tersedia terpisah di Milestone Truk. Gate-Out menerapkan penguncian berlapis: pasca Lift-Off/On truk menunggu di area Gate-Out -> wajib **Billing Lunas** (`PAID`) + wajib `Setujui Keluar` -> baru dapat dieksekusi `Scan Out` / `Rilis Out` (`Rp 0`) tanpa page reload (`action-guard.js`) plus filter tabel log gerbang. |
| **FIFO Auto-Pickup Pre-Advice** | Fungsi `cidp_auto_replenish_yard_pickup_preadvice` otomatis menerbitkan order truk penjemput (`PG-PU-...`) berbasis waktu timbun paling lama (**FIFO**) untuk kontainer Impor Lunas/SPPB dan Empty Siap Pakai agar perputaran lapangan mengalir terstruktur. |
| **Kereta Api 2-Mode (Strict Event-Driven)** | Pada halaman **Kereta & Manifest**, kedua jalur `Track-01` & `Track-02` selalu **kosong** di UI maupun kanvas 3D sebelum tombol diklik (`Datangkan Kereta Kosong` / `Datangkan Kereta Bawa Barang`). Tersedia **Tabel 2A** (`Kontainer Siap Muat`) dengan centang otomatis & tombol `Muat Otomatis Sesuai Kapasitas Gerbong` / `Muat Kontainer Tercentang` / `Muat Sekarang`, serta **Tabel 2B** (`Muatan Kereta Datang -> Yard`) dengan `Bongkar Semua Otomatis` / `Bongkar Sekarang` yang langsung menempatkan kontainer ke `rec_block` masing-masing disertai animasi 3D `RTG-01` & Truk Internal `CDP-TT-01` / `CDP-TT-02`, dan timestamp mengikuti waktu aksi sebenarnya. |
| **Depo Kontainer Kosong (Sederhana)** | Halaman **Kontainer Kosong** (`Blok EMPTY`) disederhanakan menjadi 1 layar terpadu: **Stok & Cuci/Repair** (`Siap Pakai`), **Pesanan Ekspor** (FIFO), **Pakai Ulang Langsung** (Street Turn), dan **Kirim / Minta Stok** (Reposisi). |
| **Lacak Kontainer, Reefer 2-Tab & Audit Yard/Alat** | **Lacak Kontainer** kini menyinkronkan KPI real-time (`Di Yard`, `Transit Gate`, `Di Rel KA`, `Sudah Keluar`) + Audit Trail `Jejak`. **Pendingin (Reefer)** diringkas menjadi 2 tab inti (**Monitoring End-to-End** & **Peta 300 Soket + Grafik 24J**) dengan Interlock K3 `Lepas Steker & Terbitkan Nota` sebelum `Lift-On`. **Yard & Alat** terhubung penuh via slot `Blok–Bay–Row–Tier`, `Auto-Assign Operator per Blok Yard`, dan `Relokasi VMT`. |
| **Simulasi Error, DLQ, BCP & RBAC** | **Tab 2** (`Proteksi Jaringan & Error (DLQ)`) pada **Pre-Advice & Booking** mendukung simulasi jaringan (`Normal Online`, `Simulasi Lag`, `Server Offline`, `Pulihkan Koneksi & Replay Buffer (RPO=0)`), uji serangan/error API (`Truk Ilegal`, `Tamper HMAC 401`, `Scope Salah 403`, `Surge 12 Req`, `Timeout 504 CEISA`, `Paket Ganda`), dan **6 skenario anomali SOP** lengkap dengan pilihan **Tolak & Putar Balik** vs **Atasi Masalah Sesuai SOP**, serta pengamanan RBAC per aksi API (`cidp_enforce_api_capability`). |
| **Perbaikan 4 Form Manual & 5 Bug Milestone Truk** | Form manual Pre-Advice mendukung input pelat opsional (**auto bila kosong** + cegah kontainer duplikat aktif); form manual Gate memvalidasi keberadaan kontainer; modal **Relokasi VMT** di Yard kini lolos `action-guard.js`; dan **Tab 1** (`Fasilitas & SLA`) di **Pengaturan** menyimpan seluruh 15 parameter ke `system_thresholds`. Milestone Truk kini menyinkronkan klaim Gate-In (anti ghost `scheduled`), progres `3/5` otomatis dari VMT Alat & Reefer, dukungan `lcl_pickup` CFS (`OUT-02`), CTA Stage 4 dinamis (`Bayar Tagihan ->`, `Setujui di Gate ->`, `Scan Gate-Out ->`), serta Ekspor **Excel & PDF**. |
| **Sinkronisasi Dashboard & TOC Pelacak** | **Dashboard & KPI** (`beranda`) membaca langsung kapasitas & target SLA dari **Pengaturan Tab 1**, menghitung **TAT Truk nyata** (`cidp_compute_live_truck_tat`), menampilkan alert/rata-rata suhu khusus **Reefer aktif tercolok**, menyinkronkan **5 Alur Operasional** secara real-time, mendukung pencarian **TOC Pelacak** dengan kode `PG-...` (status `READY_OUT` s.d. keluar), dan memperbarui badge menu **Milestone Truk** di sidebar (`X Siap Out` / `X Aktif`). |

---

## 3. Peta Struktur Menu Aplikasi (5 Kluster Operasional + Sistem)

Seluruh navigasi sidebar (`components/sidebar.php` & `config/i18n.php`) tersusun dalam **5 Kluster Operasional + Menu Pengaturan** (**17 menu aktif**; URL lama `page=simulator` atau `page=denah` otomatis diarahkan ke `Peta 3D (Live)`):

| Kluster Sidebar | Menu di Aplikasi | Fungsi Utama di Prototipe |
|---|---|---|
| **0. Dashboard & 3D** | **Dashboard & KPI** (`beranda`) | KPI real-time tersinkron Pengaturan Tab 1, 5 Alur Operasional, **Pelacak Kargo TOC** (no. kontainer / kode `PG-...`), 3 tab analitik (`1. Konsinyasi & Telemetri SCADA Live`, `2. Distribusi 4 Zona, Gudang CFS & CEISA 4.0`, `3. Buku Besar Faktur Odoo 17 & Demurrage`), Chart.js & SCADA Live Feed. |
| **0. Dashboard & 3D** | **Peta 3D (Live)** (`twin`) | Kanvas **Digital Twin 3D WebGL** terhubung langsung ke MySQL: animasi konvoi Gate-In/Gate-Out per lajur, RTG/RS stacking Blok A–E, Reefer, Behandle Blok E, Gudang LCL, dan Kereta Api 2-Arah `Track-01` / `Track-02` + tombol `Sinkronkan Live` & penanganan anomali 3D. |
| **0. Dashboard & 3D** | **AI Agent Otonom** (`ai_agent`) | Asisten tanya-jawab operasional berbasis data MySQL, visualisasi grafik instan, watchdog anomali/reefer/auto-slot, dan persetujuan **HITL** (Human-In-The-Loop). |
| **1. Booking, Gate & Rel** | **Pre-Advice & Booking** (`integration`) | 3 tab: `1. Daftar Booking Pre-Advice (EDI)` (+ form booking manual dengan auto-pelat), `2. Proteksi Jaringan & Error (DLQ)` (simulasi jaringan/BCP & 6 anomali + SOP), `3. Koneksi Cloud Odoo & Token API` (OAuth 2.0 & sync Odoo). |
| **1. Booking, Gate & Rel** | **Milestone Truk** (`trucking`) | Pemantauan arus armada 5 tahap (`1. Pre-Advice / Antre Gate` -> `2. Gate-In / Timbang VGM` -> `3. Yard / Alat / CFS` -> `4. Siap Scan Gate-Out` -> `5. Selesai Keluar`), armada `Langsir 35 Ha`, daftar Pre-Gate/Pickup, CTA dinamis per tahap, cetak `Label QR Gate Pass` / `Surat Jalan Resmi (A4)`, dan ekspor `Excel` / `PDF`. |
| **1. Booking, Gate & Rel** | **Gate & EIR Digital** (`gate`) | `Pemindai Kamera Barcode / QR Gate-In & Gate-Out` (1x scan IN & 1x scan OUT), panel darurat manual terlipat (`Mode Darurat Manual Gate-In & Pencocokan Gate-Out`), Plaza Gate 10 lajur (`6 IN / 4 OUT`), filter log aktivitas (`Semua`, `Perlu Setujui`, `Siap Rilis / Scan Out`, `Proses Yard (IN)`, `Tertahan Billing / Lock`, `Selesai Out`), tombol zero-reload `Setujui Keluar`, `Rilis Out` / `Scan Out`, & pesan **UN/EDIFACT CODECO**. |
| **1. Booking, Gate & Rel** | **Kereta & Manifest** (`intermodal`) | Operasi KA 2-Arah Strict Event-Driven: `Datangkan Kereta Kosong` (`Track-02`), `Datangkan Kereta Bawa Barang` (`Track-01`), Tabel `2A. Kontainer Siap Muat` (`Muat Otomatis Sesuai Kapasitas Gerbong` / `Muat Kontainer Tercentang` / `Muat Sekarang`), Tabel `2B. Muatan Kereta Datang -> Yard` (`Bongkar Semua Otomatis` / `Bongkar Sekarang`), `Berangkatkan Kereta`, Manifest & BAPLIE EDI, dan Peta Koridor Tj. Priok <-> CIDP. |
| **2. Yard, Alat & Empty** | **Yard Planning** (`yard`) | Matriks Okupansi `Blok–Bay–Row–Tier` 2D + pop-out Bay 2D, `Auto-Slot Optimal` bottom-up (`Tier 1–4`), `Shifting / Relokasi Slot` & `Relokasi VMT`, riwayat pergerakan, Ekspor Excel, dan Cetak A4. |
| **2. Yard, Alat & Empty** | **Alat & Work Order** (`alat`) | Antrean perintah kerja (`Lift-Off Yard`, `Lift-On ke Truk Penjemput`, `Behandle`, `Relokasi`), `Eksekusi Massal Work Order Lift-Off (Masuk Yard)`, `Eksekusi Massal Lift-On ke Truk Penjemput`, `Auto-Assign Operator per Blok Yard`, dan inventaris status 15 MHE (`Reach Stacker`, `E-RTG Crane`, `Forklift CFS`, `Shuttle Tractor`). |
| **2. Yard, Alat & Empty** | **Kontainer Kosong** (`empty_depot`) | Modul Depo Empty `Blok EMPTY` 1 layar: 1) `Stok Kontainer Kosong` (filter `Siap Pakai`, `Dipesan`, `Cuci / Repair`, `Akan Datang`, `Sudah Keluar` + konfirmasi selesai cuci/repair), 2) `Pesanan & Pengeluaran Box Kosong` (`Pesanan Ekspor`, `Pakai Ulang Langsung`, `Kirim / Minta Stok`). |
| **2. Yard, Alat & Empty** | **Lacak Kontainer** (`kontainer`) | Pelacakan siklus hidup read-only dengan filter real-time (`Semua`, `Di Yard`, `Transit Gate`, `Di Rel KA`, `Sudah Keluar`), modal `Jejak` histori event per detik WIB, serta Ekspor `Excel`. |
| **2. Yard, Alat & Empty** | **Pendingin (Reefer)** (`reefer`) | 2 tab bersih: `1. Monitoring End-to-End & Paralel Reefer` (+ `+ Plug-In Baru`, `Auto-Plug HW-23`, wajib `Lepas Steker & Terbitkan Nota` K3 380V sebelum `Lift-On`, `Cetak Berita Acara Suhu (A4)`) dan `2. Peta 300 Soket (Real DB) & Grafik Suhu 24J` + `Log HACCP`. |
| **3. CFS LCL & Scan QR** | **Gudang CFS (LCL)** (`cfs`) | Operasi LCL langsung di **5 Pintu Rampa** (`D1–D5`) (`Auto HW-06`), `+ Timbang Kargo (HW-21)` (`SSCC-18`), daftar muatan `Siap Diambil` / `Sudah Diambil`, `Ambil di Rampa ->`, & `Selesai -> Gate-Out`. |
| **3. CFS LCL & Scan QR** | **Scan QR / Box** (`scanner`) | Kamera webcam langsung & unggah gambar untuk verifikasi ISO 6346 / SSCC-18 / Gate Pass / Smart E-Seal, disertai **Galeri Barcode & QR (Live DB)** termasuk kategori `Anomali Pre-Advice DB` (`Uji Deteksi Gagal ->` & koreksi otomatis) dan `Log Pemeriksaan Mutu AIDC`. |
| **4. Dokumen BC, D/O & Billing** | **Bea Cukai & D/O** (`customs`) | Daftar dokumen CEISA 4.0, `Analisis Risiko Semua (CEISA)` (Jalur Hijau/Merah), rilis **D/O**, `Pindai X-Ray 6 MeV`, pemeriksaan fisik **Behandle Blok E** (`Terbitkan NHI & WO Blok E`, `Setujui LHP & Rilis SPPB`), dan kendali **Smart GPS E-Seal** (`JT701`) untuk pengawasan koridor PLP (`Buka Segel` wajib SPPB, `Uji Kawat Putus` -> kunci Jalur Merah `RED_LANE_CHECK`, `Pasang Segel Ulang`, `Kunci GPS`, & `Cetak BAP E-Seal (A4)`). |
| **4. Dokumen BC, D/O & Billing** | **Billing & Tarif** (`billing`) | `Daftar Faktur & Invoice` otomatis dari event Gate/Yard/Reefer/CFS/KA (`LOLO_HANDLING`, `YARD_STORAGE`, `DEMURRAGE_IMPORT`, `EMPTY_CLEANING`, `RAIL_INTERMODAL`, `CFS_SERVICE`), pelunasan `Bayar Lunas` (melepas `BILLING_UNPAID`), tab `Integrasi Odoo ERP` (`Test Koneksi Ulang (Live Ping)`, `Sinkronisasi Data Invoice`), dan `Cetak Dokumen Resmi (A4)`. |
| **Sistem (Footer Sidebar)** | **Pengaturan** (`settings`) | 6 tab: `Fasilitas & SLA` (15 parameter tersinkron live ke **Dashboard & KPI**), `User & RBAC`, `Gateway API & EDI`, `Hardware & Sensor`, `Basis Data & Log` (inspektur tabel MySQL + `Optimasi Tabel` + `Ekspor CSV` + `Cetak A4`), dan `Bahasa & Lokalisasi` (ID / EN). |

---

## 4. Arsitektur Integrasi Backend & Alur Data Operasional

### A. Siklus Truk Eksternal (Import / Export / LCL / Reefer / Empty)
1. **Booking / Pre-Advice** (`PG-...`): Data tercipta dari EDI-940, form manual di **Pre-Advice & Booking** (pelat truk bisa diisi manual atau digenerate otomatis jika kosong), atau **Auto-Pickup FIFO** untuk box siap ambil di lapangan. Sistem langsung membuat record terhubung di `preadvice`, `containers`, dan `trucks` (`status = 'scheduled'`).
2. **Gate-In Kamera 1x + Timbang VGM + Label QR Gate Pass:** Ketika truk memindai tiket di kamera Gate (`IN-01..06`), backend (`cidp_claim_or_upsert_gate_in_truck` & `dryport_action.php`) memvalidasi tiket belum pernah dipakai masuk (`409 ALREADY_SCANNED`), mengunci tiket 1x, mencatat EIR & tagihan `[SRV-GATE-IN]` lunas otomatis di faktur Odoo, dan memajukan **Milestone Truk ke Tahap 2**.
3. **Work Order Yard / Rampa CFS / Reefer Plug-In (Tahap 3):**
   - Truk mengarah sesuai penugasan blok (`A–E`, `REEFER`, `DG`, `CFS`, `EMPTY`).
   - Di **Alat & Work Order**, operator menjalankan **Lift-Off** (atau `Eksekusi Massal Work Order Lift-Off (Masuk Yard)`). Mesin auto-stacking menempatkan box dari bawah ke atas (`Bay 01 Tier 1 -> 4`, anti-bentrok, anti-melayang) dan memperbarui koordinat **Digital Twin 3D**.
   - Truk pengantar kosong langsung dialihkan ke status menunggu keluar di Gate-Out (**Tahap 4**), sementara kontainer Reefer masuk ke **Pendingin (Reefer)** via `+ Plug-In Baru` / `Auto-Plug HW-23`, dan LCL masuk ke Rampa `D1–D5`.
4. **Clearing Dokumen, Pembayaran & K3 Un-Plug (Syarat Mutlak Keluar):**
   - **Bea Cukai & D/O:** Jalur Hijau -> `SPPB_CLEARED` + `DO_RELEASED`; Jalur Merah -> X-Ray / Behandle Blok E -> `Setujui LHP & Rilis SPPB`.
   - **Pendingin (Reefer):** Wajib klik `Lepas Steker & Terbitkan Nota` sebelum alat berat boleh melakukan `Lift-On` (jika belum dilepas -> diblokir oleh K3 Interlock `UNPLUG_REQUIRED`).
   - **Billing & Tarif:** Faktur LOLO/Penumpukan/Reefer/CFS harus dilunasi lewat `Bayar Lunas` agar hold `BILLING_UNPAID` terbuka.
5. **FIFO Auto-Pickup -> Lift-On -> Persetujuan Gate -> Scan Gate-Out (Tahap 4 -> Tahap 5):**
   - Setelah kontainer siap keluar (`SPPB + D/O + Billing Lunas`), sistem FIFO otomatis menerbitkan order penjemputan (`PG-PU-...`), atau operator melakukan klaim jemput di Gate.
   - Alat berat melakukan `Lift-On` ke truk penjemput (atau di CFS Rampa `Selesai -> Gate-Out`) sehingga truk melaju ke area antre Gate-Out (**Tahap 4: Siap Scan Gate-Out**).
   - Di halaman **Gate & EIR Digital**, petugas Gate mengeklik `Setujui Keluar` (Zero-Reload tanpa lompatan layar), lalu memindai `Scan Out` / `Rilis Out` di `OUT-01..04`. Truk bergerak mulus melewati palang di **Peta 3D (Live)** dan masuk status final **Tahap 5** (`Selesai Keluar`) dengan catatan riwayat trip tersimpan utuh.

### B. Alur Kereta Api Intermodal 2-Arah (Strict Event-Driven)
- **Kondisi Awal Rel Kosong:** Baik `Track-01` (Inbound dari Tanjung Priok) maupun `Track-02` (Outbound menuju Tanjung Priok) berstatus `scheduled` (`visible = false` di kanvas 3D) sebelum ada aksi kedatangan.
- **Skenario Muat Ekspor** (`Track-02`): Klik `Datangkan Kereta Kosong` -> rangkaian gerbong datar panjang (`16.8 m`) masuk ke `Track-02` -> Tabel **2A** otomatis memilih kontainer ekspor prioritas (`in_yard`, moda `RAIL`, `NPE_ISSUED` / `SPPB_CLEARED`, bebas hold) -> klik `Muat Otomatis Sesuai Kapasitas Gerbong` / `Muat Kontainer Tercentang` / `Muat Sekarang` -> di 3D, RTG blok asal menaikkan box ke Truk Internal `CDP-TT-01` lalu `RTG-01` memindahkannya ke gerbong -> setelah selesai klik `Berangkatkan Kereta` -> waktu berangkat tercatat WIB dan rangkaian melaju keluar meninggalkan rel kosong.
- **Skenario Bongkar Impor** (`Track-01`): Klik `Datangkan Kereta Bawa Barang` -> manifest impor tiba di `Track-01` lengkap dengan rekomendasi blok tujuan (`rec_block`) -> pada Tabel **2B** klik `Bongkar Semua Otomatis` atau `Bongkar Sekarang` -> `RTG-01` & Truk Internal `CDP-TT-02` memindahkan kontainer langsung ke slot kosong blok tujuan masing-masing -> setelah kosong klik `Berangkatkan Kereta (Rel Kosong)`.

### C. Ketahanan Jaringan, DLQ, BCP & Keamanan API
- Setiap payload yang masuk ke `api/ingest_event.php` melewati **RBAC guard**, validasi **HMAC / OAuth 2.0**, **Rate Limiter** (Burst/Surge Guard), **Idempotency Replay Guard** (`event_id` duplikat tidak memicu proses ganda), dan deteksi mode **Simulasi Jaringan**.
- Saat jaringan `Server Offline` (**BCP Edge Buffer aktif**), transaksi diamankan sebagai `BUFFERED`; ketika tombol `Pulihkan Koneksi & Replay Buffer (RPO=0)` ditekan, seluruh antrean diproses ulang tanpa kehilangan data (Zero Data Loss / `RPO = 0`).
- Saat data tidak valid atau anomali (`DOC_DO_EXPIRED`, `VGM_OVERWEIGHT`, `SEAL_TAMPERED`, `CUSTOMS_DOC_MISMATCH`, `OCR_CHECKDIGIT_ERROR`, `GATE_OUT_INTERLOCK_BLOCK`), transaksi dikarantina ke `integration_dlq` (`QUARANTINED`), dimunculkan di banner merah **Tab 2** (`Proteksi Jaringan & Error (DLQ)`) maupun overlay **Peta 3D (Live)** dengan opsi tegas: `Tolak & Putar Balik (Cetak Berita Acara Penolakan)` atau `Atasi Masalah Sesuai SOP & Lanjutkan Operasi`.

---

## 5. Tanya-Jawab Kritis Sidang & Penguji (Terverifikasi Kode)

1. **T: Mengapa truk tidak langsung hilang setelah alat berat menurunkan atau menaikkan kontainer di Yard?**
   **J:** Sesuai prosedur terminal nyata, setelah Lift-Off atau Lift-On, truk berhenti di zona tunggu keluar (**Tahap 4: Siap Scan Gate-Out**). Gate-Out tidak boleh terbuka otomatis sebelum tagihan lunas (`BILLING_UNPAID` lepas), dokumen BC/DO lengkap, dan operator Gate menekan `Setujui Keluar` disusul `Scan Out` / `Rilis Out`. Barulah truk keluar di 3D dan masuk **Tahap 5** (`Selesai Keluar`).
2. **T: Bagaimana sistem mencegah penumpukan acak atau kontainer melayang di Yard 3D dan 2D?**
   **J:** Mesin `cidp_auto_assign_slot_stacking` membaca okupansi langsung dari tabel `containers` dan selalu mengisi dari **Tier 1** (lantai bawah) secara berurutan ke **Tier 4** sebelum bergeser ke row/bay berikutnya, mengecualikan slot yang terisi agar tidak terjadi tabrakan koordinat.
3. **T: Apa bedanya Label QR Gate Pass dengan Surat Jalan?**
   **J:** **Label QR Gate Pass** adalah tiket barcode/QR identitas masuk/keluar gerbang yang dipindai kamera Gate (`1x` pakai). **Surat Jalan Resmi (A4)** adalah dokumen pengantaran muatan untuk pengemudi saat keluar membawa/menyerahkan kargo, dicetak terpisah di **Milestone Truk** dan modul logistik terkait.
4. **T: Bagaimana cara kerja pengambilan kontainer dari lapangan jika antrean truk penjemput belum dibuat manual?**
   **J:** Sistem memiliki fungsi otomatis `cidp_auto_replenish_yard_pickup_preadvice` yang memilih kontainer siap ambil berdasarkan **umur timbun terlama (FIFO)** selama dokumen SPPB/D/O dan tagihan terpenuhi, lalu menerbitkan booking jemput (`PG-PU-...`) otomatis agar yard tidak penuh menumpuk.
5. **T: Jika jaringan ke server pusat putus atau ada pihak yang memalsukan payload API, apa buktinya sistem aman?**
   **J:** Di menu **Pre-Advice & Booking** tab `2. Proteksi Jaringan & Error (DLQ)`, penguji dapat menekan `Server Offline` lalu mencoba transaksi (otomatis masuk Edge Buffer `BUFFERED`) dan mengujinya kembali dengan `Pulihkan Koneksi & Replay Buffer (RPO=0)`; atau menekan tombol `Tamper HMAC (401)`, `Scope Salah (403)`, `Surge 12 Req`, dan `Paket Ganda` yang langsung diblokir oleh backend dan dicatat di audit log/DLQ.

---

## 6. Catatan Kejujuran Akademik (Scope & Batasan Prototipe)

Untuk menjaga akurasi akademik di hadapan dosen penguji ITL Trisakti, pemaparan wajib membedakan tiga kategori berikut secara terbuka (dirinci pada dokumen `docs/STATUS_IMPLEMENTASI.md` dan `docs/TABEL_ASUMSI_DEMO.md`):
1. **Aktif di prototipe (Live Web + MySQL):** Seluruh antarmuka operasional, transaksi CRUD, validasi 1x Barcode Gate, strict Gate-Out approval, FIFO auto-pickup, WO Alat & stacking Yard, 2-mode Kereta Api, Reefer 380V + K3 Un-Plug, CFS 5 Rampa, Depo Empty, Pelacakan & Milestone Truk 5 Tahap, CEISA/Billing internal, DLQ/BCP/RBAC/OAuth2/HMAC, Ekspor Excel/PDF/Cetak A4, Pengaturan 15 parameter live KPI, dan visualisasi Peta 3D WebGL.
2. **Simulasi Perangkat & Ekosistem:** Sensor fisik lapangan (kamera ANPR, jembatan timbang 80 ton, radar/RFID gantry, IoT Reefer LoRaWAN, X-Ray 6 MeV, Smart E-Seal `JT701`, frauscher as roda KA), koneksi produksi **CEISA 4.0 / INSW**, API langsung ke **Shipping Line / KAI Logistik / Pelabuhan**, serta handshake **Odoo ERP / Payment Gateway**.
3. **Asumsi Demo Akademik:** Angka luas terminal **35 Ha**, kapasitas **12.500 TEU**, **300 soket Reefer**, **6 lajur IN / 4 lajur OUT**, dan daftar tarif simulasi (`LOLO`, `Storage`, `Demurrage`, `Detention`, `Rail`, `CFS`) disusun khusus sebagai skenario uji akademik.
