# Panduan Master Presentasi Final — Conclusion Intermodal Dry Port (CIDP)

Dokumen ini adalah ringkasan naskah presentasi yang selaras dengan **[Status Implementasi Tunggal](STATUS_IMPLEMENTASI.md)**, **[Tabel Asumsi Demo Tunggal](TABEL_ASUMSI_DEMO.md)**, dan **[Panduan Live Demo End-to-End](URUTAN_LIVE_DEMO_END_TO_END_CIDP.md)**.

---

## 1. Pesan Inti Presentasi (Jujur & Terukur)

* **Apa yang kami bangun:** Prototipe web terintegrasi untuk operasional *Dry Port* intermodal berbasis objek kontainer, pencatatan event bertimestamp, dan aturan bisnis otomatis di atas basis data MySQL lokal.
* **Status Implementasi yang Disampaikan ke Penguji:**
  - **Aktif di prototipe:** Dashboard & KPI, State Kontainer, Appointment Truk, Gate & EIR Digital, Yard Planning, Alat & Work Order, Kontainer Kosong (Empty Return, Release, Street Turn, Reposisi), Gudang CFS, Kereta & Manifest, Pendingin (Reefer), Billing & Tarif, Peta 3D (Live), dan Pengaturan.
  - **Simulasi:** Pemicu sensor/perangkat keras (ANPR, jembatan timbang 80T, GPS alat, LoRaWAN reefer, HHT/scanner), status Bea Cukai & D/O, jadwal KAI/Pelabuhan, simulasi server lag/offline, serta Simulator 3D.
  - **Belum tersedia:** Koneksi perangkat keras lapangan nyata, integrasi produksi Bea Cukai CEISA 4.0 / INSW, EDI *shipping line* nyata, sistem produksi PT KAI/Pelabuhan, dan *payment gateway* perbankan.

---

## 2. Alur Presentasi 1 Kontainer Baku (`MSKU9182374`)

1. **Pre-Advice & Appointment:** Kontainer contoh **`MSKU9182374`** (`40FT HIGH CUBE`, Maersk Line, PT Samudera Logistik Prima) terdaftar berstatus *Expected* sebelum truk tiba.
2. **Gate-In Pengantar (`B 9481 UEK`):** Truk pengantar masuk, timbang & inspeksi awal (EIR) dicatat.
3. **Yard & Lift-Off:** Kontainer ditempatkan di slot Yard; setelah diturunkan (*Lift-Off*), truk pengantar **`B 9481 UEK`** keluar sebagai *chassis* kosong.
4. **Bea Cukai, D/O & Billing:** Uji penolakan Gate-Out sebelum syarat lengkap $\to$ terbitkan **SPPB**, **D/O Released**, dan lunasi tagihan sesuai tarif *asumsi demo* di [`TABEL_ASUMSI_DEMO.md`](TABEL_ASUMSI_DEMO.md).
5. **Truk Penjemput (`B 9104 KLR`), Lift-On & Gate-Out:** Truk penjemput masuk membawa *chassis* kosong $\to$ *Lift-On* $\to$ Gate-Out diizinkan.
6. **Empty Return, Street Turn & Kereta:** Peragakan siklus berulang kontainer kosong di menu **Kontainer Kosong** serta muat ekspor ke **Kereta & Manifest**.

---

## 3. Rujukan Tambahan
* Rincian teknis (OAuth/HMAC, skema tabel MySQL, contoh JSON API, katalog hardware, daftar 50 kegiatan, RACI, dan model finansial) ditempatkan terpisah di [`docs/lampiran_teknis/`](lampiran_teknis/).
