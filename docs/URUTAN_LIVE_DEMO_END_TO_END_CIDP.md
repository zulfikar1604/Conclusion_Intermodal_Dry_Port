# PANDUAN LIVE DEMO END-TO-END & SKENARIO UJI ERROR
## Conclusion Intermodal Dry Port (CIDP) — Urutan Langkah Operasional Lengkap

- **Pembaruan Terakhir:** 8 Desember 2026
- **Tujuan Dokumen:** Menjadi buku pegangan langkah-demi-langkah (step-by-step) saat mendemokan aplikasi **CIDP 35 Ha** dari awal hingga selesai — mulai dari konfigurasi Pengaturan live ke Dashboard, siklus Truk & Yard/Alat, Reefer 380V, CFS LCL, Depo Kontainer Kosong, Kereta Api 2-Arah Strict Event-Driven, Milestone Truk & Strict Gate-Out, hingga **Uji Simulasi Error, Keamanan API, BCP Offline, dan Penanganan Anomali SOP**.

> **Tips Presentasi Lancar:** Ikuti urutan **Tahap 0 -> Tahap 7** di bawah ini secara beruntun agar setiap layar saling terhubung dengan data transaksi nyata di MySQL dan animasi 3D WebGL.

---

## TAHAP 0 — Persiapan Awal, Cek Baseline 200 Pre-Advice & Pengaturan Live KPI

1. **Sinkronisasi Parameter Sistem -> Dashboard Live (Pengaturan -> Dashboard & KPI):**
   - Buka menu **Pengaturan** -> tab `Fasilitas & SLA`.
   - Amati 15 parameter utama terminal (seperti `Kapasitas Yard`, `Target Truck TAT`, `Target Dwelling`, `Plug Reefer Aktif`, `Ambang Hotspot Reefer`, dll.).
   - (Opsional Demo Live) Ubah salah satu nilai parameter (misal Target Truck TAT atau Target Dwelling), lalu klik `Simpan Parameter & Bahasa Sistem`.
   - Buka menu **Dashboard & KPI**: pastikan nilai target pada kartu KPI, **TAT Truk nyata**, dan indikator peringatan langsung mengikuti perubahan dari **Pengaturan** (bukan angka statis).
2. **Cek Kondisi Awal 200 Pre-Advice & Rel Kosong:**
   - Buka menu **Pre-Advice & Booking** -> tab `1. Daftar Booking Pre-Advice (EDI)`.
   - Dalam kondisi baseline reset (`seed_200_pregate`), sistem menyediakan **200 Pre-Advice** (`PG-001`..`PG-200`) siap dipindai untuk seluruh jenis proses (Impor/Ekspor Dry, KA `2518–2522`, LCL CFS, Reefer, DG, Empty Return, & Reposisi).
   - Buka **Peta 3D (Live)** atau **Kereta & Manifest**: pastikan jalur rel `Track-01` & `Track-02` tampak **kosong** (belum ada kereta sebelum tombol kedatangan ditekan).

---

## TAHAP 1 — Buat Booking Pre-Advice Manual & Scan Kamera Gate-In (1x)

### Langkah 1A — Buat Booking Baru (Atau Gunakan Pre-Advice PG-...)
1. Masuk ke menu **Pre-Advice & Booking** -> panel `Registrasi Pre-Advice / Booking`.
2. Isi form:
   - `Alur Pergerakan` (wajib): pilih misal `3.1 Inbound Impor (Isi)` atau `3.2 Outbound Ekspor (Isi)`.
   - `No. Kontainer` (wajib): masukkan nomor unik baru (misal `MAEU8812345`). Sistem otomatis menolak jika nomor kontainer sedang aktif di dalam terminal.
   - `Plat Truk`: boleh diisi manual (misal `B 9481 UEK`) atau **dibiarkan kosong** (sistem otomatis menghasilkan pelat truk unik anti-tabrakan).
   - `Shipping Line`, `No. BL atau Booking` (wajib), `Consignee / Shipper`, `Ukuran`, `Tipe Kargo`.
3. Klik `Simpan + Jejak Audit`.
4. Data langsung muncul di daftar Pre-Advice dengan kode tiket `PG-...`, status awal di **Milestone Truk** masuk **Tahap 1** (`1. Pre-Advice / Antre Gate`).

