# PANDUAN MASTER OPERASIONAL & LIVE DEMO END-TO-END (VERSI TERBARU LENGKAP)
## Conclusion Intermodal Dry Port Management System (CIDP — 35 Hektar)

**Mata Kuliah:** Teknologi dan Perangkat Lunak Logistik — Semester 5 (ITL Trisakti)  
**Dosen Pengampu:** Dr. Tigor Franky, S.T., M.T.  
**Kelompok 7:** *Conclusion Supply Chain Consultant*  
**Akun Demo Portal:** `admin@cidp.ac.id` / `admin123` *(Login satu pintu via halaman awal -> Masuk Portal)*  
**Lingkungan Aktif:** XAMPP Lokal (`http://localhost/Conclusion_Intermodal_Dry_Port/`) & Mirror Produksi **InfinityFree** *(sinkron 100%)*

> **PRINSIP ARSITEKTUR TERBARU (100% TERINTEGRASI LIVE MYSQL & DIGITAL TWIN 3D):**
> 1. **Satu Sumber Kebenaran (Single Source of Truth):** Modul standalone tidak terintegrasi (*Tour Simulator 3D Read-Only* `simulator.php` & `denah.php`) telah **dihapus**. Seluruh visualisasi 3D kini terpusat pada **`Peta 3D (Live)` (`digital_twin.php`)** yang membaca dan bereaksi langsung terhadap perubahan basis data MySQL secara *real-time*.
> 2. **Kamera Barcode Terpusat di Gerbang (`1x Gate-In` & `1x Gate-Out`):** Label yang dicetak untuk scan gerbang adalah **Tiket QR / Barcode Gate Pass** (bukan Surat Jalan). Tiket yang sudah discan masuk terkunci (`409 ALREADY_SCANNED`), sedangkan Gate-Out **wajib** memenuhi seluruh proses + **Tagihan Lunas (`PAID`)** + **Persetujuan Keluar (`Setujui Keluar`)**.
> 3. **Alur Massal (Banyak Kontainer) Tetap Sesuai SOP & Bertumpuk Vertikal:** Saat memasukkan banyak kontainer sekaligus via Gate-In, seluruhnya masuk antrean Work Order Lift-Off dan dapat dieksekusi sekaligus lewat **`Jalankan Semua WO Masuk Yard`** (di *Alat & Work Order* maupun *Yard Planning*). Sistem menumpuk kontainer secara vertikal (**Bay 01 Tier 1 → 2 → 3**, lalu Bay 02, Bay 03, hingga Tier 4) tanpa tumpang tindih di 2D Matrix maupun 3D Digital Twin.
> 4. **Log Aktivitas Real-Time WIB:** Seluruh catatan waktu aktivitas operasional pada setiap tahap menampilkan stempel waktu sekarang (**WIB real-time**) sehingga urutan pekerjaan terbaru selalu jelas.
> 5. **Kereta Api Intermodal 2-Mode & Berbasis Jadwal:** Operator memilih langsung **`Kereta Datang Kosong`** (siap muat kontainer lapangan yang sudah terjadwal) atau **`Kereta Datang Bawa Barang`** (bongkar muatan rel ke Yard), memberi perintah ke operator alat berat (`RTG-01`), lalu menekan **`Berangkatkan Kereta`** saat penuh.

---

## 📌 BAGIAN 1: Peta Lengkap Seluruh Modul Aktif di Proyek (16 Modul + Pengaturan)

### A. Pita Alur Operasional 7 Tahap + Depo Kosong

```text
[1. Pre-Advice & Booking] ──> [2. Gate-In (Kamera QR)] ──> [3. Yard Planning (Auto-Stack T1-T4)] ──> [4. Alat & Work Order (Satuan / Batch)]
                                                                                                                  │
      ┌───────────────────────────────────────────────────────────────────────────────────────────────────────────┘
      ▼
[5. Bea Cukai & D/O] ──> [6. Billing & Tarif (Lunas)] ──> [7. Kereta Api (2-Mode) / Truk Penjemput] ──> [2B. Persetujuan + Gate-Out QR]
                                                                                                                  │
[D. Depo Kontainer Kosong] <── (Otomatis dari Bongkar LCL CFS / Empty Return / Release Order & Street Turn) ──────┘
```

