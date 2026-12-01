# Conclusion Intermodal Dry Port (CIDP) — Prototipe Sistem Operasional Dry Port

> **Peringatan Akademik & Batasan Prototipe:**  
> Aplikasi ini adalah **prototipe akademik** untuk mata kuliah *Teknologi dan Perangkat Lunak Logistik* (ITL Trisakti). **Sebagian besar data, pemicu sensor/perangkat keras, status Bea Cukai, jadwal kereta/pelabuhan, dan integrasi ERP/pembayaran dalam aplikasi ini merupakan simulasi lokal** di atas basis data MySQL, bukan koneksi produksi ke perangkat lapangan atau sistem eksternal nyata.

---

## 1. Tujuan Prototipe & Alur Utama

Prototipe ini mendemonstrasikan pengelolaan operasional *Dry Port* intermodal berbasis objek **kontainer**, pencatatan **event bertimestamp**, dan **aturan bisnis** di sistem untuk 5 alur utama:
1. **Inbound Impor (Isi):** Pre-Advice $\to$ Gate-In Pengantar $\to$ Penempatan Yard/CFS $\to$ Pemeriksaan PIB/SPPB & D/O $\to$ Pelunasan Tagihan $\to$ Gate-Out Truk Penjemput.
2. **Outbound Ekspor (Isi):** Booking & Release Order $\to$ Pengambilan Empty $\to$ Gate-In Ekspor (Booking + VGM + Seal) $\to$ PEB/NPE $\to$ Konsolidasi & Manifest Kereta/Truk ke Pelabuhan.
3. **Empty Return:** Validasi lokasi pengembalian $\to$ Inspeksi kondisi (EIR) $\to$ Klasifikasi (*Clean / Cleaning / Repair*) $\to$ Penumpukan per *shipping line* $\to$ Penghentian *detention*.
4. **Empty Release:** Alokasi stok *Available* ke *Release Order* $\to$ Penjemputan & Gate-Out kosong.
5. **Street Turn & Reposisi:** Pemanfaatan langsung kontainer kosong eks-impor untuk ekspor serta penyeimbangan stok min/maks.

---

## 2. Rujukan Dokumen Utama

* **[Status Implementasi Tunggal](docs/STATUS_IMPLEMENTASI.md)** — Daftar resmi status setiap modul (**Aktif di prototipe**, **Simulasi**, atau **Belum tersedia**).
* **[Tabel Asumsi Demo Tunggal](docs/TABEL_ASUMSI_DEMO.md)** — Acuan tunggal tarif, *free time*, kapasitas, berat, dan data contoh (`MSKU9182374`, truk `B 9481 UEK` / `B 9104 KLR`).
* **[Panduan Proyek & Arsitektur CIDP](docs/PANDUAN_PROYEK_CIDP.md)** — Ringkasan ruang lingkup akademik, pembagian peran tim, dan alur konseptual.
* **[Product Requirements Document (PRD)](docs/PRD_CONCLUSION_INTERMODAL_DRY_PORT.md)** — Kebutuhan fungsional, aturan bisnis, dan daftar modul.
* **[Panduan Live Demo End-to-End](docs/URUTAN_LIVE_DEMO_END_TO_END_CIDP.md)** — Skenario langkah demi langkah menggunakan satu alur kontainer baku.
* **Lampiran Teknis:** Spesifikasi OAuth/HMAC, skema database, JSON API, katalog hardware, dan daftar 50 aktivitas tersedia di folder [`docs/lampiran_teknis/`](docs/lampiran_teknis/).

---

## 3. Ringkasan Status Modul

| Kelompok Menu | Status | Ringkasan |
|---|---|---|
| **Dashboard & KPI**, **State Kontainer**, **Appointment Truk**, **Yard Planning**, **Kontainer Kosong**, **Gudang CFS**, **Pengaturan** | **Aktif di prototipe** | Membaca & menulis data langsung ke MySQL lokal. |
| **Gate & EIR Digital**, **Alat & Work Order**, **Kereta & Manifest**, **Pendingin (Reefer)**, **Billing & Tarif**, **Peta 3D (Live)** | **Aktif di prototipe** *(Pemicu sensor/eksternal: **Simulasi**)* | Logika & transaksi tersimpan di MySQL; pemicu kamera ANPR, timbangan 80T, GPS alat, LoRaWAN, KAI, dan ERP disimulasikan dari antarmuka web. |
| **Pre-Advice & Booking (Sandbox)**, **Bea Cukai & D/O**, **Scan QR / Box**, **Simulator 3D** | **Simulasi** | Menjalankan skenario & validasi aturan di lokal tanpa koneksi ke CEISA 4.0, EDI pelayaran, atau RFID UHF fisik. |
| **Integrasi Produksi (CEISA, KAI, Bank, Perangkat IoT Lapangan)** | **Belum tersedia** | Hanya tercantum pada dokumen desain dan lampiran teknis. |

---

## 4. Instalasi & Menjalankan di Lokal (XAMPP)

1. Simpan proyek ini ke folder `htdocs` XAMPP (misalnya `d:\xampp\htdocs\Conclusion_Intermodal_Dry_Port`).
2. Jalankan layanan **Apache** dan **MySQL** melalui XAMPP Control Panel.
3. Buat atau pastikan database **`cidp_yms`** tersedia di phpMyAdmin (impor skrip di folder `database/` bila baru pertama kali).
4. Untuk konfigurasi koneksi non-lokal atau variabel sensitif, salin `config/local.env.example.php` menjadi `config/local.env.php` (file ini diabaikan oleh Git). Untuk lokal XAMPP standar (`localhost`, user `root`, tanpa password), aplikasi langsung berjalan otomatis.
5. Buka aplikasi di browser:
   ```text
   http://localhost/Conclusion_Intermodal_Dry_Port/
   ```
6. **Akun Demo Lokal:** Pada halaman depan (`index.php`), klik tombol **Masuk Portal** lalu gunakan akun demo (`admin@cidp.ac.id` / `admin123` sesuai seed `database/cidp.sql`).
7. **Reset Data Demo:** Untuk mengembalikan kondisi awal siklus demo (135 stok kontainer contoh), gunakan tombol **Reset / Muat Ulang Stok** di menu **Gate & EIR Digital** atau **Pre-Advice & Booking**, atau panggil `api/dryport_action.php` (`action=seed_5flows`).

---

## 5. Keterbatasan Prototipe

* Tidak terhubung ke perangkat keras lapangan nyata (ANPR, jembatan timbang, RFID UHF, GPS/RTK, sensor rel).
* Tidak terhubung ke sistem produksi eksternal (Bea Cukai CEISA 4.0/INSW, EDI Shipping Line, PT KAI Logistik, maupun Payment Gateway perbankan).
* Seluruh angka tarif, *free time*, luas area, dan kapasitas merupakan **asumsi demo** akademik dan tidak dapat dijadikan acuan tarif atau regulasi resmi.
