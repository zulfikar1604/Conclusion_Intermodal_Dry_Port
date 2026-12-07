# Status Implementasi Tunggal — Conclusion Intermodal Dry Port (CIDP)

Dokumen ini adalah **rujukan tunggal** status implementasi prototipe untuk **README, PRD, Panduan Demo, dan Presentasi**.

> **Aturan Label Resmi (Hanya 3 Label):**
> 1. **Aktif di prototipe** — Halaman/modul benar-benar dapat dijalankan di web dan menyimpan/membaca data pada basis data MySQL lokal.
> 2. **Simulasi** — Antarmuka atau tombol pemicu berjalan di prototipe tanpa perangkat keras fisik atau sistem eksternal nyata.
> 3. **Belum tersedia** — Hanya tercantum dalam rancangan konseptual/dokumen, belum terhubung ke sistem produksi nyata.

---

## Matriks Status per Modul & Menu Aplikasi

| Menu di Sidebar | Area / Fungsi | Status | Keterangan Jujur (Aktual di Kode) |
|---|---|---|---|
| **Dashboard & KPI** (`beranda`) | Ringkasan KPI, grafik Chart.js, pelacak aset | **Aktif di prototipe** | Membaca data transaksi dari MySQL lokal. Metrik target (mis. SLA/SCADA/kapasitas 35 Ha) adalah *asumsi demo*. |
| **Peta 3D (Live)** (`twin`) | Visualisasi 3D yard, gate, CFS, dan rel | **Aktif di prototipe** | Membaca status MySQL lokal; pembaruan posisi digerakkan aksi web/simulator, bukan sensor IoT fisik. |
| **Simulator 3D** (`simulator`) | Eksplorasi visual 3D tanpa ubah data | **Simulasi** | Mode sandbox *read-only* di browser. |
| **Pre-Advice & Booking** (`integration`) | Pendaftaran booking awal (Impor/Ekspor/Empty), tiket barcode Gate Pass, jejak waktu WIB, resolusi SOP anomali nyata, antrean DLQ, & Mode Manual Darurat | **Aktif di prototipe** | Seluruh proses pendaftaran, barcode pass, resolusi SOP, DLQ retry, & jejak audit aktif di MySQL; tombol simulasi jaringan/chaos dummy telah dihapus. |
| **AI Agent Otonom** (`ai_agent`) | Asisten tanya-jawab operasional & grafik | **Aktif di prototipe** | Berjalan berbasis data MySQL & Chart.js serta persetujuan HITL (>= Rp 5 Jt); integrasi LLM eksternal opsional via API key. |
| **Milestone Truk** (`trucking`) | Monitoring progres 5 tahap truk eksternal & armada langsir internal | **Aktif di prototipe** | *(Menggantikan Appointment Truk)* Menyimpan dan menampilkan milestone pergerakan truk real-time dari MySQL lokal. |
| **Gate & EIR Digital** (`gate`) | Kamera Barcode Scanner Gate-In (1x) & Gate-Out (1x), fallback manual terlipat, status 10 lajur Plaza, & EDI CODECO | **Aktif di prototipe** *(Hardware fisik: **Simulasi**)* | Validasi barcode 1x IN/OUT, anti-ganda, auto-paid Odoo `[SRV-GATE-IN]`, serta syarat Gate-Out (`SPPB + D/O + Billing Lunas + Alat/CFS selesai`) aktif di MySQL; tab OCR & DCSA dummy sudah dihapus. |
| **Kereta & Manifest** (`intermodal`) | Peta GIS koridor Cikarang ↔ Tanjung Priok, konsolidasi manifest KA 2518/2519, status gerbong siding, & BAPLIE EDI | **Aktif di prototipe** *(KAI/Pelabuhan: **Simulasi**)* | Manifest rel, gerbong siding (terhubung ke WO Alat Berat), dan peta GIS (beserta fallback vektor offline) aktif di web & MySQL; uji as roda sintetis sudah dihapus. |
| **Yard Planning** (`yard`) | Penempatan slot Blok–Bay–Row–Tier & relokasi | **Aktif di prototipe** | Rekomendasi slot dan anti-bentrok slot aktif di MySQL. |
| **Alat & Work Order** (`alat`) | Antrean tunggal perintah kerja (`Lift-Off` / `Lift-On` / `Behandle` / `Relokasi`) & daftar status 15 MHE | **Aktif di prototipe** *(GPS/RTK alat: **Simulasi**)* | Eksekusi Work Order, pembebasan truk pengantar pasca Lift-Off, & interlock Reefer 380V aktif di MySQL; modal Dispatch & GPS refresh dummy sudah dihapus. |
| **Kontainer Kosong** (`empty_depot`) | Stok empty per pelayaran, cuci/repair, release FIFO, street turn, & reposisi | **Aktif di prototipe** | Seluruh modul siklus kontainer kosong (`Blok EMPTY`) aktif membaca & menulis ke MySQL dalam 1 layar. |
| **Lacak Kontainer** (`kontainer`) | Pelacakan status siklus hidup & histori event (*read-only*) | **Aktif di prototipe** | Menampilkan milestone siklus hidup, log event MySQL, & penunjuk *Next Action* satu arah. |
| **Pendingin (Reefer)** (`reefer`) | Pemantauan suhu, Auto-Plug `HW-23` 380V, Peta 300 Soket & Grafik 24J, serta tombol wajib `Un-Plug` K3 | **Aktif di prototipe** *(Sensor fisik: **Simulasi**)* | Status plug, tagihan kWh, grafik suhu, & interlock K3 sebelum `Lift-On` aktif di MySQL; panel trigger sensor sintetis & K3 Termal HUD sudah dihapus. |
| **Gudang CFS (LCL)** (`cfs`) | Stripping/stuffing LCL langsung di 5 Pintu Rampa `D1–D5` (`HW-06`), timbang `HW-21`, & muatan `Siap Diambil` | **Aktif di prototipe** *(Timbangan lantai: **Simulasi**)* | Job LCL 5 Rampa D1–D5, pemindahan box bekas LCL ke Blok EMPTY, & status muatan tersimpan di MySQL; matriks rak lama & tombol dummy `ENV-01` sudah dihapus. |
| **Scan QR / Box** (`scanner`) | Kamera webcam langsung, unggah gambar dokumen, & galeri kode DB (termasuk `Anomali Pre-Advice DB`) | **Aktif di prototipe** *(Webcam browser)* | Verifikasi kode ISO 6346 / SSCC-18 / Gate Pass / E-Seal nyata via backend & database; tab generator sampel palsu sudah dihapus. |
| **Bea Cukai & D/O** (`customs`) | Daftar CEISA 4.0, SPPB/NPE, Rilis D/O, NHI P2 & LHP, Gantry X-Ray 6 MeV (jalur MySQL), & tabel Smart E-Seal `JT701` | **Aktif di prototipe** *(Koneksi H2H CEISA/Line: **Simulasi**)* | Seluruh status pabean, X-Ray berbasis status DB, Behandle Blok E, BAP E-Seal A4, & rilis D/O aktif di MySQL; tombol Stempel BSrE & uji tamper sintetis sudah dihapus. |
| **Billing & Tarif** (`billing`) | Daftar faktur otomatis, pelunasan `Bayar Lunas` (lepas hold `BILLING_UNPAID`), cetak faktur A4, & sinkron Odoo ERP | **Aktif di prototipe** *(ERP/Bank: **Simulasi**)* | Perhitungan otomatis & pelunasan faktur aktif di MySQL; tab Kalkulator Tarif & Laporan Aging dummy sudah dihapus. |
| **Pengaturan** (`settings`) | Profil fasilitas, ambang toleransi SLA, manajemen user RBAC, daftar gateway, & inspektur tabel MySQL | **Aktif di prototipe** | Perubahan konfigurasi & user tersimpan di MySQL; tombol Ekspor JSON, Backup SQL palsu, & Ping Gateway dummy sudah dihapus. |

---

## Daftar Komponen yang **Belum tersedia** (Di Luar Lingkup Prototipe Lokal)

- Perangkat keras fisik lapangan (kamera ANPR/OCR, jembatan timbang 80 ton, antena UHF RFID, GPS/RTK alat berat, sensor gandar rel, sensor suhu LoRaWAN).
- Koneksi produksi ke **Bea Cukai (CEISA 4.0 / INSW)**.
- Koneksi EDI/API produksi ke **Shipping Line** (pre-advice, D/O, release order, persetujuan street turn).
- Koneksi produksi ke **Operator Kereta Api (KAI Logistik)** dan **Terminal Pelabuhan Laut**.
- **Payment Gateway** perbankan dan sistem perpajakan e-Faktur nyata.