### B. Daftar Lengkap Semua Halaman & Proses yang Ada di Proyek

| Kluster Sidebar | Nama Menu (`?page=...`) | Penanggung Jawab | Proses & Fitur Operasional Nyata di Halaman |
| :--- | :--- | :--- | :--- |
| **0. Eksekutif & 3D** | **Dashboard & KPI** (`beranda`) | **1. Zulfikar** | KPI eksekutif (`OTIF`, `SCADA`, utilisasi Yard, omzet), pelacak cepat aset, log aktivitas terbaru **WIB**, & **Pusat Pengecualian Operasional** *(Alarm Reefer, Interlock Gate, DLQ, Customs Hold, Billing Unpaid)*. |
| **0. Eksekutif & 3D** | **Peta 3D (Live)** (`twin`) | **1. Zulfikar** | **Digital Twin 3D kawasan 35 Ha** yang sinkron *real-time* dengan MySQL: penumpukan kontainer vertikal (`Tier 1–4`) bebas overlap, pergerakan truk (antre di Gate-Out hingga rilis), gerak kereta datang/berangkat pada rel `Track-01 / Track-02`, Blueprint 2D tiap blok (`KOSONG` vs `TERISI`), kamera zona cepat, & dispatch gerak alat berat live. |
| **0. Eksekutif & 3D** | **AI Agent Otonom** (`ai_agent`) | **1. Zulfikar** | Asisten operasional membaca MySQL langsung + grafik Chart.js interaktif, aksi cepat (`Watchdog Auto-Fix`, `Cold Chain Rescue`, `Auto-Slot`), & persetujuan **HITL** untuk transaksi finansial bernilai besar (`>= Rp 5 Jt`). |
| **1. Booking, Gate & Rel** | **Pre-Advice & Booking** (`integration`) | **3. Juan** | Pendaftaran **Inbound Impor (`3.1`)**, **Outbound Ekspor (`3.2`)**, **Empty Return (`3.3`)**, **Dataset 200 Pre-Advice Terpadu** (Impor, Ekspor, Reefer, DG, LCL, Empty, & Kereta Api), cetak **Tiket QR Gate Pass**, penyelesaian **SOP Anomali** (Tolak/Putar Balik vs Override), tab **Proteksi & DLQ**, & **Koneksi Odoo ERP**. |
| **1. Booking, Gate & Rel** | **Milestone Truk** (`trucking`) | **3. Juan** | Pemantauan 5 tahap progres nyata armada truk eksternal (`Terdaftar` → `Gate-In` → `Bongkar/Muat` → `Menunggu Gate-Out` → `Selesai Gate-Out`), **Head Truck Langsir Internal**, tombol **`Setujui Keluar`** (Gate-Out Approval), & validasi status lunas tagihan. |
| **1. Booking, Gate & Rel** | **Gate & EIR Digital** (`gate`) | **2. Armansyah** | **Kamera Scanner QR/Barcode Gate-In & Gate-Out**, panel **Mode Manual Darurat** (terlipat), **Antrean Truk Siap Gate-Out** dengan tombol **`Setujui Keluar`** + interlock **Wajib Lunas Tagihan & Persetujuan**, cetak **Tiket QR Gate Pass** (bukan Surat Jalan), monitoring **10 Lajur Gate Plaza (`IN-01..06`, `OUT-01..04`)**, & pratinjau **UN/EDIFACT CODECO**. |
| **1. Booking, Gate & Rel** | **Kereta & Manifest** (`intermodal`) | **3. Juan** | **Konsep 2-Mode Kedatangan Kereta:** *(1A)* **`Kereta Datang Kosong`** di `Track-02` (siap muat kontainer lapangan sesuai jadwal `KA 2519 / KA 2521 / KA 2522`) & **`Berangkatkan Kereta`** saat penuh; *(1B)* **`Kereta Datang Bawa Barang`** di `Track-01` (`KA 2518 / KA 2520`); *(2A/2B)* penetapan jadwal KA per kontainer + **`Perintahkan Operator`** (`RTG-01` WO / eksekusi langsung), visualizer gerbong, **Peta GIS Koridor Rel `IDCKG ↔ IDJKT`**, & **BAPLIE**. |
| **2. Yard, Alat & Empty** | **Yard Planning** (`yard`) | **3. Juan** | **Matriks Penumpukan 2D Real-Time (8 Blok CY: A, B, C, D, E, DG, EMPTY, REEFER)** dengan **auto-focus Bay terisi**, tombol **`Tumpuk Semua ke Yard (N Box)`** untuk antrean Gate-In, penetapan slot manual anti-bentrok, & **Shifting / Relokasi Slot (VMT)**. |
| **2. Yard, Alat & Empty** | **Alat & Work Order** (`alat`) | **2. Armansyah** | **Daftar Tunggal Work Order Alat Berat:** eksekusi satuan (`Jalankan WO`) maupun massal (**`Jalankan Semua WO Masuk Yard`**) untuk **`Lift-Off`** (`UNLOAD_TRUCK_TO_YARD` / `UNLOAD_RAIL_TO_YARD`), **`Lift-On`** (`LOAD_YARD_TO_TRUCK` / `LOAD_YARD_TO_RAIL`), **`Behandle Blok E`**, interlock **Un-Plug Reefer 380V**, & status 15 unit MHE. |
| **2. Yard, Alat & Empty** | **Kontainer Kosong** (`empty_depot`) | **3. Juan** | Siklus lengkap **Blok EMPTY**: **Cuci / Repair** (`Selesai -> Siap Pakai`), stok per pelayaran, **Release Order Ekspor (FIFO)**, **Street Turn**, & **Order Reposisi** ke/dari pelabuhan. |
| **2. Yard, Alat & Empty** | **Lacak Kontainer** (`kontainer`) | **3. Juan** | Inventori & pelacakan *read-only* lengkap dengan **Container Journey Audit Trail** 5 milestone, log timestamp WIB, penunjuk **`Next Action`** satu arah, & cetak Rekap A4. |
| **2. Yard, Alat & Empty** | **Pendingin (Reefer)** (`reefer`) | **2. Armansyah** | Monitoring suhu & daya listrik **380V (`Auto-Plug HW-23` otomatis saat `Lift-Off`)**, kewajiban **`Un-Plug` K3** sebelum `Lift-On` diizinkan, Peta **300 Soket 380V**, & grafik suhu 24 jam. |
| **3. CFS LCL & Scan QR** | **Gudang CFS (LCL)** (`cfs`) | **3. Juan** | Operasi konsolidasi LCL di **5 Pintu Rampa (`D1–D5`)**: **`Bongkar LCL` (`STRIPPING`)** -> box kosong otomatis pindah ke **`Blok EMPTY`**, **`Ambil LCL` (`STUFFING`)**, **`+ Timbang Kargo (HW-21)`**, & daftar muatan `Siap Diambil` / `Sudah Diambil`. |
| **3. CFS LCL & Scan QR** | **Scan QR / Box** (`scanner`) | **4. Naufal** | Validasi kode ISO 6346 / SSCC / Gate Pass melalui **Kamera Langsung**, **Unggah Gambar/Dokumen**, & galeri kode nyata MySQL termasuk **Anomali Pre-Advice DB** (pembuktian cek digit Modulo-11/Modulo-10). |
| **4. Dokumen BC, D/O & Billing** | **Bea Cukai & D/O** (`customs`) | **4. Naufal** | **1 Layar Terpadu:** Daftar PIB/PEB (`Analisis Risiko Semua CEISA`, `Cek CEISA`, `SPPB`, `Rilis D/O`, `NHI P2`, `Input LHP`), **Gantry X-Ray 6 MeV (`HW #19`)**, & tabel **Smart GPS E-Seal (`HW #26 JT701`)** + **`Buka Kunci`** & **`Cetak BAP E-Seal (A4)`**. |
| **4. Dokumen BC, D/O & Billing** | **Billing & Tarif** (`billing`) | **5. Afriansayah** | Tagihan otomatis (*Gate-In, LOLO, Storage, Demurrage, Reefer, Behandle, CFS, KA*), tombol **`Bayar Lunas`** untuk membuka hold **`BILLING_UNPAID`** (syarat wajib Gate-Out), cetak invoice A4, & sinkronisasi **Odoo ERP**. |
| **Sistem** | **Pengaturan** (`settings`) | **1. Zulfikar** | Kalibrasi parameter operasional (`vgm_tolerance_pct`, `free_time_days`), manajemen pengguna & **RBAC** (*Admin, Gate, Yard, Alat, Customs, Billing*), konfigurasi aturan Operator/Alat per Blok, & inspektur tabel MySQL. |

