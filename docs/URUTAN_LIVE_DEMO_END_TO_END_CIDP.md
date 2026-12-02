# Panduan Live Demo End-to-End & Mitigasi Insiden — CIDP Dry Port

Dokumen ini adalah skenario demonstrasi resmi terpadu yang selaras dengan kode prototipe terbaru, [`STATUS_IMPLEMENTASI.md`](STATUS_IMPLEMENTASI.md), [`TABEL_ASUMSI_DEMO.md`](TABEL_ASUMSI_DEMO.md), dan [`PANDUAN_MASTER_PRESENTASI_FINAL_CIDP.md`](PANDUAN_MASTER_PRESENTASI_FINAL_CIDP.md).

> **Catatan Kejujuran Akademik:** Sampaikan kepada penguji bahwa seluruh aturan bisnis, status kontainer, tagihan, antrean, dan histori event aktif membaca/menulis ke **MySQL lokal**, sementara pemicu sensor/perangkat keras lapangan (`ANPR`, timbangan `80T`, `X-Ray`, `E-Seal`, `LoRaWAN`, `HW-06`), portal `CEISA 4.0`, `PT KAI`, dan `Odoo ERP` dijalankan melalui simulasi web terintegrasi.

---

## 1. Persiapan Sebelum Demo

1. Jalankan **Apache** dan **MySQL** di XAMPP, lalu buka `http://localhost/Conclusion_Intermodal_Dry_Port/`.
2. Klik **Masuk Portal** dan login menggunakan `admin@cidp.ac.id` / `admin123`.
3. Buka menu **Pre-Advice & Booking** -> klik tombol **Reset** di kanan atas untuk mengembalikan antrean 135 kontainer contoh (`MSKU9182374`, truk `B 9481 UEK`, `B 9104 KLR`, Rampa LCL, Reefer, Empty Depot, DLQ) ke kondisi awal bersih.

---

## 2. Alur Operasional Normal (End-to-End + Jalur Paralel)

### A. Jalur Utama FCL (`MSKU9182374`)
1. **Control Tower (`Dashboard & KPI` & `Peta 3D (Live)`):** Tunjukkan KPI utama, pita alur 8 tahap, `Pusat Pengecualian Operasional`, serta **Inspeksi Desain Slot Live (`KOSONG` vs `TERISI`)** pada **`Peta 3D (Live)`**.
2. **Pre-Advice & Appointment (`Pre-Advice & Booking` -> `Appointment Truk`):** Tunjukkan `MSKU9182374` sudah terdaftar *Expected* sebelum truk tiba (*Zero Re-Entry Data*), bersama jadwal truk pengantar **`B 9481 UEK`**.
3. **Gate-In (`Gate & EIR Digital`):** Pada **`Tahap 3 • Trigger Gate-In`**, masukkan truk pengantar **`B 9481 UEK`** (`MSKU9182374`). Sistem otomatis menagih & melunasi komponen Odoo **`[SRV-GATE-IN]` (`Rp 50.000 + PPN`, status `PAID`)**.
4. **Yard & Lift-Off (`Yard Planning` -> `Alat & Work Order`):** Tetapkan slot kosong di `Meja Kerja Yard Planner` -> jalankan Work Order **`Lift-Off`**.
   * **Keputusan Kritis:** Begitu `Lift-Off` selesai, truk pengantar **`B 9481 UEK`** langsung masuk daftar **`Siap Gate-Out`** sebagai **chassis kosong** (`Gate-Out Rp 0`).
5. **Bea Cukai, D/O & Billing (Paralel) (`Bea Cukai & D/O` + `Billing & Tarif`):**
   * Di **`Bea Cukai & D/O`** (1 layar): klik **`Cek CEISA`** / terbitkan **SPPB** dan klik **`Rilis D/O`**.
   * Di **`Billing & Tarif`**: tunjukkan komponen tagihan otomatis, lalu klik **`Bayar Lunas`** pada faktur `PENDING` untuk melepas hold **`BILLING_UNPAID`** (siap sinkron ke Odoo).
