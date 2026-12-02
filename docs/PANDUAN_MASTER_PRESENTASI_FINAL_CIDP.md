# 📘 PANDUAN FINAL PRESENTASI & LIVE DEMO END-TO-END
## Alur Operasional Normal, Jalur Paralel/Khusus, serta Simulasi Gangguan, Hasil & Cara Mengatasinya
### Conclusion Intermodal Dry Port (CIDP — 35 Hektar)

**Mata Kuliah:** Teknologi dan Perangkat Lunak Logistik — Semester 5 (ITL Trisakti)  
**Dosen Pengampu:** Dr. Tigor Franky, S.T., M.T.  
**Kelompok 7:** *Conclusion Supply Chain Consultant*  
**Akun Demo Portal:** `admin@cidp.ac.id` / `admin123` *(Login satu pintu via halaman awal -> Masuk Portal)*  

> **ATURAN PRAKTIS SAAT PRESENTASI LIVE DEMO:**
> 1. **1 Halaman = 1 Tanggung Jawab Jelas:** Panduan ini sudah diperbarui mengikuti penyederhanaan UI terbaru (menu **Lacak Kontainer**, **Gudang CFS (LCL)** 1 layar Rampa `D1–D5`, **Kontainer Kosong** 1 layar, **Bea Cukai & D/O** 1 layar, dan **Pendingin (Reefer)** 2 tab). Jangan lagi mencari tab lama yang sudah dihapus.
> 2. **Jujur Secara Akademik:** Sampaikan dengan jelas kepada penguji bahwa prototipe berjalan nyata di atas **MySQL lokal** (seluruh aturan bisnis, validasi blokir, stok, tarif, dan histori event tersimpan aktif), sedangkan pemicu sensor/perangkat keras lapangan (`ANPR`, timbangan `80T`, `X-Ray`, `E-Seal`, `LoRaWAN`, `HW-06`), portal `CEISA 4.0`, jadwal `PT KAI`, dan `Odoo ERP` dijalankan melalui tombol **Simulasi** terintegrasi.
> 3. **Bobot Mitigasi Risiko:** Setelah menunjukkan alur normal lancar, wajib peragakan **Simulasi Jika Terjadi Sesuatu** (Bagian 5) agar penguji melihat bagaimana sistem mengunci risiko (*interlock*), memberi informasi penyebabnya, dan menyediakan langkah penyelesaian resmi.

---

## 📌 BAGIAN 1: Peta Menu Sidebar Terbaru & Pembagian Peran 5 Presenter

Gunakan urutan kelompok menu resmi pada **Sidebar Kiri** (Bahasa Indonesia):