---

## 🔄 BAGIAN 2: Panduan Alur Operasional Lengkap (Termasuk Proses Baru)

### 1. Alur Masuk Banyak Kontainer Sekaligus (Bulk Entry -> Auto-Stacking Vertikal -> Digital Twin 3D)
Mengapa sebelumnya memasukkan banyak kontainer terasa tidak sesuai alur? Karena setiap Gate-In masuk ke status `in_transit` (menunggu Lift-Off Alat Berat), dan penempatan lama menyebar datar ke 24–48 titik `Tier 1` sehingga tidak tampak menumpuk. Sekarang alurnya rapi & konsisten:
1. **Tahap 1 & 2 (`Pre-Advice` -> `Gate & EIR Digital`):** Scan atau masukkan 5, 10, atau 20+ kontainer lewat **`Kamera Barcode Gate` (Mode `IN`)**. Setiap kontainer tercatat EIR, billing Gate-In auto-paid, dan mendapat rekomendasi slot vertikal + Work Order `UNLOAD_TRUCK_TO_YARD`.
2. **Tahap 3 & 4 (`Alat & Work Order` atau `Yard Planning`):**
   * Jika hanya 1 kontainer: klik **`Jalankan WO`** pada barisnya.
   * Jika **banyak kontainer sekaligus**: klik tombol hijau **`Jalankan Semua WO Masuk Yard (N)`** di **`Alat & Work Order`** (atau **`Tumpuk Semua ke Yard (N Box)`** di banner **`Yard Planning`**).
   * Sistem mengeksekusi seluruh WO secara berurutan sesuai SOP:
     - Menumpuk vertikal per Bay (**`Bay 01`: `Row 1–4 Tier 1` → `Tier 2` → `Tier 3`**, lalu `Bay 02`, `Bay 03`, hingga `Tier 4`) dengan verifikasi gravitasi & anti-bentrok.
     - Memindahkan truk pengantar ke status **`Menunggu Trigger Gate-Out` (`at_gate`)** (tidak langsung keluar & tidak masuk Gate-In lagi!).
     - Otomatis menyambungkan listrik 380V bila masuk **`Blok REEFER`** atau rampa **`CFS`** bila kargo LCL.
     - Menyegarkan **`Peta 3D (Live)`** secara *real-time* sehingga tumpukan Tier 1–4 langsung terlihat rapi di setiap blok!