6. **Truk Penjemput, Lift-On, & Gate-Out / Kereta:**
   * *Impor keluar truk:* Di **`Gate & EIR Digital`**, masukkan truk penjemput **`B 9104 KLR`** (chassis kosong) -> selesaikan **`Lift-On`** di **`Alat & Work Order`** -> klik **`Trigger Pencocokan & Buka Palang Gate-Out (Rp 0) ->`**. Palang terbuka karena **`SPPB_CLEARED` + `D/O RELEASED` + `Billing PAID` + `Lift-On Selesai`** terpenuhi.
   * *Ekspor keluar kereta (`Kereta & Manifest`):* Klik **`Berangkatkan Manifest Kereta (KA 2519)`** -> uji sensor **`Frauscher Axle Counter RSR180`** (`126` As Roda) -> simulasi konfirmasi tiba di Pelabuhan Tanjung Priok.

### B. Jalur Khusus (Versi Sederhana Terbaru)
* **Gudang CFS (LCL) (1 Layar):** Masuk via `Gate-In` -> di **`Gudang CFS (LCL)`** deteksi otomatis **`Auto HW-06`** pada **`5 Pintu Rampa D1–D5`** -> klik **`Selesai Bongkar -> Gate-Out`** (kargo otomatis berstatus **`Siap Diambil`** dan box bekas LCL pindah otomatis ke **`Blok EMPTY`**). Untuk truk penjemput lokal: klik **`Ambil di Rampa ->`** -> **`Selesai Ambil -> Gate-Out`** (status **`Sudah Diambil`**) -> **`Gate-Out (Rp 0)`**. Terpantau live di **`Peta 3D (Live)`** preset **`LCL`**.
* **Pendingin (Reefer) (2 Tab + Wajib Un-Plug K3):** Masuk `Gate-In (IN-06)` -> **`Lift-Off RS-03`** ke **`Blok REEFER`** otomatis menyambungkan listrik **`380V`** (`HW-23`). Secara paralel berjalan **`HW-23` (`Ping Normal`)**, **`HW-16` Termal (`Scan Normal 64.8°C`)**, **`HW-14` ATS**, serta proses **`Bea Cukai`** & **`Billing`**. Sebelum `Lift-On`, wajib klik **`Un-Plug`** K3.
* **Kontainer Kosong (1 Layar):** **Bagian 1 Cuci/Repair** (`Selesai -> Siap Pakai`) -> **Bagian 2 Daftar Stok & Chip Pelayaran** -> **Bagian 3A Release Order** (`Alokasi Box (FIFO) ->`) & **Street Turn** (`Setujui Pakai Langsung`) -> **Bagian 3B Reposisi** (`Kirim Order Reposisi`).
* **Lacak & Pendukung:** **`Lacak Kontainer`** (khusus pantau *read-only* + tautan **`Next Action`**), **`Scan QR / Box`**, dan **`AI Agent Otonom`**.

---

## 3. Ringkasan Simulasi Gangguan, Hasil & Cara Mengatasinya