| Kluster Sidebar | Nama Menu Persis | Penanggung Jawab (PIC) | Fokus Demo (Alur Normal & Simulasi Masalah) |
| :--- | :--- | :--- | :--- |
| **0. DASHBOARD & 3D** | **Dashboard & KPI** | **1. Zulfikar** *(Ketua)* | KPI eksekutif (`OTIF`, `SCADA`, waktu layanan, omzet), pita alur visual, pelacak cepat, & **Pusat Pengecualian Operasional** *(menampilkan Alarm Reefer, Interlock Gate, DLQ, Customs Hold, Billing Unpaid)*. |
| **0. DASHBOARD & 3D** | **Peta 3D (Live)** *(+ tombol **Tour Simulator 3D (Sandbox)**)* | **1. Zulfikar** *(Standby Proyektor)* | Visualisasi 3D terminal 35 Ha (*event-driven*), kamera cepat (`Drone`, `LCL`, `Gate`, `Yard`, `Reefer`, `Rel KA`), **Inspeksi Desain Slot Live (Kosong vs Terisi)**, kendali MHE, operasi KA Siding, & **Banner Interlock Anomali 3D** (`Tolak` vs `Atasi SOP`). |
| **0. DASHBOARD & 3D** | **AI Agent Otonom** | **1. Zulfikar** *(Penutup)* | Asisten operasional berbasis **Google AI Studio / Gemini** & Chart.js, jalan pintas cepat (`Watchdog Auto-Fix`, `Cold Chain Rescue`, `Auto-Slot`, `Muat KA 2519`), serta **Uji HITL Billing (>= Rp 5 Jt)**. |
| **1. BOOKING, GATE & REL** | **Pre-Advice & Booking** | **3. Juan** *(dibantu Zulfikar)* | Antrean pra-kedatangan, **Uji Mitigasi 6 Kasus Anomali EDI/Gate**, **Network Simulator** (`Normal`, `Lag 1.5s`, `Offline`), **Picu Insiden Teknis**, **Mode Darurat Input Manual**, Tab **Antrean Error (DLQ)**, Tab **Koneksi Eksternal (Odoo & OAuth 2.0)**, & tombol **Reset** demo. |
| **1. BOOKING, GATE & REL** | **Appointment Truk** | **3. Juan** | Jadwal kedatangan truk berdasarkan misi (`IMPOR`, `EKSPOR`, `EMPTY_RETURN`, `REEFER`, `CFS_LCL`, `CFS_PICKUP`, `DG`) & filter status armada. |
| **1. BOOKING, GATE & REL** | **Gate & EIR Digital** | **2. Armansyah** | **Meja Tunggal Eksekusi Gate:** `Tahap 3 Trigger Gate-In` (`IN-01..06`, otomatis catat biaya Odoo `[SRV-GATE-IN]` `Rp 50.000 + PPN` status **PAID**) & `Tahap 8 Trigger Gate-Out` (`OUT-01..04`, **Rp 0**, blokir otomatis bila syarat belum terpenuhi). |
| **1. BOOKING, GATE & REL** | **Kereta & Manifest** | **3. Juan** | Konsolidasi muatan ekspor `SPPB_CLEARED` ke manifest **`KA 2519`**, keberangkatan ke Pelabuhan Tanjung Priok, konfirmasi tiba di pelabuhan, muat/bongkar gerbong manual, & **Frauscher Axle Counter RSR180 (`126` As Roda)**. |
| **2. YARD, ALAT & EMPTY** | **Yard Planning** | **3. Juan** | `Tahap 4 Meja Kerja Yard Planner`: penetapan slot kosong `Blok–Bay–Row–Tier` + **Auto-Slot Optimal**, matriks penampang 2D anti-bentrok, & **Shifting / Relokasi Slot**. |
| **2. YARD, ALAT & EMPTY** | **Alat & Work Order** | **2. Armansyah** | `Tahap 5 Daftar Tunggal Work Order Alat Berat` (**Lift-Off** menurunkan box -> membebaskan truk pengantar; **Lift-On** menaikkan box -> menyiagakan truk penjemput; plus **Interlock Cabut Steker Reefer 380V** & armada 15 unit MHE). |
| **2. YARD, ALAT & EMPTY** | **Kontainer Kosong** | **3. Juan** | **1 Layar Sederhana:** KPI stok, **Bagian 1 Cuci/Repair** (`Selesai -> Siap Pakai`), **Bagian 2 Daftar Stok & Chip Pelayaran**, **Bagian 3A Release Order & Street Turn**, **Bagian 3B Penyeimbangan Stok Reposisi**. |
| **2. YARD, ALAT & EMPTY** | **Lacak Kontainer** | **3. Juan** | Halaman pelacakan *read-only* (**tanpa tombol Gate-In ganda**) lengkap dengan penunjuk **`Next Action`** ke modul kerja terkait, filter zona, & riwayat perjalanan (*milestone*). |
| **2. YARD, ALAT & EMPTY** | **Pendingin (Reefer)** | **2. Armansyah** | **2 Tab Terfokus:** monitoring suhu & steker `380V`, kontrol 1-klik **`HW-23` LoRaWAN**, **`HW-16` Termal AI (Batas Trip `85°C`)**, **`HW-14` ATS Genset (`<10 dtk`)**, & tombol wajib **`Un-Plug` K3** sebelum `Lift-On`. |
| **3. CFS LCL & SCAN QR** | **Gudang CFS (LCL)** | **3. Juan** | **1 Layar Sederhana:** `5 Pintu Rampa (D1–D5)` dengan deteksi otomatis **`HW-06`** untuk **`Bongkar LCL`** & **`Ambil LCL`**, **`+ Timbang Kargo (HW-21)`**, serta daftar **Muatan LCL** (`Siap Diambil` / `Sudah Diambil`) yang tersambung langsung ke `Peta 3D`. |
| **3. CFS LCL & SCAN QR** | **Scan QR / Box** | **4. Naufal** | `Kamera Langsung`, `Unggah Gambar / Dokumen`, & **`Uji Sampel Instan`** (uji kode valid `Passed` vs 4 kasus `Uji Gagal`: salah check-digit ISO, salah SSCC, kawat segel putus, truk liar). |
| **4. DOKUMEN BC, D/O & BILLING** | **Bea Cukai & D/O** | **4. Naufal** | **1 Layar Sederhana:** **Bagian 1 Daftar Tunggal Dokumen** (`Analisis Risiko Semua (CEISA)`, `WO Blok E`, `Input LHP`, `SPPB`, `Rilis D/O`, **`NHI P2`**), **Bagian 2 `HW #19` Gantry X-Ray 6 MeV (`Citra A/B/C`) + 4 Bay Behandle**, **Bagian 3 `HW #26` Smart GPS E-Seal (`Buka Kunci`, `Uji Putus Kawat`, `Reset Normal`) + `Stempel BSrE`**. |
| **4. DOKUMEN BC, D/O & BILLING** | **Billing & Tarif** | **5. Afriansayah** | Daftar faktur otomatis (*LOLO, Storage, Demurrage, Listrik Reefer, Behandle, CFS, Kereta*), tombol **`Bayar Lunas`** untuk melepas hold **`BILLING_UNPAID`**, kalkulator tarif, laporan aging, & sinkronisasi **Cloud ERP Odoo**. |
| **SISTEM** | **Pengaturan** | **1. Zulfikar** | Pengaturan batas toleransi operasional (`vgm_tolerance_pct`, `rail_expected_axles`, `ats_switch_max_sec`, dll.), RBAC pengguna, bahasa `ID/EN`, & utilitas sistem. |

---

## 🔄 BAGIAN 2: Gambaran Singkat Arsitektur Alur End-to-End & Jalur Paralel

Agar penguji langsung menangkap logika bisnisnya dalam 30 detik, jelaskan peta berikut sambil menunjuk **Pita Alur 8 Tahap** di aplikasi:

```text
[1. Pre-Advice & Booking] ──> [2. Appointment Truk] ──> [3. Gate-In (EIR + Auto-Paid Rp50rb+PPN)]
                                                                │
          ┌─────────────────────────┬───────────────────────────┴─────────────────────────┐
          ▼                         ▼                                                     ▼
   [JALUR FCL YARD]         [JALUR REEFER 380V]                                   [JALUR GUDANG LCL]
 4. Yard Planning       4. Yard Planning -> Blok REEFER                        Masuk 5 Rampa D1–D5 (HW-06)
 5. Alat Berat Lift-Off 5. Lift-Off RS-03 -> Auto Plug 380V (HW-23)             - Truk LCL Bongkar -> Kargo
    (Truk pengantar        │  PARALEL: HW-23 Suhu, HW-16 Termal,                  Siap Diambil + Box kosong
     langsung keluar)      │  HW-14 ATS, Bea Cukai SPPB/D/O, Billing            otomatis ke Blok EMPTY
          │                ▼                                                    - Truk Lokal Ambil Kargo
          ├──── PARALEL ───┴──> [6. Bea Cukai (SPPB) & Rilis D/O]                 -> Gate-Out (Rp 0)
          │                     [7. Billing & Odoo (Bayar Lunas)]
          ▼
  (Wajib Un-Plug K3 untuk Reefer) -> Alat Berat Lift-On -> [8A. Gate-Out Truk (Rp 0)] / [8B. Muat KA 2519]
          │
          ▼
[D. Depo Kontainer Kosong: Cuci/Repair -> Siap Pakai -> Release Order / Street Turn / Reposisi]
```