### Langkah 1B — Cetak Label QR Gate Pass & Scan Kamera Gate-In (1x)
1. Buka menu **Gate & EIR Digital** (atau klik tombol `Gate-In (Masuk)` / `Tahap 2: Kamera Scan Gate ->`).
2. Pada **Plaza Gate 10 Lajur** atau tabel antrean, klik `Label QR` untuk melihat/mencetak **Label QR Gate Pass** resmi (termasuk barcode tiket `PG-...` & nomor kontainer; berbeda dari Surat Jalan).
3. Pada blok `Pemindai Kamera Barcode / QR Gate-In & Gate-Out`, pilih mode `Gate-In (Masuk)`:
   - Gunakan tombol `Scan Masuk` (atau aktifkan `Nyalakan Kamera Gate` untuk pindai webcam/gambar, atau pilih tiket `PG-...`).
   - Pastikan **berat timbangan VGM 80T** terbaca valid dan Gate-In berhasil.
   - Biaya gerbang `[SRV-GATE-IN]` langsung tercatat lunas di **Billing & Tarif**, dan **Milestone Truk** maju ke **Tahap 2** (`2. Gate-In / Timbang VGM`).
4. **Uji Anti-Duplikasi Gate-In (Opsional Demo Cepat):** Coba scan ulang tiket `PG-...` yang sama -> sistem menolak tegas dengan kode `409 ALREADY_SCANNED` agar satu tiket tidak bisa dipakai masuk dua kali.

> **Catatan Mode Manual Darurat:** Jika kamera/scanner tidak tersedia, buka panel terlipat `Tampilkan Mode Manual` -> isi form Gate-In manual -> klik `Simpan Manual Gate-In & Buka Palang ->`.

---

## TAHAP 2 — Penumpukan Yard, Work Order Alat Berat & Digital Twin 3D Real-Time

1. Buka menu **Alat & Work Order** -> bagian `Work Order Alat Berat`.
2. Opsional: klik `Auto-Assign Operator per Blok Yard` untuk menugaskan operator ke setiap blok secara seimbang.
3. Pilih Work Order `Lift-Off` untuk kontainer yang baru masuk:
   - Klik `Eksekusi WO` untuk memproses satu per satu, atau klik `Eksekusi Massal Work Order Lift-Off (Masuk Yard)` jika memproses beberapa kontainer sekaligus.
   - Sistem menempatkan kontainer secara vertikal dari bawah ke atas (`Tier 1 -> Tier 4`) anti-bentrok dan anti-melayang.
   - **Dampak Otomatis Setelah Lift-Off:**
     - Truk pengantar kosong langsung diarahkan antre menuju Gate-Out (**Milestone Truk Tahap 4:** `4. Siap Scan Gate-Out`).
     - Status kontainer berubah menjadi `in_yard` (atau diarahkan ke Rampa **CFS** `D1–D5` / plug **Reefer 380V** sesuai jenis kargonya).
     - Animasi alat berat dan penumpukan box langsung tampil sinkron di **Peta 3D (Live)**.
4. Buka menu **Yard Planning** untuk memverifikasi slot & melakukan relokasi jika dibutuhkan:
   - Klik bay pada `Matriks Okupansi & Penampang Yard Real-Time` (mendukung `Pop-out Bay 2D`, `Export Excel`, dan `Cetak A4`).
   - Klik `Shifting / Relokasi Slot` -> klik `Auto-Slot Optimal` (atau isi tujuan Blok–Bay–Row–Tier) -> klik `Tetapkan Slot & Kirim WO`.
   - Untuk relokasi langsung oleh operator VMT tanpa pindah halaman, klik `Relokasi VMT` -> pilih slot tujuan -> klik `Eksekusi Relokasi`. (Aksi VMT ini otomatis memajukan status Milestone Truk bila terkait operasi truk).

---

## TAHAP 3 — Modul Khusus: Reefer 380V (2 Tab), Gudang CFS LCL & Depo Empty

Jalankan modul yang relevan dengan tipe kargo yang didemokan:

### 3A. Pendingin (Reefer) — 2 Tab Bersih & Interlock K3 380V
1. Buka menu **Pendingin (Reefer)** (kini terdiri dari **2 tab inti** tanpa panel duplikat):
   - Tab `1. Monitoring End-to-End & Paralel Reefer`: pantau suhu supply/setpoint, kWh listrik, dan status alarm aktif.
   - Tab `2. Peta 300 Soket (Real DB) & Grafik Suhu 24J`: lihat peta soket real DB dan tren suhu 24 jam.
2. Untuk mencolokkan kontainer Reefer baru: klik `+ Plug-In Baru` -> pilih kontainer & soket -> klik `Konfirmasi Plug-In`. (Tindakan Plug-In ini tercatat di telemetry dan menyinkronkan alert suhu ke Dashboard hanya untuk unit aktif yang sedang tercolok).
3. Untuk mengeluarkan kontainer Reefer (Wajib K3):
   - Klik `Lepas Steker & Terbitkan Nota` (sistem memutus aliran listrik 380V, mencatat pemakaian kWh ke tagihan Billing, dan membuka kunci K3 `UNPLUG_REQUIRED`).
   - Klik `Cetak Berita Acara Suhu (A4)` atau `Log HACCP` bila perlu bukti audit rantai dingin.

### 3B. Gudang CFS (LCL) — 5 Pintu Rampa (D1–D5)
1. Buka menu **Gudang CFS (LCL)**.
2. Pada bagian `1. 5 Pintu Rampa Gudang LCL (D1 – D5)`, lihat truk/kontainer yang bersandar di rampa (atau aktifkan via `Auto HW-06`).
3. Klik `+ Timbang Kargo (HW-21)` untuk menimbang partai barang LCL dan menerbitkan **label barcode** `SSCC-18` -> `Simpan & Terbitkan SSCC`.
4. Pada `2. Muatan LCL Gudang`, klik `Ambil di Rampa ->` saat muatan siap diserahkan ke truk penjemput, lalu klik `Selesai -> Gate-Out` setelah selesai muat. Kotak bekas stripping otomatis tercatat dan diarahkan ke `Blok EMPTY`.

### 3C. Depo Kontainer Kosong (Blok EMPTY) — Alur 1 Layar Sederhana
1. Buka menu **Kontainer Kosong** -> terbagi menjadi **2 bagian inti**:
   - `1. Stok Kontainer Kosong`: gunakan filter (`Semua`, `Siap Pakai`, `Dipesan`, `Cuci / Repair`, `Akan Datang`, `Sudah Keluar`). Box yang selesai dicuci/perbaikan dapat langsung ditandai `Siap Dipakai Ekspor`.
   - `2. Pesanan & Pengeluaran Box Kosong`: pilih kebutuhan melalui tombol:
     - `Pesanan Ekspor`: alokasi box kosong `Siap Pakai` berdasarkan urutan **FIFO** untuk booking shipper ekspor.
     - `Pakai Ulang Langsung` (Street Turn): setujui kontainer impor yang baru dikosongkan agar langsung dipakai muat ekspor tanpa kembali menumpuk di depo.
     - `Kirim / Minta Stok` (Reposisi): isi form `Kirim Order Stok` untuk mengirim atau menarik stok kontainer kosong antar-depo / pelabuhan.

---

## TAHAP 4 — Kereta Api Intermodal 2-Arah (Strict Event-Driven)

1. Buka menu **Kereta & Manifest** (dan siapkan **Peta 3D (Live)** di tab/layar lain bila ingin memamerkan animasi 3D bersamaan):
   - Amati kondisi awal: `Track-01` & `Track-02` dalam status **Rel Kosong** (`scheduled`), tidak ada lokomotif atau gerbong tampil di kanvas 3D.
