# Panduan Live Demo End-to-End — CIDP Dry Port

Dokumen ini adalah skenario demonstrasi resmi yang selaras dengan implementasi kode aktual, [`docs/STATUS_IMPLEMENTASI.md`](STATUS_IMPLEMENTASI.md), dan [`docs/TABEL_ASUMSI_DEMO.md`](TABEL_ASUMSI_DEMO.md).

> **Penting Saat Presentasi:** Jelaskan secara jujur bahwa aplikasi ini adalah **prototipe akademik** berbasis MySQL lokal. Tombol pemicu sensor/perangkat keras, status Bea Cukai, jadwal kereta, dan sinkronisasi ERP bersifat **Simulasi**, sedangkan koneksi ke perangkat lapangan dan sistem produksi eksternal **Belum tersedia**.

---

## 1. Persiapan Sebelum Demo

1. Jalankan **Apache** dan **MySQL** di XAMPP, lalu buka `http://localhost/Conclusion_Intermodal_Dry_Port/`.
2. Klik **Masuk Portal** dan gunakan akun demo lokal (`admin@cidp.ac.id` / `admin123`).
3. Untuk memulai dari kondisi bersih, jalankan **Reset Stok Demo** melalui menu **Pre-Advice & Booking** atau **Gate & EIR Digital** (menyediakan 135 kontainer contoh yang siklusnya berputar otomatis).

---

## 2. Alur Demo Satu Kontainer Baku (`MSKU9182374`)

Gunakan satu contoh utama dari [`docs/TABEL_ASUMSI_DEMO.md`](TABEL_ASUMSI_DEMO.md) agar penguji mudah mengikuti keputusan operasional dari awal sampai akhir:
* **Kontainer:** `MSKU9182374` (`40FT HIGH CUBE`, Dry, Maersk Line, Consignee: PT Samudera Logistik Prima)
* **Truk Pengantar (Drop-Off):** `B 9481 UEK`
* **Truk Penjemput (Pick-Up):** `B 9104 KLR`

### Langkah 1 — Pre-Advice & Appointment (Status: *Aktif di prototipe* / *Simulasi*)
* Buka menu **Pre-Advice & Booking** (atau **Appointment Truk**).
* Tunjukkan bahwa data kedatangan `MSKU9182374` sudah terdaftar berstatus *Expected* sebelum truk tiba, sehingga petugas gerbang tidak perlu mengetik ulang data dasar.

### Langkah 2 — Gate-In Truk Pengantar & Pemeriksaan Awal (Status: *Aktif di prototipe* / Pemicu sensor: *Simulasi*)
* Buka menu **Gate & EIR Digital**.
* Pada jalur masuk pengantar, pilih `MSKU9182374` dengan truk **`B 9481 UEK`**.
* Picu penerimaan Gate-In & pencatatan berat/kondisi awal (EIR). Sistem menerima kontainer untuk diturunkan ke lapangan penumpukan.

### Langkah 3 — Penempatan Yard & Lift-Off Alat Berat (Status: *Aktif di prototipe* / GPS alat: *Simulasi*)
* Buka menu **Yard Planning** untuk menentukan/melihat rekomendasi slot (Blok A/B; atau Blok E jika Jalur Merah, Blok Reefer jika pendingin).
* Buka menu **Alat & Work Order**, lalu selesaikan perintah kerja **Lift-Off**.
* **Keputusan Operasional Penting:** Begitu kontainer diturunkan ke Yard, truk pengantar **`B 9481 UEK`** otomatis selesai tugas dan **langsung keluar kosong**.

### Langkah 4 — Pemeriksaan Bea Cukai, Rilis D/O, & Pembayaran (Status: *Simulasi* & *Aktif di prototipe*)
* **Uji Penolakan Gate-Out:** Kembali ke **Gate & EIR Digital** dan coba proses pengeluaran sebelum dokumen lengkap $\to$ sistem **menolak otomatis** karena SPPB, D/O, atau pembayaran belum terpenuhi.
* Buka menu **Bea Cukai & D/O**: peragakan opsi tahan ke **Jalur Merah** (membuat hold) lalu terbitkan **SPPB Hijau** serta **Rilis D/O**.
* Buka menu **Billing & Tarif**: tunjukkan rincian biaya (*asumsi demo* sesuai [`docs/TABEL_ASUMSI_DEMO.md`](TABEL_ASUMSI_DEMO.md)), lalu lakukan verifikasi pelunasan.

### Langkah 5 — Truk Penjemput Masuk, Lift-On, & Gate-Out (Status: *Aktif di prototipe*)
* Di menu **Gate & EIR Digital**, masukkan truk penjemput baru **`B 9104 KLR`** yang datang membawa **chassis kosong**.
* Di menu **Alat & Work Order**, selesaikan perintah kerja **Lift-On** (menaikkan `MSKU9182374` ke atas chassis `B 9104 KLR`).
* Kembali ke **Gate & EIR Digital**, klik **Gate-Out** $\to$ palang keluar diizinkan terbuka karena seluruh syarat terpenuhi.

### Langkah 6 — Lanjutan Siklus: Empty Return, Street Turn, & Ekspor Kereta
* **Empty Return & Street Turn:** Buka menu **Kontainer Kosong** untuk menunjukkan pengembalian kontainer kosong, inspeksi EIR (*Clean / Cleaning / Repair*), alokasi *Empty Release*, dan pencocokan *Street Turn*.
* **Ekspor via Kereta:** Buka menu **Kereta & Manifest** untuk menunjukkan konsolidasi kontainer ekspor berdasarkan *closing time* ke manifest kereta menuju pelabuhan *(simulasi konfirmasi pelabuhan)*.
* **Simulasi Gangguan Server:** Jika diperlukan, buka menu **Pre-Advice & Booking** untuk memperagakan mode **Server Lag / Offline Buffer** dengan penandaan audit manual.