**Kunci Penting yang Sering Ditanyakan Penguji:**
1. **Mengapa Biaya Gate-In & Gate-Out Berbeda?**  
   Saat truk melewati **`Gate-In`**, sistem otomatis menerbitkan dan melunasi komponen Odoo **`[SRV-GATE-IN]` (`Rp 50.000 + PPN`, status `PAID`)**. Saat keluar di **`Gate-Out`**, biayanya **`Rp 0`** (bebas pungutan ulang), tetapi palang tetap menolak keluar jika kewajiban Yard/Pabean/Billing/LCL/Reefer belum selesai.
2. **Pemisahan Truk Pengantar vs Truk Penjemput:**  
   Pada skenario normal Drop-Off Impor/Ekspor, truk pengantar (`Drop-Off`) **langsung boleh keluar dengan chassis kosong** tepat setelah **`Lift-Off`** di menu **`Alat & Work Order`** selesai (tanpa harus menunggu SPPB atau pelunasan billing selesai). Sebaliknya, truk penjemput (`Pick-Up`) baru boleh **mengambil kontainer** dan melewati **`Gate-Out`** jika seluruh syarat sudah beres.
3. **Semua Perubahan Terpantau di `Peta 3D (Live)` & `Lacak Kontainer`:**  
   Petugas maupun penguji dapat mengecek status terbaru satu kontainer tanpa risiko duplikasi aksi melalui **`Lacak Kontainer`** (khusus lacak + tautan **`Next Action`**) dan melihat posisi nyata objeknya di **`Peta 3D (Live)`**.

---

## 🛠️ BAGIAN 3: Persiapan Sebelum Memulai Demo (Wajib 1 Menit)

1. Pastikan layanan **Apache** dan **MySQL** di XAMPP dalam status **Running**.
2. Buka `http://localhost/Conclusion_Intermodal_Dry_Port/` -> klik **`Masuk Portal`** -> login menggunakan `admin@cidp.ac.id` / `admin123`.
3. **(Sangat Disarankan Sebelum Demo Dimulai):** Buka menu **`Pre-Advice & Booking`** -> di kanan atas klik **`Reset`** *(konfirmasi reset stok demo)* agar seluruh antrean (`MSKU9182374`, truk `B 9481 UEK`, `B 9104 KLR`, Rampa LCL, Reefer, Empty Depot, DLQ) kembali ke titik awal yang bersih.
4. *(Opsional untuk layar presentasi lebar)* Buka **`Peta 3D (Live)`** di tab browser kedua atau proyektor utama, tekan tombol **`Sinkronkan Live`** bila ingin menarik snapshot terbaru kapan saja.

---

## ✅ BAGIAN 4: Panduan Live Demo — Alur Operasional Normal (End-to-End & Jalur Khusus)

Gunakan satu kontainer baku **`MSKU9182374`** (`40FT HIGH CUBE`, Dry, Maersk Line, PT Samudera Logistik Prima) agar alur mudah diikuti oleh penguji, lalu lanjutkan ke jalur khusus **LCL**, **Reefer**, **Kontainer Kosong**, **Kereta Api**, dan **AI Agent**.

### SKENARIO A — Alur Utama FCL End-to-End (`MSKU9182374`)

#### Tahap 1 — Pembukaan & Control Tower (**1. Zulfikar**)
* **Menu:** **`Dashboard & KPI`** -> lalu **`Peta 3D (Live)`**
* **Langkah Klik:**
  1. Pada **`Dashboard & KPI`**, tunjukkan 5 kelompok KPI utama, **Pita Pipeline**, dan kolom **`Pusat Pengecualian Operasional`** *(jika masih 0 masalah, tampil bersih hijau/terkontrol)*.
  2. Gunakan kotak pencarian cepat di Dashboard untuk menyorot **`MSKU9182374`** (atau tunjukkan statusnya yang masih menunggu di luar terminal).
  3. Pindah ke **`Peta 3D (Live)`** -> di bagian **`Inspeksi Desain Slot Live (Kosong vs Terisi)`**, klik **`Yard A`**, **`Yard B`**, **`Gudang LCL`**, **`Gate 10 Lajur`**, dan **`Rel KA`** untuk memperlihatkan visualisasi slot **`KOSONG`** vs **`TERISI`** secara *real-time*.

#### Tahap 2 — Pre-Advice & Appointment Truk (**3. Juan**)
* **Menu:** **`Pre-Advice & Booking`** -> **`Appointment Truk`**
* **Langkah Klik:**
  1. Di **`Pre-Advice & Booking`**, tunjukkan bahwa booking kedatangan **`MSKU9182374`** sudah terdaftar dari manifest sebelum truk tiba (*Zero Re-Entry Data*).
  2. Buka **`Appointment Truk`**, tunjukkan daftar jadwal truk pengantar **`B 9481 UEK`** (misi **`IMPOR`**) dan kemampuan menambah jadwal di formulir appointment (`IMPOR`, `EKSPOR`, `EMPTY_RETURN`, `REEFER`, `CFS_LCL`, `CFS_PICKUP`, `DG`).

#### Tahap 3 — Gate-In Truk Pengantar (**2. Armansyah**)
* **Menu:** **`Gate & EIR Digital`**
* **Langkah Klik:**
  1. Pada kartu **`Tahap 3 • Trigger Gate-In`**, pilih truk pengantar **`B 9481 UEK`** membawa **`MSKU9182374`** pada lajur masuk (`IN-01`..`IN-06`), periksa estimasi berat VGM (`sgiVgm`), lalu klik tombol eksekusi **Gate-In**.
  2. **Hasil Sistem:** Palang lajur terbuka, EIR masuk tercatat, status kontainer masuk ke area transit terminal, dan sistem otomatis mencatat biaya gerbang **`[SRV-GATE-IN]` sebesar `Rp 50.000 + PPN` berstatus `PAID`**.
  3. *(Opsional)* Klik tab **`Interactive OCR & ISO 6346`** atau **`DCSA Event Log`** untuk memperlihatkan log pertukaran event standar industri.