2. **Skenario Muat Ekspor ke Pelabuhan (Track-02):**
   - Klik `Datangkan Kereta Kosong` -> konfirmasi -> rangkaian gerbong datar kosong (`16.8 m`) masuk melaju ke `Track-02` (timestamp tercatat tepat saat aksi dijalankan).
   - Lihat Tabel `2A. Kontainer Siap Muat -> KA ...`: baris berprioritas tinggi (`in_yard`, moda `RAIL`, `NPE_ISSUED` / `SPPB_CLEARED`, tanpa hold) otomatis tercentang.
   - Klik `Muat Otomatis Sesuai Kapasitas Gerbong` (atau pilih baris lalu klik `Muat Kontainer Tercentang`, atau `Muat Sekarang` per baris).
   - Di **Peta 3D (Live)**, amati RTG/Alat blok asal memindahkan kontainer ke Truk Internal `CDP-TT-01` menuju sisi rel, lalu `RTG-01` menaikkan box ke gerbong `Track-02`.
   - Setelah gerbong siap/penuh, klik `Berangkatkan Kereta` -> rangkaian kereta berjalan keluar di kanvas 3D lalu menghilang dari rel. Di bagian bawah `Manifest Kereta Berangkat & Konfirmasi Gate-In Pelabuhan`, dapat diklik `Konfirmasi Kedatangan Pelabuhan` bila kereta tiba di Tanjung Priok.
3. **Skenario Bongkar Impor dari Pelabuhan (Track-01):**
   - Klik `Datangkan Kereta Bawa Barang` -> kereta impor bersandar di `Track-01` membawa daftar kontainer lengkap beserta blok tujuan masing-masing (`rec_block`).
   - Pada Tabel `2B. Muatan Kereta Datang -> Yard`, klik `Bongkar Semua Otomatis` (atau `Bongkar Sekarang` per kontainer).
   - Di **Peta 3D (Live)**, `RTG-01` menurunkan box dari rel ke Truk Internal `CDP-TT-02`, yang langsung melaju ke blok tujuan (`Blok A` / `B` / `Reefer` / `DG` / `CFS`, tidak terpaku ke satu blok saja) untuk ditumpuk di slot kosong hasil `auto-slot`.
   - Setelah semua terangkut, klik `Berangkatkan Kereta (Rel Kosong)` hingga rel kembali bersih.

---

## TAHAP 5 — Bea Cukai, Billing, FIFO Auto-Pickup, Milestone Truk & Strict Gate-Out

### Langkah 5A — Penyelesaian Bea Cukai & Billing
1. Buka menu **Bea Cukai & D/O**:
   - Klik `Analisis Risiko Semua (CEISA)` untuk mengevaluasi jalur kontainer (`SPPB_CLEARED` untuk Jalur Hijau / `RED_LANE` untuk Jalur Merah).
   - Jika ada box Jalur Merah / perlu pemeriksaan: klik `Pindai X-Ray 6 MeV` -> lanjutkan pemeriksaan fisik Behandle Blok E -> klik `Setujui LHP & Rilis SPPB`. Pastikan status **D/O Released** aktif.
   - Pada bagian `3. Smart GPS E-Seal (JT701)` (segel elektronik pengawas koridor PLP Priok <-> CIDP):
     - Sebelum `SPPB_CLEARED` terbit, tombol `Buka Segel` otomatis memblokir (`ESEAL_SPPB_REQUIRED`).
     - Setelah SPPB terbit, klik `Buka Segel` -> status tersimpan permanen di DB menjadi `UNLOCKED` (lalu tombol berubah ke `Kunci GPS`), dan bisa dicetak bukti resminya lewat tombol `BAP` / `Cetak BAP E-Seal (A4)`.
2. Buka menu **Billing & Tarif**:
   - Pada tab `Daftar Faktur & Invoice`, temukan tagihan terkait (Handling/Storage/Reefer/CFS/Rail).
   - Klik `Bayar Lunas` -> hold `BILLING_UNPAID` terbuka otomatis dan sinkron ke ledger `Integrasi Odoo ERP` (bisa dicoba `Test Koneksi Ulang (Live Ping)` dan `Cetak Dokumen Resmi (A4)`).

