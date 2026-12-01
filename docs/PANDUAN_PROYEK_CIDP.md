# Panduan Proyek & Arsitektur Operasional — Conclusion Intermodal Dry Port (CIDP)

> **Rujukan Tunggal:**
> * Status modul resmi: [`docs/STATUS_IMPLEMENTASI.md`](STATUS_IMPLEMENTASI.md)
> * Tarif, kapasitas, berat, & contoh baku: [`docs/TABEL_ASUMSI_DEMO.md`](TABEL_ASUMSI_DEMO.md)
> * Lampiran teknis (OAuth/HMAC, skema database, JSON API, hardware, RACI & CAPEX/OPEX): [`docs/lampiran_teknis/`](lampiran_teknis/)

---

## 1. Identitas Akademik & Tujuan Prototipe

* **Kelompok Konsultan:** Conclusion Supply Chain Consultant (ITL Trisakti — Semester 5)
* **Mata Kuliah:** Teknologi dan Perangkat Lunak Logistik (*Topik 7: Inland Container Depot & Dry Port Management*)
* **Dosen Pengampu:** Dr. Tigor Franky, S.T., M.T.
* **Tujuan:** Menyediakan **prototipe web** untuk memodelkan alur operasional *Dry Port* intermodal berbasis objek **kontainer**, pencatatan **event bertimestamp**, dan **aturan bisnis** yang tertanam di sistem.

> **Batasan Simulasi:** Seluruh pemicu sensor/perangkat keras, status Bea Cukai, jadwal kereta api, dan integrasi ERP pada prototipe ini berstatus **Simulasi** atau **Belum tersedia** untuk produksi nyata.

---

## 2. Ruang Lingkup Operasional (5 Alur Utama)

1. **Inbound Impor (Isi):** Pre-Advice (*Expected*) $\to$ Tiba di Gate (`B 9481 UEK`) $\to$ Penempatan Yard $\to$ PIB/SPPB + D/O Released $\to$ Pelunasan Tagihan $\to$ Truk Penjemput (`B 9104 KLR`) Gate-Out.
2. **Outbound Ekspor (Isi):** Booking & Release Order $\to$ Pengambilan Empty $\to$ Stuffing & Seal $\to$ Gate-In Ekspor (Booking + VGM + Seal) $\to$ PEB/NPE $\to$ Konsolidasi *Closing Time* $\to$ Manifest Kereta/Truk ke Pelabuhan.
3. **Empty Return:** Validasi lokasi pengembalian yang diizinkan $\to$ Inspeksi EIR (*Clean / Needs Cleaning / Needs Repair*) $\to$ Penumpukan per *shipping line* & ukuran $\to$ Penghentian argo *detention*.
4. **Empty Release:** Alokasi stok *Available* ke *Release Order* $\to$ Penjemputan & Gate-Out kosong.
5. **Street Turn & Reposisi:** Pemanfaatan langsung kontainer kosong hasil impor untuk ekspor (dengan persetujuan *shipping line* dan lolos inspeksi) serta reposisi surplus/defisit.

---

## 3. Batasan Pemisahan Sistem (Operasional vs Keuangan)

* **Modul Operasional Terminal (TMS, YMS, WMS/CFS, Empty Depot):** Mengatur antrean gerbang, rekomendasi slot tumpuk, perintah kerja alat berat, inspeksi kondisi kontainer (EIR), dan manifest angkutan.
* **Modul Keuangan & Penagihan (Billing):** Menerima catatan aktivitas operasional yang menimbulkan biaya (handling, penumpukan melewati *free time*, *demurrage*, *detention*, perbaikan EIR, angkutan kereta) dan mengunci Gate-Out selama tagihan belum dilunasi.
* **Status Koneksi Eksternal:** Di prototipe, seluruh transaksi tersimpan di MySQL lokal (**Aktif di prototipe**), sedangkan pengiriman ke sistem akuntansi ERP eksternal dan perbankan berstatus **Simulasi / Belum tersedia**.

---

## 4. Contoh Alur Satu Kontainer Baku (`MSKU9182374`)

Seluruh detail ukuran, tarif, dan urutan operasional untuk kontainer contoh **`MSKU9182374`** (`40FT HIGH CUBE`, truk pengantar `B 9481 UEK`, truk penjemput `B 9104 KLR`) mengikuti [`docs/TABEL_ASUMSI_DEMO.md`](TABEL_ASUMSI_DEMO.md).

---

## 5. Penjelasan Konsep Simulasi Perangkat Keras

Karena prototipe dijalankan di lingkungan akademik tanpa perangkat keras fisik (kamera ANPR, jembatan timbang 80 ton, antena RFID UHF, GPS alat berat), pemicu dari antarmuka web berfungsi sebagai **Simulasi** pengirim sinyal ke sistem pusat. Untuk spesifikasi detail arsitektur API, OAuth/HMAC, daftar hardware, dan analisis biaya, lihat folder [`docs/lampiran_teknis/`](lampiran_teknis/).