#### Tahap 4 — Penentuan Slot Lapangan (**3. Juan**)
* **Menu:** **`Yard Planning`**
* **Langkah Klik:**
  1. Pada panel **`Meja Kerja Yard Planner`**, cari baris **`MSKU9182374`**.
  2. Pilih blok tujuan (atau gunakan slot rekomendasi otomatis sistem -> bisa klik **`Auto-Slot Optimal`** bila lewat modal alokasi) lalu klik **`Tetapkan Slot (-> Alat Berat)`**.
  3. **Hasil Sistem:** Slot terkunci anti-bentrok (*misal `B-B03-R01-T01`*) dan perintah kerja **Lift-Off** otomatis dikirim ke operator alat berat.
  4. *(Tambahan)* Klik salah satu bay pada **Peta Okupansi Blok** untuk melihat penampang 2D (`Blok–Bay–Row–Tier`), atau klik **`Shifting / Relokasi Slot`** untuk memindahkan posisi box.

#### Tahap 5 — Work Order Lift-Off Alat Berat (**2. Armansyah**)
* **Menu:** **`Alat & Work Order`**
* **Langkah Klik:**
  1. Pada **`Tahap 5 • Daftar Tunggal Work Order Alat Berat`**, pastikan filter tab menampilkan **`Bongkar Masuk (Lift-Off)`** *(atau `Semua`)*.
  2. Klik tombol jalankan pada baris Work Order milik **`MSKU9182374`**.
  3. **Hasil Penting (Jelaskan ke Penguji!):**
     * Kontainer kini resmi bertumpu di Yard (`in_yard`) dan tampak pada blok tujuan di **`Peta 3D (Live)`**.
     * Truk pengantar **`B 9481 UEK`** otomatis selesai tugas dan masuk daftar **`Siap Gate-Out`** sebagai **Chassis Kosong** — truk ini dapat langsung keluar di menu **`Gate & EIR Digital`** (`Tahap 8 • Trigger Pencocokan Gate-Out`, biaya `Rp 0`) tanpa harus menahan truk menunggu dokumen impor!

#### Tahap 6 & 7 (Berjalan Paralel) — Bea Cukai, D/O, & Pelunasan Billing (**4. Naufal** & **5. Afriansayah**)
* **Menu 1:** **`Bea Cukai & D/O`** *(oleh **Naufal** — 1 layar terpadu)*
  1. Di **Bagian 1 (`Daftar Tunggal Dokumen & D/O`)**, temukan **`MSKU9182374`** (atau klik **`Analisis Risiko Semua (CEISA)`** / **`Cek CEISA`** pada baris terkait).
  2. Terbitkan **SPPB** (klik **`Cek CEISA`** pada baris pending bila belum terevaluasi) dan klik **`Rilis D/O`** sehingga status pabean menjadi **`SPPB_CLEARED`** dan e-DO menjadi **`RELEASED`**.
  3. Tunjukkan **Bagian 2 (`Gantry X-Ray 6 MeV`)** dan **Bagian 3 (`Smart GPS E-Seal JT701` & `Stempel BSrE`)** sebagai verifikasi perangkat keras keamanan pabean *(pengujian gangguan X-Ray & E-Seal dipaparkan di Bagian 5)*.
* **Menu 2:** **`Billing & Tarif`** *(oleh **Afriansayah**)*
  1. Buka **`Billing & Tarif`**, cari faktur milik **`MSKU9182374`** *(perhatikan tagihan Gate-In `Rp 50.000 + PPN` sudah `PAID`, sementara biaya LOLO Lift-Off/On atau penumpukan muncul otomatis tanpa diketik manual)*.
  2. Klik **`Bayar Lunas`** pada faktur yang masih `PENDING`.
  3. **Hasil Sistem:** Status berubah **`PAID`**, hold **`BILLING_UNPAID`** terbuka, dan tombol sinkronisasi **Odoo ERP** siap mencatat jurnal pembayaran *(tersedia pula Tab **`Kalkulator Tarif`**, **`Integrasi Odoo ERP`**, dan **`Laporan & Aging`**)*.

#### Tahap 8A — Truk Penjemput Masuk, Lift-On, & Gate-Out Impor (**2. Armansyah**)
1. **`Gate & EIR Digital`:** Pada `Tahap 3 • Trigger Gate-In`, masukkan truk penjemput **`B 9104 KLR`** (datang membawa chassis kosong untuk menjemput **`MSKU9182374`**).
2. **`Alat & Work Order`:** Pada daftar WO **`Muat Keluar (Lift-On)`**, jalankan Work Order **`MSKU9182374`**. Sistem mengangkat box ke atas chassis **`B 9104 KLR`**.
3. **`Gate & EIR Digital`:** Pada **`Tahap 8 • Trigger Pencocokan Gate-Out`**, pilih **`B 9104 KLR`** dari dropdown **`Pilih Armada yang Sudah Selesai Bongkar / Muat (Siap Gate-Out)`**, lalu klik **`Trigger Pencocokan & Buka Palang Gate-Out (Rp 0) ->`**.
   * **Hasil Sistem:** Palang keluar terbuka (`Rp 0`) karena syarat **`SPPB_CLEARED` + `D/O RELEASED` + `Billing PAID` + `Lift-On Selesai`** seluruhnya terpenuhi. Status kontainer menjadi **`GATE_OUT`**.

#### Tahap 8B — Jalur Ekspor Kereta Api (`Kereta & Manifest`) (**3. Juan**)
* **Menu:** **`Kereta & Manifest`**
* **Langkah Klik:**
  1. Tunjukkan daftar muatan ekspor berstatus **`SPPB_CLEARED`** yang diprioritaskan berdasarkan *closing time* kapal.
  2. Klik **`Berangkatkan Manifest Kereta (KA 2519)`** *(atau **`Muat ke Gerbong (Load)`** untuk muat per box ke gerbong)*.
  3. Klik tombol konfirmasi kedatangan pada daftar manifest untuk **Simulasi Konfirmasi Gate-In Pelabuhan Tanjung Priok**.
  4. Gulir ke panel sensor rel dan klik **`Uji Diagnostik Sinyal Sensor Roda Dual Track (Self-Test)`** (**Frauscher Axle Counter RSR180**, standar `126` As Roda) serta tombol **`BAPLIE`** (`UN/EDIFACT`) bila diperlukan.