### 2. Alur Gate-Out Ketat: Tunggu di Gate-Out + Wajib Bayar + Wajib Setuju Keluar + Tiket QR
1. Setelah `Lift-Off` (truk chassis kosong) atau `Lift-On` (truk penjemput isi), truk otomatis berhenti dan **menunggu di area Gate-Out (`at_gate`)** — baik di basis data maupun animasi 3D Digital Twin.
2. **Validasi 2 Syarat Wajib Sebelum Palang Gate-Out Terbuka:**
   * **Syarat 1 — Tagihan Lunas (`Billing PAID`):** Jika masih ada invoice `PENDING` / `UNPAID` pada kontainer/truk terkait, Gate-Out otomatis ditolak (`BILLING_UNPAID`). Lunasi terlebih dahulu di **`Billing & Tarif`**.
   * **Syarat 2 — Persetujuan Keluar (`Setujui Keluar`):** Supervisor/Petugas wajib menekan **`Setujui Keluar`** pada panel antrean Gate-Out di **`Gate & EIR Digital`** atau **`Milestone Truk`**. Tanpa persetujuan ini, Gate-Out ditolak (`APPROVAL_REQUIRED`).
3. **Cetak Label QR Gate Pass:** Klik tombol cetak tiket untuk mencetak **Tiket QR Gate Pass** (siap dipindai di kamera Mode `OUT`), lalu lakukan **`Scan Keluar`** atau **`Trigger Gate-Out`**. Barulah truk melaju keluar gerbang di 3D Digital Twin dan log aktivitas tercatat dengan jam **WIB saat ini**.

