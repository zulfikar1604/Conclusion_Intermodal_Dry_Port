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
| **Pre-Advice & Booking** (`integration`) | Antrean pra-gate, pemicu sensor, simulasi server lag/offline | **Simulasi** | Memicu data ke MySQL lokal serta menyimulasikan lag, offline buffer, dan keamanan OAuth/HMAC di lingkungan lokal. |
| **AI Agent Otonom** (`ai_agent`) | Asisten tanya-jawab operasional & grafik | **Aktif di prototipe** | Berjalan berbasis aturan lokal; integrasi AI eksternal memerlukan kunci API opsional. |
| **Appointment Truk** (`trucking`) | Penjadwalan slot waktu kedatangan truk | **Aktif di prototipe** | Menyimpan dan menampilkan jadwal truk dari MySQL lokal. |
| **Gate & EIR Digital** (`gate`) | Gate-In truk pengantar, Gate-Out truk penjemput, EIR | **Aktif di prototipe** *(Pemicu hardware: **Simulasi**)* | Validasi aturan bisnis (SPPB + D/O + Lunas + Lift-On) aktif di MySQL; tombol kamera ANPR/OCR & jembatan timbang adalah **Simulasi**. |
| **Kereta & Manifest** (`intermodal`) | Konsolidasi ekspor, manifest kereta/truk, konfirmasi pelabuhan | **Aktif di prototipe** *(Koneksi KAI/Pelabuhan: **Simulasi**)* | Manifest & status tersimpan di MySQL; jadwal PT KAI dan konfirmasi Gate-In pelabuhan laut bersifat **Simulasi**. |
| **Yard Planning** (`yard`) | Penempatan slot Blok–Bay–Row–Tier & relokasi | **Aktif di prototipe** | Rekomendasi slot dan anti-bentrok slot aktif di MySQL. |
| **Alat & Work Order** (`alat`) | Antrean perintah kerja (Lift-Off / Lift-On / Pindah) | **Aktif di prototipe** *(GPS/RTK alat: **Simulasi**)* | Work Order & status operator aktif di MySQL; koordinat GPS alat berat adalah **Simulasi**. |
| **Kontainer Kosong** (`empty_depot`) | Stok empty per pelayaran, EIR repair, release, street turn, reposisi | **Aktif di prototipe** | Seluruh 5 tab modul kontainer kosong aktif membaca & menulis ke MySQL. |
| **State Kontainer** (`kontainer`) | Pelacakan status siklus hidup & histori event | **Aktif di prototipe** | Menampilkan state machine isi/kosong dan log event dari MySQL. |
| **Pendingin (Reefer)** (`reefer`) | Pemantauan suhu & colokan listrik reefer | **Aktif di prototipe** *(Sensor LoRaWAN: **Simulasi**)* | Status plug dan catatan suhu tersimpan di MySQL; sinyal sensor suhu adalah **Simulasi**. |
| **Gudang CFS (LCL)** (`cfs`) | Stripping/stuffing LCL & penempatan palet di rak | **Aktif di prototipe** *(Timbangan lantai/HHT: **Simulasi**)* | Job LCL dan okupansi 144 slot rak tersimpan di MySQL. |
| **Scan QR / Box** (`scanner`) | Pemindaian barcode palet SSCC / nomor kontainer | **Simulasi** | Menggunakan kamera webcam atau input manual browser; bukan portal RFID UHF industri. |
| **Bea Cukai & D/O** (`customs`) | Status PIB/PEB, Jalur Merah, SPPB/NPE, & rilis D/O | **Simulasi** | Data dan tombol keputusan tersimpan di MySQL lokal; **belum terhubung** ke CEISA 4.0 / INSW maupun EDI pelayaran nyata. |
| **Billing & Tarif** (`billing`) | Kalkulasi tarif, faktur, demurrage, detention, repair, pelunasan | **Aktif di prototipe** *(ERP/Bank: **Simulasi**)* | Perhitungan dan pelunasan faktur aktif di MySQL; koneksi Odoo/Payment Gateway tidak terhubung ke perbankan/pajak produksi. |
| **Pengaturan** (`settings`) | Profil, ambang batas operasional, dan reset data demo | **Aktif di prototipe** | Mengubah konfigurasi di MySQL lokal. |

---

## Daftar Komponen yang **Belum tersedia** (Di Luar Lingkup Prototipe Lokal)

- Perangkat keras fisik lapangan (kamera ANPR/OCR, jembatan timbang 80 ton, antena UHF RFID, GPS/RTK alat berat, sensor gandar rel, sensor suhu LoRaWAN).
- Koneksi produksi ke **Bea Cukai (CEISA 4.0 / INSW)**.
- Koneksi EDI/API produksi ke **Shipping Line** (pre-advice, D/O, release order, persetujuan street turn).
- Koneksi produksi ke **Operator Kereta Api (KAI Logistik)** dan **Terminal Pelabuhan Laut**.
- **Payment Gateway** perbankan dan sistem perpajakan e-Faktur nyata.