---

### SKENARIO B — Jalur Khusus 1: Gudang CFS (LCL) Sederhana (**3. Juan**)

> **Narasi Sederhana untuk Penguji:** Gudang LCL sekarang dibuat **1 layar fokus tanpa matriks rak bertumpuk**. Cukup 2 aktivitas fisik di 5 pintu Rampa (`D1–D5`): **Truk Datang Bongkar LCL (`STRIPPING`)** dan **Truk Datang Ambil LCL (`STUFFING`)**, dan semuanya langsung terlihat di **`Peta 3D (Live)`**!

1. **`Appointment Truk` -> `Gate & EIR Digital`:** Masukkan truk pengirim LCL (`CFS_LCL`) ke gate masuk (`Gate-In`).
2. **`Gudang CFS (LCL)`:**
   * Tunjukkan **`5 Pintu Rampa D1–D5`** di bagian atas. Jika ada truk antre yang baru masuk gerbang, klik tombol deteksi otomatis **`Auto HW-06 (...)`** pada rampa kosong *(sensor ultrasonik `HW-06` otomatis men-docking truk ke rampa, tanpa assign manual berulang)*.
   * Untuk rampa yang sedang **`Bongkar LCL`**, klik tombol **`Selesai Bongkar -> Gate-Out`**.
     * **Hasil Penting (Terintegrasi Otomatis):**
       1. Muatan LCL di dalam box otomatis muncul di tabel bawah (**`Daftar Muatan LCL di Gudang`**) berstatus **`Siap Diambil`**.
       2. Truk pengantar LCL siap keluar di **`Gate-Out`** (`Rp 0`).
       3. Kotak peti kemas kosong bekas LCL tersebut **otomatis dipindahkan ke `Blok EMPTY`** di **`Kontainer Kosong`** dan **`Peta 3D (Live)`**.
   * *(Opsional Hardware)* Klik **`+ Timbang Kargo (HW-21)`** untuk mencatat berat & dimensi kargo LCL di lantai gudang.
   * Untuk pengambilan barang oleh penerima lokal: pada baris kargo **`Siap Diambil`**, klik **`Ambil di Rampa ->`** (atau deteksi truk `CFS_PICKUP` via **`Auto HW-06`**), lalu pada rampa yang berstatus **`Ambil LCL`** klik **`Selesai Ambil -> Gate-Out`**. Status kargo menjadi **`Sudah Diambil`** dan truk penjemput siap keluar gerbang.
3. **`Peta 3D (Live)`:** Klik preset kamera **`LCL`** -> perlihatkan truk-truk LCL terlihat menyandar langsung di Rampa `D1–D5` dan area *staging* LCL berubah real-time.

---

### SKENARIO C — Jalur Khusus 2: Kontainer Pendingin (`Pendingin (Reefer)`) (**2. Armansyah**)

> **Narasi:** Jalur Reefer menggabungkan **alur fisik (`Gate -> Lift-Off RS-03 -> Blok REEFER`)** dengan **pemantauan paralel (`HW-23 LoRaWAN`, `HW-16 Termal`, `HW-14 ATS`, Bea Cukai, Billing)** dan **Interlock K3 Wajib `Un-Plug` sebelum `Lift-On`**.

1. **Masuk & Auto-Plug:** Kontainer Reefer masuk melalui `Gate-In (IN-06)`, ditempatkan ke `Blok REEFER`, lalu saat **`Lift-Off`** oleh `RS-03` selesai di **`Alat & Work Order`**, sistem otomatis mencolokkan daya **`380V`** (`HW-23`).
2. **Pantau Paralel 1-Klik di `Pendingin (Reefer)` (Tab 1):**
   * Pilih salah satu kontainer Reefer di kartu **`HW-23 • LoRaWAN 868MHz`** -> klik **`Ping Normal`** untuk memperlihatkan telemetri suhu normal (mis. `-18°C`).
   * Pada kartu **`HW-16 • Termal AI`**, klik **`Scan Normal (64.8°C)`** untuk membuktikan suhu kompresor aman di bawah ambang batas `85°C`.
   * Pindah sebentar ke Tab **`2. Peta 300 Soket, Grafik Suhu 24J & K3 Termal`** untuk memperlihatkan peta 300 soket `380V`.
3. **Kewajiban K3 `Un-Plug` Sebelum Muat Keluar:**
   * Klik tombol **`Un-Plug`** pada baris kontainer Reefer yang sudah **`SPPB_CLEARED`** dan **`PAID`**.
   * **Hasil:** Daya `380V` diputus aman, tagihan listrik `kWh` terhitung otomatis ke **`Billing & Tarif`**, dan barulah **`Lift-On`** di **`Alat & Work Order`** diizinkan berjalan hingga **`Gate-Out`**.

---

### SKENARIO D — Jalur Khusus 3: Depo Kontainer Kosong (`Kontainer Kosong`) (**3. Juan**)

> **Narasi Sederhana:** Halaman **`Kontainer Kosong`** kini hanya **1 layar** yang merangkum seluruh siklus kontainer kosong secara berurutan dari atas ke bawah:

1. **Bagian 1 (`Box yang Perlu Cuci / Perbaikan`):** Jika ada box berstatus butuh cuci/repair pasca bongkar, klik **`Selesai -> Siap Pakai`** untuk memindahkannya menjadi stok bersih siap edar.
2. **Bagian 2 (`Daftar Stok Kontainer Kosong`):** Tunjukkan *chip* ringkasan stok per Pelayaran (*Maersk, MSC, CMA CGM, ONE, dll.*) dan filter cepat **`Semua` / `Siap Pakai` / `Dipesan` / `Cuci-Repair` / `Sudah Keluar`**.
3. **Bagian 3A (`Permintaan Ekspor & Street Turn`):**
   * Klik **`Alokasi Box (FIFO) ->`** untuk mengalokasikan box **`Siap Pakai`** ke **Order Peminjaman Box Ekspor (Release Order)** (lalu tampil **`Siap Dijemput ->`**).
   * Atau klik **`Setujui Pakai Langsung`** pada kandidat **Street Turn** agar box kosong bekas impor langsung dipakai ulang untuk muatan ekspor tanpa kembali memakan ruang kosong di pelabuhan.