### 3. Alur Kereta Api Intermodal 2-Mode (`Kereta & Manifest` — Baru!)
Alur kereta api kini sederhana, realistis, dan terhubung langsung ke **`Alat & Work Order`** serta **`Peta 3D (Live)`**:
* **Skenario A — Kereta Datang Kosong (Muat Kontainer Lapangan -> Berangkat ke Pelabuhan):**
  1. Buka **`Kereta & Manifest`**, pada panel **1A (`Kereta Datang Kosong & Berangkatkan`)** pilih jadwal kereta outbound (`KA 2519`, `KA 2521`, atau `KA 2522`) lalu klik **`Kereta Datang Kosong`**. Rangkaian kereta meluncur masuk ke `Track-02` di 3D Digital Twin.
  2. Pada panel **2A (`Kontainer Lapangan -> Jadwal KA Outbound`)**, setiap kontainer ekspor/reposisi di Yard sudah dipetakan ke jadwal KA-nya (bisa diubah via dropdown jadwal KA).
  3. Klik **`Perintahkan Operator`** untuk mengirim Work Order `LOAD_YARD_TO_RAIL` ke **`RTG-01`** di **`Alat & Work Order`** (atau eksekusi langsung). Setelah `RTG-01` selesai memuat, kontainer naik ke gerbong (`on_rail`) dan indikator kapasitas gerbong bertambah.
  4. Setelah muatan penuh (atau sesuai kebutuhan operasional), klik **`Berangkatkan Kereta`** -> rangkaian kereta meluncur keluar meninggalkan siding di 3D Digital Twin menuju Tanjung Priok (Pasoso).
* **Skenario B — Kereta Datang Bawa Barang (Bongkar Muatan Rel -> Lapangan Yard):**
  1. Pada panel **1B (`Kereta Datang Bawa Barang`)**, pilih jadwal inbound (`KA 2518` atau `KA 2520`) lalu klik **`Kereta Datang Bawa Barang`**. Rangkaian kereta masuk ke `Track-01` dengan kontainer sudah berada di atas gerbong (`on_rail`).
  2. Pada panel **2B (`Muatan Kereta Datang -> Bongkar ke Yard`)**, klik **`Perintahkan Operator`** untuk mengirim WO `UNLOAD_RAIL_TO_YARD` ke **`RTG-01`**, lalu eksekusi satuan atau sekaligus lewat **`Jalankan Semua WO Masuk Yard`** di **`Alat & Work Order`** -> seluruh muatan kereta langsung tertumpuk vertikal di **`Blok D`** (Buffer Siding KA).