### Langkah 5B — FIFO Auto-Pickup, Milestone Truk (5 Tahap) & Strict Gate-Out
1. **Bukti Auto-Pickup FIFO:** Untuk kontainer Yard (`SPPB + D/O + Lunas`) atau box Empty yang paling lama menumpuk, sistem otomatis membuatkan jadwal truk penjemput (`PG-PU-...`). Cek melalui tombol `Lihat Daftar Pre-Gate & Pickup` di halaman **Milestone Truk**.
2. **Alur Angkut & Keluar (Lift-On -> Milestone Truk -> Gate-Out):**
   - Jika kontainer masih di Yard: buka **Alat & Work Order** -> eksekusi `Lift-On` (atau `Eksekusi Massal Lift-On ke Truk Penjemput`). (Untuk Reefer, pastikan steker sudah dilepas di modul Reefer lebih dulu).
   - Buka menu **Milestone Truk**:
     - Perhatikan badge dinamis di sidebar (`X Siap Out` / `X Aktif`).
     - Amati filter 5 tahap (`1. Pre-Advice / Antre Gate` -> `2. Gate-In / Timbang VGM` -> `3. Yard / Alat / CFS` -> `4. Siap Scan Gate-Out` -> `5. Selesai Keluar`).
     - Untuk truk di **Tahap 4**, tombol aksi otomatis menyesuaikan kondisi kekurangan/kesiapan:
       - `Bayar Tagihan ->` jika masih ada invoice tertunda,
       - `Setujui di Gate ->` jika lunas namun belum disetujui petugas Gate,
       - `Scan Gate-Out ->` jika sudah disetujui dan siap melintasi palang keluar.
     - Tersedia tombol `Cetak Surat Jalan Resmi (A4)`, `Cetak Label QR Gate Pass`, serta ekspor laporan `Excel` dan `PDF`.
3. **Persetujuan Tanpa Reload & Eksekusi Gate-Out (Gate & EIR Digital):**
   - Buka menu **Gate & EIR Digital** -> gunakan filter log aktivitas (`Perlu Setujui`, `Siap Rilis / Scan Out`, `Proses Yard (IN)`, `Tertahan Billing / Lock`, `Selesai Out`).
   - Klik `Setujui Keluar` pada truk yang sudah lunas: layar tetap diam pada posisi scroll (**Zero-Reload**).
   - Pilih mode `Gate-Out (Keluar)` / klik `Aktifkan Mode OUT`, lalu klik `Rilis Out` atau `Scan Out` (`Rp 0`).
   - Buka **Peta 3D (Live)**: truk bergerak keluar melewati lajur Gate-Out `OUT-01..04` dan menghilang dengan rapi setelah melewati portal. Milestone Truk tercatat **Tahap 5** (`5. Selesai Keluar`).

---

## TAHAP 6 — Pelacakan Real-Time, Dashboard TOC & AI Agent

1. **Lacak Kontainer:**
   - Uji filter status real-time: `Semua`, `Di Yard`, `Transit Gate`, `Di Rel KA`, dan `Sudah Keluar`.
   - Klik `Jejak` pada baris kontainer yang baru selesai diproses untuk memverifikasi audit trail lengkap beserta waktu WIB aktual di setiap tahap, lalu coba ekspor `Excel`.
2. **Dashboard & KPI:**
   - Buka `Pelacakan Konsinyasi Peti Kemas` (**TOC Locator**): ketik nomor kontainer **ATAU** kode Pre-Advice (`PG-...`) -> klik `Lacak` -> sistem menampilkan posisi real-time termasuk tahap `READY_OUT` sebelum Gate-Out.
   - Amati pita `5 Alur Operasional` (`1 Gate-In Auto-Paid`, `2 Cek VGM 80T`, `3 Yard Blok A–E`, `4 Gudang LCL`, `5 Reefer 380V`, `6 Siding KA`) dan KPI `TAT Truk` & `Reefer` yang 100% sinkron dengan database live.
3. **AI Agent Otonom:**
   - Klik contoh pertanyaan cepat (seperti "Dwelling time berapa sekarang?" atau "Tampilkan grafik okupansi blok!") untuk mendemokan asisten berbasis MySQL.

---

## TAHAP 7 — Skenario Uji Simulasi Error, Keamanan API, BCP & Penanganan SOP

Tahap ini **wajib ditunjukkan** saat penguji bertanya: *"Bagaimana jika terjadi error data, tagihan belum dibayar, jaringan terputus, atau serangan API?"*