4. **Bagian 3B (`Penyeimbangan Stok`):** Isi pelayaran, jumlah, dan arah (*Kirim Surplus / Minta Stok*), lalu klik **`Kirim Order Reposisi`**.

---

### SKENARIO E — Lacak, Scan QR, & Penutup AI Agent (**3. Juan**, **4. Naufal**, **1. Zulfikar**)

1. **`Lacak Kontainer` (Juan):** Cari satu nomor kontainer -> tunjukkan halaman ini bersih *read-only* dengan penunjuk **`Next Action`** (mengantar langsung ke modul berikutnya) dan timeline perjalanan lengkap.
2. **`Scan QR / Box` (Naufal):** Klik salah satu kartu uji pada **`Uji Sampel Instan`** yang valid -> sistem menampilkan status **`Passed`** lengkap dengan validasi ISO 6346 / SSCC GS1.
3. **`AI Agent Otonom` (Zulfikar):**
   * Klik chip pertanyaan contoh di layar awal (misal **`Grafik bottleneck`** atau **`Okupansi blok Yard`**) -> AI menjawab sekaligus memunculkan **grafik interaktif Chart.js** langsung dari data MySQL.
   * Buka ikon **`+` (Jalan Pintas Aksi)** -> tunjukkan tombol operasional otomatis seperti **`Watchdog Auto-Fix`**, **`Auto-Slot Transit/Rail`**, **`Rebalance Gate`**, dan **`Muat KA 2519`**.

---

## 🚨 BAGIAN 5: Simulasi Jika Terjadi Sesuatu (Insiden / Anomali), Hasil & Cara Mengatasinya

Bagian ini adalah **senjata utama saat sesi tanya-jawab & penilaian mitigasi risiko (20%)**. Gunakan skenario berikut sesuai pertanyaan dosen atau demonstrasikan minimal 3–4 skenario paling krusial!

### 1. Simulasi 6 Kasus Anomali Gerbang & Dokumen (`Pre-Advice & Booking` + `Peta 3D (Live)`)

**Lokasi Klik:** Menu **`Pre-Advice & Booking`** -> Tab 1 -> baris **`Uji Mitigasi 6 Kasus Anomali EDI/Gate (SOP Tolak / Atasi)`**  
*(Tersambung langsung dengan `Peta 3D (Live)` — banner `INTERLOCK 3D AKTIF` otomatis muncul pula di layar 3D)*

| Tombol Uji yang Ditekan | Apa yang Terjadi di Sistem (Hasil Kegagalan) | Cara Mengatasinya (2 Opsi Resmi di Layar) |
| :--- | :--- | :--- |
| **`1. e-DO Expired`** (`DOC_DO_EXPIRED`) | Sistem mengunci palang masuk (**Hard Interlock**) dan menampilkan kartu peringatan merah **`INTERLOCK AKTIF — TERTAHAN`** karena masa berlaku e-DO sudah habis H-2 & billing PIB belum terkonfirmasi. | **Opsi A (`Tolak & Putar Balik`):** Tolak masuk & terbitkan slip **`BA-TOLAK/CIDP/...`**. <br>**Opsi B (`Atasi Masalah Sesuai SOP`):** Verifikasi perpanjangan e-DO (`DO-EXT`) & pelunasan PIB di Klinik Dokumen Gate -> buka interlock -> lanjut proses masuk. |
| **`2. Salah Kontainer`** (`CONTAINER_MISMATCH`) | Kamera OCR membaca nomor fisik kontainer di atas truk berbeda dengan manifest pre-advice EDI (`tertukar di pabrik shipper`). Gate menolak masuk. | **Opsi A:** Putar balik truk ke gudang pengirim untuk menukar box sesuai booking. <br>**Opsi B:** Proses amandemen manifest B/L & Pre-Advice agar sinkron dengan box OCR fisik -> lanjut Gate-In. |
| **`3. Overload VGM`** (`VGM_OVERWEIGHT`) | Timbangan 80T mendeteksi berat aktual **`39.250 kg`** vs deklarasi `26.000 kg` (deviasi `+51%` > batas toleransi SOLAS `5%`). **Work Order Reach Stacker `RS-02` diblokir otomatis.** | **Opsi A:** Tolak penumpukan (*Safety Hold*) & putar balik truk untuk pengurangan muatan (*stripping* sebagian). <br>**Opsi B:** Terbitkan **SOLAS VGM Amendment** (revisi berat + biaya timbang ulang `Rp 150.000`) -> buka blokir `RS-02`. |
| **`4. Segel Putus`** (`SEAL_TAMPERED`) | Pemeriksaan EIR mendeteksi status **`TAMPERED-BROKEN`** & panel kontainer penyok (*Grade C*). Gate menolak serah terima agar risiko klaim tidak berpindah ke Dry Port. | **Opsi A:** Tolak serah terima box cacat tanpa segel sah. <br>**Opsi B:** Terbitkan **EIR Damage Report**, pasang segel resmi pengganti (`RESEAL-CIDP`), & arahkan box ke **Blok E (Karantina/Behandle)**. |
| **`5. BC 2.3 Mismatch`** (`CUSTOMS_DOC_MISMATCH`) | Host-to-Host CEISA menolak rilis karena kode HS / jumlah kemasan BC 2.3 tidak cocok dengan Packing List -> status terkunci **Red Line Hold**. | **Opsi A:** Bekukan pengeluaran barang & tolak permohonan Gate-Out. <br>**Opsi B:** Arahkan ke **Behandle Blok E** (`FL-02` + `X-Ray`), terbitkan nota pembetulan BC 2.3, lalu rilis **SPPB**. |
| **`6. Belum Lunas`** (`gate_out_unpaid`) | Simulasi truk mencoba memaksa Gate-Out padahal faktur masih `PENDING` atau belum `SPPB_CLEARED` -> sistem mengunci palang keluar (**`GATE_OUT_INTERLOCK_BLOCK`**). | **Opsi A:** Tahan truk di Buffer Outbound & tolak Gate-Out. <br>**Opsi B:** Lunasi tagihan di **`Billing & Tarif`** (`Bayar Lunas`) & rilis SPPB di **`Bea Cukai & D/O`** -> baru palang terbuka. |