### 4. Jalur Khusus (CFS LCL, Reefer 380V, Depo Empty, Bea Cukai X-Ray & E-Seal)
* **Gudang CFS (LCL):** Masuk via `Gate-In` -> deteksi di **5 Rampa (`D1–D5`)** -> **`Bongkar LCL` (`STRIPPING`)** (box kosong otomatis pindah ke **`Blok EMPTY`**) -> **`+ Timbang Kargo (HW-21)`** -> truk lokal **`Ambil LCL`** -> **`Selesai`** -> **Gate-Out**.
* **Pendingin (Reefer 380V):** `Lift-Off` ke `Blok REEFER` otomatis menyambungkan listrik **`Auto-Plug HW-23`**. Pantau suhu & 300 soket. **Wajib klik `Un-Plug` K3** sebelum **`Lift-On`** diizinkan!
* **Depo Kontainer Kosong (`Blok EMPTY`):** Box hasil stripping/empty return berstatus **`Cuci / Repair`** -> klik **`Selesai -> Siap Pakai`** -> alokasikan ke **Release Order Ekspor (FIFO)**, **Street Turn**, atau **Order Reposisi**.
* **Bea Cukai & D/O (`customs`):** Jalankan **`Analisis Risiko Semua (CEISA)`** -> terbitkan **`SPPB`** & **`Rilis D/O`**. Untuk Jalur Merah (`NHI P2`), kontainer dipindah ke **`Blok E (Behandle)`** -> pindai **`X-Ray 6 MeV (HW #19)`** -> **`Input LHP`** -> **`SPPB`**, serta kelola **`Smart GPS E-Seal (JT701)`** (`Buka Kunci` + `Cetak BAP E-Seal A4`).

---

## 🚨 BAGIAN 3: Panduan Uji Anomali, Interlock & Pemulihan (Sesi Tanya Jawab Penguji)

1. **Anomali Pre-Advice (`Pre-Advice & Booking` -> `SOP`):** Filter **`Hanya Data Anomali`** (`DOC_DO_EXPIRED`, `VGM_OVERWEIGHT`, `SEAL_TAMPERED`, `OCR_CHECKDIGIT_ERROR`, dll.). Jika dicoba scan di Gate-In, palang otomatis menolak. Selesaikan via tombol **`SOP`** (*Tolak & Putar Balik -> BA* atau *Atasi Sesuai SOP*).
2. **Anti Double-Scan (`409 ALREADY_SCANNED`):** Pindai tiket `PG-...` yang sama dua kali pada mode `Gate-In` -> otomatis ditolak tanpa billing ganda.
3. **Interlock Gate-Out (`BILLING_UNPAID` / `APPROVAL_REQUIRED` / `PROCESS_NOT_COMPLETED`):** Coba keluarkan truk yang belum lunas tagihan atau belum diklik **`Setujui Keluar`** -> sistem menolak keluar dan menyebut syarat yang belum terpenuhi.
4. **Interlock K3 Listrik Reefer `380V`:** Coba `Lift-On` kontainer Reefer yang masih `PLUGGED` di **`Alat & Work Order`** -> terkunci bertuliskan **`Steker 380V Aktif`** sampai operator menekan **`Un-Plug`** di modul **`Pendingin (Reefer)`**.
5. **Mode Darurat Offline & DLQ (`Pre-Advice & Booking`):** Gunakan panel **`Mode Darurat / Input Manual SPPB & D/O (Jejak Audit Wajib)`** atau pulihkan antrean error di tab **`Proteksi Jaringan & DLQ`**.
6. **Guardrail Keuangan AI Agent (`>= Rp 5 Jt` HITL):** Minta AI Agent menerbitkan transaksi `>= Rp 5.000.000` -> otomatis ditahan pada status **`HITL_PENDING`** hingga supervisor menekan **`Setujui`** atau **`Tolak`**.

---

## 🎯 BAGIAN 4: Catatan Kejujuran Akademik
1. Seluruh aturan bisnis (validasi 7 tahap, interlock Gate-In/Gate-Out, auto-stacking vertikal Tier 1–4, billing otomatis, 2-mode kereta api, dan Digital Twin 3D *real-time*) berjalan **100% live membaca & menulis ke basis data MySQL** (`localhost` maupun hosting **InfinityFree**).
2. Integrasi perangkat keras fisik lapangan (`ANPR/OCR`, jembatan timbang `80T`, `X-Ray`, `E-Seal`, `HW-06`, `LoRaWAN`) dan sistem eksternal produksi (`CEISA 4.0`, `PT KAI`, `Odoo Cloud`) direpresentasikan melalui antarmuka prototipe web dan pencatatan transaksi basis data akademik.
3. Seluruh modul simulator statis/non-terintegrasi telah dihapus agar setiap halaman pada portal mencerminkan satu alur operasional Dry Port yang terpadu.
