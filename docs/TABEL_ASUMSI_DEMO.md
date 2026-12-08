# Tabel Asumsi Demo Tunggal — Conclusion Intermodal Dry Port (CIDP)

Dokumen ini menjadi **satu-satunya acuan angka, tarif, kapasitas, dan data contoh** di seluruh dokumentasi (README, PRD, Panduan Demo, dan Presentasi).

> **Catatan Penting:** Seluruh angka di bawah ini berstatus **asumsi demo** untuk keperluan simulasi akademik di ITL Trisakti. Angka-angka ini **bukan tarif resmi operator, bukan kapasitas terukur lapangan nyata, dan bukan regulasi kepabeanan/pelabuhan yang mengikat**.

---

## 1. Asumsi Area, Kapasitas & Peralatan (Asumsi Demo)

| Parameter | Nilai di Prototipe | Keterangan |
|---|---|---|
| Luas kawasan terminal | **35 Ha** | Asumsi demo untuk visualisasi denah & tata letak |
| Kapasitas lapangan penumpukan (Yard) | **12.500 TEU** | Asumsi demo perhitungan persentase okupansi di dashboard |
| Lajur gerbang (Gate) | **6 Masuk (IN-01..06) / 4 Keluar (OUT-01..04)** | Asumsi demo pembagian jalur pada halaman Gate |
| Kapasitas jembatan timbang | **80 Ton** (rentang validasi ekspor VGM **3.000 – 38.000 kg**) | Asumsi demo validasi berat kontainer |
| Gudang konsolidasi (CFS LCL) | **5 Pintu Rampa langsung (D1–D5)** *(tanpa layout rak bertumpuk)* | Asumsi demo operasional CFS bongkar/ambil langsung |
| Area pendingin (Reefer) | **300 plug (kapasitas desain skenario)** | Dapat dikonfigurasi di Pengaturan Tab `Fasilitas & SLA` -> tersinkron ke KPI Dashboard |
| Baseline Reset Demo Penuh | **200 Pre-Advice** (`PG-001`..`PG-200`) (`seed_200_pregate`) + **5 jadwal KA** (`scheduled`) + **6 Release Order Empty** + **15 MHE idle** | Mencakup seluruh 12 kategori proses (50 Impor Dry Truk, 45 Ekspor Dry Truk, 15 Impor KA, 15 Ekspor KA, 15 LCL Impor, 10 LCL Ekspor, 12 Reefer Impor, 8 Reefer Ekspor, 6 DG Impor, 4 DG Ekspor, 15 Empty Return, 5 Reposisi Empty); truk penjemput FIFO (`PG-PU-...`) menyusul otomatis saat kontainer di yard siap diambil |

---

## 2. Asumsi Tarif & Free Time (Sesuai Implementasi `billing_tariffs` di Prototipe)

Seluruh nominal di bawah adalah **asumsi demo** yang tertanam di mesin billing prototipe (`api/dryport_flow_engine.php`):

| Kode Layanan | Komponen Biaya | Free Time *(Asumsi Demo)* | Tarif 20ft *(Asumsi Demo)* | Tarif 40ft / HC *(Asumsi Demo)* | Satuan |
|---|---|---|---|---|---|
| `LOLO_HANDLING` | Lift-On / Lift-Off & Gate VGM | 0 hari | Rp 275.000 | Rp 375.000 | per gerakan |
| `YARD_STORAGE` | Penumpukan Yard (Storage) | 5 hari | Rp 45.000 | Rp 75.000 | per hari (> free time) |
| `DEMURRAGE_IMPORT` | Demurrage Kontainer Isi | 5 hari | Rp 350.000 | Rp 550.000 | per hari (> 5 hari) |
| `DETENTION_BOX` | Detention Kontainer Kosong di Luar | 5 hari | Rp 300.000 | Rp 475.000 | per hari (> 5 hari) |
| `EMPTY_CLEANING` | Pencucian Kontainer Kosong | 0 hari | Rp 250.000 | Rp 350.000 | per box |
| `EMPTY_REPAIR_MIN` | Perbaikan Ringan/Sedang (EIR) | 0 hari | Rp 650.000 | Rp 950.000 | per estimasi |
| `RAIL_INTERMODAL` | Angkutan Kereta CIDP ↔ Pelabuhan | 0 hari | Rp 1.250.000 | Rp 1.850.000 | per trip |
| `CFS_SERVICE` | Jasa Job CFS & Putaway Palet | 0 hari | Rp 150.000 / job & Rp 35.000 / palet | Rp 150.000 / job & Rp 35.000 / palet | per job / palet |

---

## 3. Data Contoh Tunggal untuk Demo End-to-End (1 Kontainer Baku)

Agar seluruh dokumen dan presentasi tidak menggunakan nomor yang berbeda-beda, gunakan **satu contoh utama** berikut saat menjelaskan alur operasional:

| Atribut Contoh | Nilai Baku Demo |
|---|---|
| **Nomor Kontainer** | **`MSKU9182374`** |
| **Ukuran & Tipe** | **40FT HIGH CUBE (Dry)** |
| **Shipping Line / Pelayaran** | **Maersk Line** |
| **Pemilik Barang (Consignee)** | **PT Samudera Logistik Prima** |
| **Nomor B/L** | **`BL-MAEU-918237`** |
| **Plat Truk Pengantar (Drop-Off)** | **`B 9481 UEK`** *(keluar kosong setelah kontainer diturunkan)* |
| **Plat Truk Penjemput (Pick-Up)** | **`B 9104 KLR`** *(masuk membawa chassis kosong setelah dokumen lengkap)* |

### Urutan Keputusan Operasional Baku (`MSKU9182374`)

1. **Pre-Advice & Booking:** Data `MSKU9182374` tercatat berstatus *Expected* sebelum truk pengantar tiba, lengkap dengan Tiket Barcode Gate Pass dan pantauan di **Milestone Truk**.
2. **Kamera Barcode Gate-In (1x):** Truk `B 9481 UEK` memindai barcode tiket di Kamera Gate (`IN-01..06`), berat & EIR tercatat, tiket terkunci agar tidak bisa discan masuk ulang, dan biaya `[SRV-GATE-IN]` (`Rp 50.000 + PPN`) otomatis lunas di Odoo.
3. **Penempatan Yard / CFS:** Sistem menyarankan slot yard (Blok A/B; atau area khusus bila Reefer/Jalur Merah). Setelah alat berat menurunkan kontainer (*Lift-Off*), truk pengantar `B 9481 UEK` **langsung keluar sebagai chassis kosong**.
4. **Bea Cukai & D/O:** Status kepabeanan diproses (Jalur Hijau $\to$ **SPPB terbit**; bila Jalur Merah $\to$ ditahan untuk pemeriksaan fisik terlebih dahulu) dan pelayaran menerbitkan **D/O Released**.
5. **Pembayaran (Billing):** Biaya handling, timbang, dan penumpukan (bila melewati *free time* 5 hari) dilunasi.
6. **Keluar Terminal (Truk Penjemput / Kereta Rel):**
   - Untuk Impor: Truk penjemput `B 9104 KLR` masuk membawa chassis kosong -> alat berat menaikkan kontainer (Lift-On) -> Gate-Out diizinkan karena **SPPB + D/O + Tagihan Lunas** telah terpenuhi serta petugas menekan `Setujui Keluar` (lalu `Scan Out`).
   - *Untuk Ekspor:* Kontainer dimuat ke manifest kereta api menuju pelabuhan laut, bukan dijemput truk keluar gerbang.