> **Pembuktian Tambahan Langsung di `Gate & EIR Digital`:**  
> Pada bagian **`Tahap 8 • Trigger Pencocokan Gate-Out`**, sistem sudah menyaring ketat daftar truk yang siap keluar. Bila pengguna mencoba memasukkan truk yang belum selesai `Lift-Off`, belum selesai `Bongkar/Ambil LCL` di rampa, belum `SPPB/D/O/Billing Lunas`, atau plat truk tidak cocok dengan pembacaan ANPR, form akan menampilkan pesan penolakan spesifik **`Gate-Out Ditolak Otomatis`** dan palang tetap tertutup.

---

### 2. Simulasi Insiden Bea Cukai: Jalur Merah `NHI P2`, X-Ray 6 MeV, & Kawat E-Seal Putus (`Bea Cukai & D/O`)

* **Kejadian 1 — Penahanan Jalur Merah (`NHI P2`) & Anomali X-Ray (`HW #19 Nuctech MB1215DE`):**
  1. **Cara Memicu:** Di **Bagian 1 (`Daftar Tunggal Dokumen & D/O`)**, klik tombol **`NHI P2`** pada kontainer target (pilih alasan misal *Selisih Berat VGM Melampaui Ambang Toleransi* -> **`Ya, Terbitkan NHI`**).
  2. **Hasil Sistem:** Kontainer otomatis masuk status **Jalur Merah (`NHI P2`)**, diarahkan ke pemeriksaan fisik **Blok E (Behandle)**, `Gate-Out` & `Muat KA` terkunci, dan pada **`Peta 3D (Live)`** box berubah merah.
  3. **Cara Memindai & Mengatasi:**
     * Gulir ke **Bagian 2 (`Gantry X-Ray 6 MeV`)** -> pilih kontainer tersebut di dropdown -> pilih **`Citra B`** atau **`Citra C`** *(untuk menunjukkan deteksi benda anomali kepadatan tinggi)* lalu klik **`Pindai X-Ray 6 MeV`**. Hasil citra & diagnosa tersimpan persisten di database.
     * Lakukan verifikasi di salah satu dari **4 Bay Behandle (`B1–B4`)** -> bila di **Bagian 1** masih muncul tombol **`WO Blok E ->`**, selesaikan pemindahan ke Blok E lewat **`Alat & Work Order`** terlebih dahulu; setelah itu klik **`Input LHP ->`** (catat hasil pemeriksaan bersih/selesai perbaikan manifest) sehingga status menjadi **`SPPB`** & lanjut klik **`Rilis D/O`** untuk melepaskan hold.

* **Kejadian 2 — Kawat Segel Elektronik Diputus Paksa (`HW #26 Smart GPS E-Seal JT701`):**
  1. **Cara Memicu:** Di **Bagian 3**, klik **`Uji Putus Kawat`**.
  2. **Hasil Sistem:** Indikator sensor berubah menjadi alarm **`TAMPER / PUTUS`** dan mencatat insiden keamanan pada histori terminal.
  3. **Cara Mengatasi:** Lakukan inspeksi segel fisik / pasang ulang -> klik **`Reset Normal`** pada panel E-Seal -> pastikan validitas dokumen melalui tombol **`Stempel BSrE`**.

---

### 3. Simulasi Insiden Rantai Dingin & K3 Listrik (`Pendingin (Reefer)` & `Alat & Work Order`)

| Kejadian yang Disimulasikan | Cara Memicu | Hasil Sistem | Cara Mengatasinya |
| :--- | :--- | :--- | :--- |
| **Alarm Suhu Deviasi > 2°C** (`HW-23`) | Di **`Pendingin (Reefer)`** kartu **`HW-23`**, klik tombol **`Alarm`**. | Suhu terbaca menyimpang > 2°C, status menjadi **`ALARM`**, dan kartu **`Alarm Reefer (KRITIS)`** langsung muncul di **`Dashboard & KPI`** (`Pusat Pengecualian`). | Periksa unit pendingin / teknisi, klik **`Ping Normal`** setelah suhu kembali stabil, atau buka **`AI Agent Otonom`** -> **`+`** -> klik **`Cold Chain Rescue`**. |
| **Overheat Kompresor > 85°C (Proteksi K3)** (`HW-16`) | Di kartu **`HW-16 • Termal AI`**, klik tombol **`Trip 87.4°C`**. | Hotspot melampaui ambang batas `85°C`, sistem memicu peringatan K3 & proteksi trip solenoid MCB agar kabel/kompresor tidak terbakar. | Matikan/cek panel kabel soket, lakukan pendinginan, lalu klik **`Scan Normal (64.8°C)`** untuk memulihkan status aman. |
| **Listrik Utama PLN Padam** (`HW-14`) | Di kartu **`HW-14 • ATS 1.500 kVA`**, klik **`Uji Transfer ATS (<10 dtk)`**. | Sistem menyimulasikan alih beban penuh ke genset `1.500 kVA` dalam **`6,8 detik`** (`< 10 detik`), menjaga seluruh box tercolok tetap dingin. | Terpantau otomatis kembali normal dan tercatat di audit sistem. |
| **Lupa Cabut Steker Sebelum Lift-On** | Di **`Alat & Work Order`**, coba jalankan WO **`Lift-On`** untuk Reefer yang masih berstatus tercolok `380V`. | Tombol eksekusi terkunci dengan label **`Steker 380V Aktif`** + tombol pintasan **`Reefer: Cabut Steker 380V ->`** *(mencegah kabel putus tertarik crane)*. | Klik tautan ke **`Pendingin (Reefer)`** -> klik **`Un-Plug`** -> kembali ke **`Alat & Work Order`** untuk mengeksekusi **`Lift-On`**. |