### Skenario 7A — Uji 6 Anomali Dokumen/Fisik & SOP Penyelesaian (Pre-Advice & Booking Tab 2)
1. Buka **Pre-Advice & Booking** -> tab `2. Proteksi Jaringan & Error (DLQ)` -> panel `Uji Simulasi Error, Keamanan & Gangguan Jaringan`.
2. Pilih jenis anomali pada dropdown (`simAnomalyTypeSelect`), lalu klik `Picu Simulasi Anomali & Lihat SOP`:
   - `DOC_DO_EXPIRED`: e-DO pelayaran sudah kedaluwarsa saat Gate-In.
   - `VGM_OVERWEIGHT`: berat timbangan jembatan 80T melebihi batas legal (`> 38.000 kg` / over capacity).
   - `SEAL_TAMPERED`: segel pelayaran / Smart E-Seal `JT701` terdeteksi putus/rusak.
   - `CUSTOMS_DOC_MISMATCH`: dokumen BC 2.3 tidak cocok dengan manifest/CEISA.
   - `OCR_CHECKDIGIT_ERROR`: kode digit cek ISO 6346 container salah baca / tidak valid.
   - `GATE_OUT_INTERLOCK_BLOCK`: truk memaksa Gate-Out saat tagihan belum lunas atau SPPB belum rilis.
3. Sistem memunculkan banner alert merah (juga sinkron di **Peta 3D (Live)**) dan memasukkan event ke **Antrean Error (DLQ)**. Tunjukkan dua opsi aksi resmi kepada penguji:
   - Klik `Tolak & Putar Balik (Cetak Berita Acara Penolakan)` -> sistem menolak kendaraan & membuka **Berita Acara Penolakan** (`Turn-Back Slip A4`, tombol `Cetak Slip BA (A4)`).
   - ATAU klik `Atasi Masalah Sesuai SOP & Lanjutkan Operasi` -> masalah diselesaikan dengan catatan audit dan alur operasional dapat berlanjut.

### Skenario 7B — Uji Gangguan Jaringan (BCP RPO=0) & Serangan Keamanan API
Masih di **Tab 2** (`Proteksi Jaringan & Error (DLQ)`):
1. **Simulasi Jaringan Putus & Pemulihan Tanpa Hilang Data (RPO=0):**
   - Klik `Server Offline` -> badge berubah menjadi `BCP EDGE BUFFER` dan muncul **Banner Merah Global** di atas semua halaman -> coba jalankan transaksi (misal simpan booking atau `Bayar Lunas` di Billing) -> muncul toast peringatan kuning dan event disimpan aman sebagai `BUFFERED` (bukan hilang/error fatal).
   - Klik `Simulasi Lag` untuk mengetes latensi nyata **1.500 ms** (muncul Banner Kuning Global), lalu pulihkan lewat `Pulihkan Normal Online` pada banner atau klik `Normal Online` dan `Pulihkan Koneksi & Replay Buffer (RPO=0)` -> seluruh paket buffer otomatis terproses FIFO (`RPO = 0`) dan banner global hilang.
2. **Uji Pertahanan Keamanan & Rate Limiting API (6 Tombol Uji Langsung — Terisolasi Sandbox `SIMU990...`):**
   - `Truk Ilegal (DLQ)`: mencoba masuk dengan plat fiktif `B 0000 XXX` -> ditolak HTTP `422` & dikarantina di DLQ.
   - `Tamper HMAC (401)`: memodifikasi payload berat timbangan pada aset sandbox -> ditolak HTTP `401`.
   - `Scope Salah (403)`: token gate mengakses event finansial pada aset sandbox -> ditolak HTTP `403`.
   - `Surge 12 Req`: menembak 12 request serentak -> 6 diproses & 6 ditahan Buffer (`RS-01`/`RS-02` tetap kembali `idle`).
   - `Timeout 504 CEISA`: simulasi timeout 3.000 ms pada aset sandbox -> masuk antrean DLQ tanpa mengunci kontainer `in_yard` live.
   - `Paket Ganda`: simulasi duplikat idempotency pada aset sandbox (`processed_events`) -> tidak menduplikasi transaksi.
   - *(Setelah pengujian, tutup baris uji di tabel DLQ lewat `SOP Atasi` / `Tolak & BA` atau `Pulihkan Koneksi & Replay Buffer (RPO=0)`)*.

### Skenario 7C — Uji Deteksi Anomali Scanner & Interlock Gate-Out
1. **Uji Kamera/Scanner Anomali (Scan QR / Box):**
   - Buka `Galeri Barcode & QR (Live DB)` -> klik filter `Anomali Pre-Advice DB`.
   - Klik `Uji Deteksi Gagal ->` pada item anomali -> sistem menampilkan alasan error pada Inspector Hasil Pemindaian beserta tombol koreksi `Koreksi ke ... ->` dan opsi cetak label ulang `Cetak Label QR`.
