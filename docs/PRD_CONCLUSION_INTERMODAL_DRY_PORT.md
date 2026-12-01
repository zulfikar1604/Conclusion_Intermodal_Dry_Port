# Product Requirements Document (PRD) — Prototipe CIDP Dry Port Management System

| Atribut | Keterangan |
|---|---|
| **Nama Prototipe** | Conclusion Intermodal Dry Port Management System (CIDP) |
| **Institusi** | ITL Trisakti — Mata Kuliah Teknologi dan Perangkat Lunak Logistik |
| **Status Implementasi** | Mengacu ke [`docs/STATUS_IMPLEMENTASI.md`](STATUS_IMPLEMENTASI.md) (**Aktif di prototipe** / **Simulasi** / **Belum tersedia**) |
| **Asumsi & Tarif Demo** | Mengacu ke [`docs/TABEL_ASUMSI_DEMO.md`](TABEL_ASUMSI_DEMO.md) *(seluruh angka bersifat asumsi demo)* |
| **Lampiran Teknis** | [`docs/lampiran_teknis/`](lampiran_teknis/) (OAuth/HMAC, skema database, JSON API, katalog hardware, 50 aktivitas, RACI) |

---

## 1. Latar Belakang & Prinsip Desain

Prototipe ini memodelkan operasional *Dry Port* intermodal untuk mengatasi masalah pencatatan berulang, salah penempatan kontainer di lapangan, dan kebocoran pencatatan tagihan. Tiga prinsip desain utama yang diterapkan:

1. **Kontainer sebagai objek utama:** Setiap proses mengubah status siklus hidup kontainer (isi maupun kosong).
2. **Berbasis event bertimestamp:** Gate-In, *Lift-Off*, SPPB terbit, rilis D/O, *Lift-On*, dan Gate-Out dicatat berurutan waktunya untuk menghitung *dwell time*, biaya, dan KPI.
3. **Aturan bisnis tertanam di sistem:**
   - Gate-Out kontainer isi ditolak jika **SPPB + D/O + Pelunasan Tagihan + Lift-On** belum lengkap.
   - Gate-In ekspor ditolak jika **Booking + VGM + Seal** tidak valid.
   - Gate-In *Empty Return* ditolak jika *dry port* bukan lokasi pengembalian yang diizinkan oleh *shipping line*.
   - *Street Turn* hanya dapat diproses setelah lolos inspeksi EIR dan disetujui *shipping line*.

---

## 2. Daftar Modul & Status Resmi

| Modul | Fungsi Operasional Utama | Status |
|---|---|---|
| **Pre-Advice & Booking** (`integration`, `trucking`) | Pencatatan kontainer yang akan datang/keluar & penjadwalan slot truk (*appointment*) | **Aktif di prototipe** *(Pemicu EDI/sensor: **Simulasi**)* |
| **Gate & EIR Digital** (`gate`) | Gate-In pengantar, validasi dokumen, EIR digital, Gate-Out penjemput | **Aktif di prototipe** *(Kamera OCR/timbangan: **Simulasi**)* |
| **Yard Planning** (`yard`) | Alokasi slot Blok–Bay–Row–Tier, pemisahan Jalur Merah/Reefer/Ekspor/Empty | **Aktif di prototipe** |
| **Alat & Work Order** (`alat`) | Antrean perintah kerja alat berat (Lift-Off, pindah blok, Lift-On) | **Aktif di prototipe** *(GPS/RTK alat: **Simulasi**)* |
| **Kontainer Kosong** (`empty_depot`) | Stok per *shipping line* (Min/Max), EIR cleaning/repair, release FIFO, street turn, reposisi | **Aktif di prototipe** |
| **Gudang CFS (LCL)** (`cfs`) & **Scan QR** (`scanner`) | Stripping/stuffing LCL, penempatan palet di 144 rak, pemindaian kode palet/box | **Aktif di prototipe** / **Simulasi** |
| **Kereta & Manifest** (`intermodal`) | Konsolidasi ekspor berdasar *closing time*, manifest ke pelabuhan | **Aktif di prototipe** *(Jadwal KAI & konfirmasi port: **Simulasi**)* |
| **Bea Cukai & D/O** (`customs`) | Simulasi penetapan jalur PIB/PEB, penerbitan SPPB/NPE, & rilis D/O | **Simulasi** *(Koneksi nyata CEISA 4.0: **Belum tersedia**)* |
| **Billing & Tarif** (`billing`) | Perhitungan handling, storage, demurrage, detention, repair EIR, & kasir | **Aktif di prototipe** *(Odoo ERP & Bank: **Simulasi / Belum tersedia**)* |
| **Dashboard, State & Peta 3D** (`beranda`, `kontainer`, `twin`) | Ringkasan KPI, pelacakan status kontainer, & visualisasi 3D berbasis database | **Aktif di prototipe** *(Simulator 3D sandbox: **Simulasi**)* |

---

## 3. Alur Operasional Baku (1 Contoh Kontainer)

Seluruh skenario operasional pada PRD ini mengacu pada satu contoh baku di [`docs/TABEL_ASUMSI_DEMO.md`](TABEL_ASUMSI_DEMO.md):
- Kontainer **`MSKU9182374`** (`40FT HIGH CUBE`, Maersk Line, `BL-MAEU-918237`, PT Samudera Logistik Prima).
- Truk pengantar **`B 9481 UEK`** masuk Gate-In $\to$ kontainer diturunkan di Yard (*Lift-Off*) dan truk pengantar keluar kosong $\to$ dokumen PIB/SPPB, D/O, dan tagihan diselesaikan $\to$ truk penjemput **`B 9104 KLR`** masuk membawa *chassis* kosong $\to$ *Lift-On* $\to$ Gate-Out diizinkan.

---

## 4. Batasan & Pengembangan Berikutnya (**Belum tersedia**)

Integrasi produksi ke perangkat keras fisik (ANPR, jembatan timbang, RFID UHF, LoRaWAN, sensor rel), Bea Cukai CEISA 4.0/INSW, EDI *shipping line*, operator kereta api, dan *payment gateway* perbankan belum tersedia pada versi prototipe akademik ini.