---

### 4. Simulasi Gangguan Jaringan, Server Down, Input Dobel & Keamanan API (`Pre-Advice & Booking`)

Di menu **`Pre-Advice & Booking`**, demonstrasikan ketahanan integrasi sistem melalui 3 mekanisme:

1. **Simulasi Gangguan Jaringan & CEISA/Odoo (`Tab 1 • Network Simulator & Insiden Teknis`):**
   * Klik **`Simulasi Server Lag (1.5s)`** atau **`Simulasi Server Offline`** atau **`Timeout 504 CEISA`** / **`Lonjakan Trafik (Surge Buffer)`**.
   * **Hasil Sistem:** Transaksi tidak hilang; pesan otomatis disimpan aman ke antrean **`BUFFERED`** (*Store-and-Forward*).
   * **Cara Mengatasi Saat Server Mati:** Aktifkan **`Mode Darurat Input Manual`** (pilih `SPPB_MANUAL`, `DO_MANUAL`, atau `NPE_MANUAL` lalu klik **`Simpan + Jejak Audit`**) agar operasi gerbang tetap jalan ber-audit sementara server luar mati.
   * **Cara Pemulihan Saat Jaringan Kembali:** Klik **`Normal Online (~24ms)`** -> klik **`Pulihkan Server & Flush Buffer`** -> semua transaksi antre diproses otomatis.

2. **Simulasi Serangan Keamanan & Input Ganda (`Tab 2 • Antrean Error (DLQ)`):**
   * Uji **`Payload Palsu (401)`** *(HMAC/Token ditolak)*, **`Izin Ditolak (403)`**, **`Truk Tak Terdaftar (422)`** *(masuk karantina `QUARANTINED`)*, **`Cegah Kirim Ganda`** *(Idempotency mencegah tagihan/event tercatat 2 kali)*, dan **`Uji Lonjakan (12 Req)`**.
   * **Cara Mengatasi:** Data bermasalah dikarantina di tabel **DLQ** (*atau lewat tombol **`Coba Ulang`** di **`Dashboard & KPI`** -> `Pusat Pengecualian`*). Untuk antrean tertunda klik **`Coba Ulang Semua Gagal`** / selesaikan item karantina.
   * Pada **Tab 3 (`Koneksi Eksternal`)**, klik **`Coba Ulang & Sync 2-Arah`** untuk memulihkan sinkronisasi faktur **Odoo ERP** yang tertahan saat koneksi terganggu.

---

### 5. Simulasi Kegagalan Barcode (`Scan QR / Box`), Sensor Rel (`Kereta`), & Guardrail AI (`AI Agent`)

* **Barcode/ISO Rusak (`Scan QR / Box`):** Klik 4 tombol uji gagal (`UJI GAGAL #1 CHECK DIGIT ISO SALAH`, `#2 SSCC MODULO-10 SALAH`, `#3 KAWAT E-SEAL PUTUS`, `#4 TRUK LIAR TANPA BOOKING`) -> sistem menolak verifikasi dengan status **`FAILED`** dan alasan matematis/keamanannya. *Solusi:* perbaiki identitas dokumen atau lakukan booking resmi sebelum diizinkan masuk.
* **Anomali Jumlah Gandar Kereta (`Kereta & Manifest`):** Sensor **`Frauscher Axle Counter RSR180`** membandingkan as roda aktual dengan standar **`126` As Roda**. Bila tidak sesuai, manifest ditahan untuk inspeksi gerbong sebelum keberangkatan.
* **Guardrail AI Agar Tidak Salah Ambil Keputusan Finansial (`AI Agent Otonom`):**
  1. Buka **`AI Agent Otonom`** -> pastikan Guardrail pada posisi **`Seimbang (Auto + HITL)`**.
  2. Klik tombol **`+`** -> pilih **`Uji HITL Billing (>=5Jt)`** *(mengirim perintah terbitkan invoice `Rp 6.500.000` yang melewati ambang batas otomatis `Rp 5.000.000`)*.
  3. **Hasil Sistem:** AI **menahan eksekusi secara otomatis** dengan badge kuning **`HITL_PENDING`** (tidak langsung mengubah database keuangan!).
  4. **Cara Mengatasi:** Supervisor manusia meninjau di chat *(atau di panel **`Audit & Tools`** tab **`HITL`**)* lalu menekan **`Setujui`** (dieksekusi sah) atau **`Tolak`** (dibatalkan aman tanpa perubahan data).

---

## 🎯 BAGIAN 6: Checklist Cepat 5 Menit Menjelang Penutupan & Tanya Jawab Penguji

* **Jika ditanya: *"Bagaimana kalau ada masalah di tengah hari tanpa membuka semua halaman?"***  
  Buka **`Dashboard & KPI`** dan tunjuk **`Pusat Pengecualian Operasional`** di bagian atas — semua masalah (`Alarm Reefer`, `Interlock Gate`, `Kegagalan Integrasi / DLQ`, `Customs Hold`, `Tagihan Belum Lunas`, `Antrean Gate`) berkumpul dengan tombol pintasan penyelesaian langsung.
* **Jika ditanya: *"Apa yang terjadi kalau database sudah penuh dipakai uji coba saat demo?"***  
  Klik **`Reset`** di pojok kanan atas **`Pre-Advice & Booking`** — dalam 2 detik, seluruh antrean 135 kontainer baku & sensor kembali bersih siap uji ulang.
* **Daftar Rujukan Teknis Pendukung:** [`STATUS_IMPLEMENTASI.md`](STATUS_IMPLEMENTASI.md) • [`TABEL_ASUMSI_DEMO.md`](TABEL_ASUMSI_DEMO.md) • [`URUTAN_LIVE_DEMO_END_TO_END_CIDP.md`](URUTAN_LIVE_DEMO_END_TO_END_CIDP.md)