2. **Uji Interlock Gate-Out Terkunci:**
   - **Tagihan Belum Lunas:** Coba `Scan Out` / `Trigger Pencocokan & Buka Palang Gate-Out` saat invoice masih `PENDING` -> diblokir `BILLING_UNPAID` (`402/409`).
   - **Belum Disetujui Petugas Gate:** Setelah invoice lunas, coba `Scan Out` sebelum mengeklik `Setujui Keluar` -> sistem menahan truk sampai approval gate diberikan.
   - **Reefer Masih Tercolok 380V (UNPLUG_REQUIRED):** Coba eksekusi `Lift-On` di **Alat & Work Order** untuk kontainer Reefer yang masih `PLUGGED_IN` -> ditolak otomatis sampai petugas mengeklik `Lepas Steker & Terbitkan Nota` di menu **Pendingin (Reefer)**.
3. **Uji Keamanan Form Manual & Hak Akses RBAC:**
   - Buka **Mode Manual Gate** -> masukkan nomor kontainer fiktif yang tidak ada di DB -> ditolak bersih tanpa merusak data.
   - Pada pojok kanan atas profil user (`Mode Simulasi Hak Akses`), ganti peran menjadi `Supir Armada` atau `Klien Shipper`, lalu coba aksi sensitif admin -> aksi API ditolak oleh RBAC (`cidp_enforce_api_capability`). (Kembalikan ke `Lead System Architect` setelah pengujian).

---

## Ringkasan Pengecekan Cepat (QA Presentation Cheat Sheet)

| Yang Ingin Dibuktikan ke Penguji | Menu / Tombol Kunci yang Diklik | Hasil Bukti Nyata di Sistem |
|---|---|---|
| **Parameter terminal dinamis** | **Pengaturan** Tab `Fasilitas & SLA` -> ubah angka -> `Simpan Parameter & Bahasa Sistem` -> cek **Dashboard & KPI** | Target & badge peringatan Dashboard ikut berubah seketika |
| **Tiket masuk aman anti-ganda** | **Gate & EIR Digital** -> `Label QR` -> `Scan Masuk` 2x tiket sama | Scan 1 masuk + tagihan gate lunas; Scan 2 ditolak `409 ALREADY_SCANNED` |
| **Stacking 3D/2D & VMT sinkron** | **Alat & Work Order** -> `Eksekusi Massal Work Order Lift-Off` / **Yard Planning** -> `Relokasi VMT` | Kontainer tersusun rapi dari `Tier 1`, truk pengantar bebas ke Gate-Out, 3D ikut bergerak |
| **KA 2-Arah 100% Event-Driven** | **Kereta & Manifest** -> `Datangkan Kereta Kosong` / `Datangkan Kereta Bawa Barang` -> `Muat Otomatis...` / `Bongkar Semua...` -> `Berangkatkan Kereta` | Rel & 3D kosong sebelum aksi; gerakan `RTG-01` & `CDP-TT-01` / `02` berjalan ke blok masing-masing; kereta menghilang saat berangkat |
| **Penjemputan otomatis FIFO** | Kontainer Impor lunas/SPPB & Empty Siap Pakai -> cek **Milestone Truk** -> `Lihat Daftar Pre-Gate & Pickup` | Order jemput `PG-PU-...` otomatis tercipta untuk kontainer terlama (FIFO) |
| **Pengeluaran truk tertib & tanpa reload** | **Billing** `Bayar Lunas` -> **Gate** filter `Perlu Setujui` -> `Setujui Keluar` -> `Scan Out` | Tanpa page reload; palang Gate-Out 3D terbuka; Milestone menjadi `5. Selesai Keluar` |
| **Perlindungan error, offline & API** | **Pre-Advice & Booking** Tab 2 DLQ -> pilih anomali / `Server Offline` / `Tamper HMAC (401)` / `Paket Ganda` | Terblokir/terbuffer aman + bisa diselesaikan via SOP atau `Pulihkan Koneksi & Replay Buffer (RPO=0)` |
