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
| **Dashboard & KPI** (`beranda`) | Ringkasan KPI, grafik Chart.js, pelacak aset TOC (`PG-...` & no. kontainer), 5 Alur Operasional live-sync, & TAT nyata | **Aktif di prototipe** | Membaca data transaksi & konfigurasi **Pengaturan Tab 1** dari MySQL secara live (termasuk alert/rata-rata suhu Reefer tercolok aktif). Metrik target kapasitas 35 Ha adalah *asumsi demo*. |
| **Peta 3D (Live)** (`twin`) | Visualisasi 3D WebGL yard, gate, CFS, & rel KA 2-arah *event-driven* | **Aktif di prototipe** | Membaca status MySQL real-time beserta overlay penanganan anomali; pembaruan digerakkan aksi web/API, bukan sensor IoT fisik. URL lama `simulator`/`denah` otomatis diarahkan ke halaman ini. |
| **Pre-Advice & Booking** (`integration`) | Pendaftaran booking awal (+ auto-plat & guard anti-duplikat), tiket Label QR Gate Pass, Tab 2 Simulasi Error/Jaringan/Keamanan API (`DLQ` & `BCP RPO=0`), resolusi SOP/Berita Acara Penolakan, & Tab 3 Koneksi Cloud Odoo/OAuth 2.0 | **Aktif di prototipe** | Seluruh pendaftaran, antrean DLQ, BCP Edge Buffer offline replay, validasi HMAC/OAuth2/Rate Limiter, & resolusi SOP aktif di MySQL. |
| **AI Agent Otonom** (`ai_agent`) | Asisten tanya-jawab operasional & grafik | **Aktif di prototipe** | Berjalan berbasis data MySQL & Chart.js serta persetujuan HITL (>= Rp 5 Jt); integrasi LLM eksternal opsional via API key. |
| **Milestone Truk** (`trucking`) | Monitoring progres 5 tahap truk eksternal, FIFO auto-pickup (`PG-PU-...`), armada langsir internal, CTA Stage 4 dinamis, cetak Label QR/Surat Jalan, & ekspor Excel/PDF | **Aktif di prototipe** | *(Menggantikan Appointment Truk)* Menyimpan dan menampilkan milestone pergerakan truk real-time 5 tahap dari MySQL, tersinkron VMT Alat/Reefer & badge sidebar. |
| **Gate & EIR Digital** (`gate`) | Kamera Barcode Scanner Gate-In (1x) & Gate-Out (1x), fallback manual terlipat (dengan validasi kontainer), filter log gerbang, tombol zero-reload `Setujui Keluar`, cetak `Label QR`, Plaza 10 lajur, & EDI CODECO | **Aktif di prototipe** *(Hardware fisik: **Simulasi**)* | Validasi barcode 1x (`409 ALREADY_SCANNED`), auto-paid Odoo `[SRV-GATE-IN]`, serta syarat ketat Gate-Out (`SPPB + D/O + Billing Lunas + Setujui Keluar + Alat/CFS selesai`) aktif di MySQL. |
| **Kereta & Manifest** (`intermodal`) | Operasi KA 2-Arah *strict event-driven* (`Track-01` & `Track-02` kosong sebelum diklik), Tabel `2A` auto-pilih siap muat, Tabel `2B` bongkar langsung ke `rec_block`, animasi 3D `RTG-01` & `CDP-TT-01`/`02`, manifest BAPLIE EDI, & peta koridor | **Aktif di prototipe** *(KAI/Pelabuhan: **Simulasi**)* | Seluruh status kedatangan kosong/bawa barang, muat/bongkar tabel langsung, keberangkatan tepat waktu aksi WIB, dan manifest BAPLIE aktif di web & MySQL. |
| **Yard Planning** (`yard`) | Matriks okupansi `Blok–Bay–Row–Tier` 2D, `Auto-Slot Optimal` bottom-up (`Tier 1–4`), `Relokasi VMT`, Export Excel & Cetak A4 | **Aktif di prototipe** | Rekomendasi slot, anti-bentrok/anti-melayang, dan form relokasi VMT aktif penuh di MySQL. |
| **Alat & Work Order** (`alat`) | Antrean `Lift-Off` / `Lift-On` / `Behandle` / `Relokasi`, eksekusi massal berurutan, `Auto-Assign Operator per Blok Yard`, & inventaris 15 MHE | **Aktif di prototipe** *(GPS/RTK alat: **Simulasi**)* | Eksekusi Work Order, pembebasan truk pengantar ke antre Gate-Out pasca `Lift-Off`, kemajuan Milestone truk VMT, & interlock Reefer 380V aktif di MySQL. |
| **Kontainer Kosong** (`empty_depot`) | Antarmuka sederhana 1 layar `Blok EMPTY`: Stok & Cuci/Repair (`Siap Dipakai Ekspor`), `Pesanan Ekspor` FIFO, `Pakai Ulang Langsung` (*Street Turn*), & `Kirim / Minta Stok` (*Reposisi*) | **Aktif di prototipe** | Seluruh modul siklus kontainer kosong aktif membaca & menulis ke MySQL dalam 1 layar ringkas. |
| **Lacak Kontainer** (`kontainer`) | Pelacakan siklus hidup, filter KPI real-time (`Di Yard`, `Transit Gate`, `Di Rel KA`, `Sudah Keluar`), modal `Jejak` Audit Trail, & Ekspor Excel | **Aktif di prototipe** | Menampilkan KPI sinkron MySQL real-time & log event per detik WIB. |
| **Pendingin (Reefer)** (`reefer`) | 2 tab bersih: `1. Monitoring End-to-End & Paralel Reefer` (+ `+ Plug-In Baru`, `Auto-Plug HW-23`, wajib `Lepas Steker & Terbitkan Nota` K3 380V, `Cetak Berita Acara Suhu A4`) & `2. Peta 300 Soket (Real DB) & Grafik Suhu 24J` + `Log HACCP` | **Aktif di prototipe** (Sensor fisik: **Simulasi**) | Status plug, tagihan kWh, grafik suhu, alert suhu tercolok ke Dashboard, & interlock K3 (`UNPLUG_REQUIRED`) sebelum `Lift-On` aktif di MySQL. |
| **Gudang CFS (LCL)** (`cfs`) | Stripping/stuffing LCL langsung di 5 Pintu Rampa `D1–D5` (`HW-06`), timbang `HW-21`, `Ambil di Rampa ->`, & `Selesai -> Gate-Out` (terintegrasi lajur `OUT-02` Milestone Truk) | **Aktif di prototipe** *(Timbangan lantai: **Simulasi**)* | Job LCL 5 Rampa `D1–D5`, pemindahan box bekas LCL ke Blok EMPTY, & proses `lcl_pickup` Gate-Out tersimpan di MySQL. |
| **Scan QR / Box** (`scanner`) | Kamera webcam langsung, unggah gambar dokumen, log QA AIDC, & galeri kode DB (termasuk `Anomali Pre-Advice DB` -> `Uji Deteksi Gagal ->` & koreksi otomatis) | **Aktif di prototipe** *(Webcam browser)* | Verifikasi kode ISO 6346 / SSCC-18 / Gate Pass / E-Seal nyata via backend & database. |
| **Bea Cukai & D/O** (`customs`) | Daftar CEISA 4.0 (`Analisis Risiko Semua`), SPPB/NPE, Rilis D/O, NHI P2 & `Setujui LHP & Rilis SPPB`, `Pindai X-Ray 6 MeV`, & tabel `Smart GPS E-Seal (JT701)` (`Buka Segel` pasca-SPPB, `Uji Kawat Putus`, `Pasang Segel Ulang`, `Kunci GPS`) + `Cetak BAP E-Seal (A4)` | **Aktif di prototipe** *(Koneksi H2H CEISA/Line & GPS fisik: **Simulasi**)* | Seluruh status pabean, X-Ray berbasis status DB, Behandle Blok E, penguncian/pembukaan Smart E-Seal `JT701` (terhubung ke Jalur Merah & badge sidebar), BAP A4, serta rilis D/O tersimpan aktif di MySQL. |
| **Billing & Tarif** (`billing`) | Daftar faktur otomatis, pelunasan `Bayar Lunas` (lepas hold `BILLING_UNPAID`), cetak faktur resmi A4, & sinkron Odoo ERP (`Live Ping` & Sync) | **Aktif di prototipe** *(ERP/Bank: **Simulasi**)* | Perhitungan otomatis & pelunasan faktur aktif di MySQL dan tersinkron langsung ke syarat Gate-Out. |
| **Pengaturan** (`settings`) | Tab `Fasilitas & SLA` (15 parameter tersinkron live ke **Dashboard & KPI**), `User & RBAC` (termasuk RBAC kapabilitas API), `Gateway API & EDI`, `Hardware & Sensor`, `Basis Data & Log`, & `Bahasa & Lokalisasi` (ID/EN) | **Aktif di prototipe** | Seluruh 15 parameter `Fasilitas & SLA` tersimpan ke `system_thresholds` dan langsung menggerakkan target KPI Beranda & Milestone Truk. |

---

## Daftar Komponen yang **Belum tersedia** (Di Luar Lingkup Prototipe Lokal)

- Perangkat keras fisik lapangan (kamera ANPR/OCR, jembatan timbang 80 ton, antena UHF RFID, GPS/RTK alat berat, sensor gandar rel, sensor suhu LoRaWAN).
- Koneksi produksi ke **Bea Cukai (CEISA 4.0 / INSW)**.
- Koneksi EDI/API produksi ke **Shipping Line** (pre-advice, D/O, release order, persetujuan street turn).
- Koneksi produksi ke **Operator Kereta Api (KAI Logistik)** dan **Terminal Pelabuhan Laut**.
- **Payment Gateway** perbankan dan sistem perpajakan e-Faktur nyata.