| Kategori Gangguan | Menu & Tombol Pemicu | Hasil Sistem (Proteksi / Interlock) | Cara Mengatasinya di Aplikasi |
| :--- | :--- | :--- | :--- |
| **6 Anomali Gate / Dokumen** | **`Pre-Advice & Booking`** -> `1. e-DO Expired`, `2. Salah Kontainer`, `3. Overload VGM`, `4. Segel Putus`, `5. BC 2.3 Mismatch`, `6. Belum Lunas` | Muncul panel merah **`INTERLOCK AKTIF — TERTAHAN`** (sinkron pula di **`Peta 3D (Live)`**); palang gate / WO `RS-02` terkunci. | Pilih **Opsi A (`Tolak & Putar Balik`)** untuk terbit **`BA-TOLAK/CIDP/...`** atau **Opsi B (`Atasi Masalah Sesuai SOP`)** untuk amandemen/reseal/korek dokumen & lanjut operasi. |
| **Gate-Out Prematur** | **`Gate & EIR Digital`** -> coba Gate-Out sebelum `Lift-Off`/`Rampa`/`SPPB`/`D/O`/`Billing Lunas`/`Un-Plug` | Truk tidak masuk daftar siap keluar / ditolak **`Gate-Out Ditolak Otomatis`** dengan rincian syarat yang kurang. | Selesaikan tahap yang kurang (`Alat Berat`, `Gudang CFS`, `Bea Cukai`, `Billing`, atau `Reefer Un-Plug`) lalu ulangi Gate-Out. |
| **Jalur Merah (`NHI P2`) & X-Ray** | **`Bea Cukai & D/O`** -> klik **`NHI P2`** -> pilih **`Citra B/C`** & klik **`Pindai X-Ray 6 MeV`** | Box ditahan ke **Blok E (Behandle)**, warna box merah di 3D, `Gate-Out` & `Muat KA` dikunci. | Jika ada **`WO Blok E ->`**, selesaikan di `Alat & Work Order` -> periksa 4 Bay Behandle -> klik **`Input LHP ->`** -> status bersih **`SPPB`** + **`Rilis D/O`**. |
| **Kawat E-Seal Putus** | **`Bea Cukai & D/O`** -> Bagian 3 -> klik **`Uji Putus Kawat`** | Alarm tamper segel **`HW #26 JT701`** aktif & insiden tercatat di log keamanan. | Periksa segel -> klik **`Reset Normal`** -> verifikasi **`Stempel BSrE`**. |
| **Alarm Suhu / Trip Termal / PLN Mati** | **`Pendingin (Reefer)`** -> `Alarm` (`HW-23`), `Trip 87.4°C` (`HW-16`), `Uji Transfer ATS` (`HW-14`), atau `Lift-On` saat masih tercolok | Muncul **`Alarm Reefer (KRITIS)`** di `Dashboard & KPI`, trip solenoid K3 (>85°C), atau WO `Lift-On` diblokir **`Steker 380V Aktif`**. | Klik **`Ping Normal`** / **`Scan Normal (64.8°C)`** / **`Cold Chain Rescue`** di AI Agent; untuk **`Lift-On`**, klik **`Cabut Steker 380V ->`** lalu **`Un-Plug`**. |
| **Server Lag / Offline / Timeout CEISA / DLQ** | **`Pre-Advice & Booking`** -> `Server Lag 1.5s`, `Offline`, `Timeout 504 CEISA`, Tab 2 (`401`, `403`, `422`, `Cegah Kirim Ganda`, `12 Req`) | Transaksi masuk antrean **`BUFFERED`** / **`QUARANTINED`** tanpa data hilang & cegah ganda idempotency aktif. | Saat offline pakai **`Mode Darurat Input Manual`**. Saat pulih, klik **`Normal Online (~24ms)`** -> **`Pulihkan Server & Flush Buffer`** / **`Coba Ulang Semua Gagal`** / Tab 3 **`Coba Ulang & Sync 2-Arah`**. |
| **Barcode/ISO Rusak & AI HITL >= Rp 5 Jt** | **`Scan QR / Box`** (`4 Uji Gagal`) & **`AI Agent Otonom`** -> `+` -> **`Uji HITL Billing (>=5Jt)`** | Barcode gagal ditolak (`FAILED`). Perintah AI Rp 6,5 Jt tertahan status **`HITL_PENDING`**. | Koreksi identitas/booking untuk scan; untuk AI, supervisor klik **`Setujui`** atau **`Tolak`** di chat / drawer **`Audit & Tools` (`Tab HITL`)**. |
