# 📘 PANDUAN LENGKAP PRESENTASI & LIVE DEMO STEP-BY-STEP
## Alur Normal End-to-End + Seluruh Skenario Gagal/Anomali & Cara Mengatasinya
### Conclusion Intermodal Dry Port (CIDP — 35 Hektar)

**Mata Kuliah:** Teknologi dan Perangkat Lunak Logistik — Semester 5 (ITL Trisakti)  
**Dosen Pengampu:** Dr. Tigor Franky, S.T., M.T.  
**Kelompok 7:** *Conclusion Supply Chain Consultant*

> **PETUNJUK PENTING UNTUK SELURUH ANGGOTA TIM:**
> 1. Panduan ini menggunakan **100% bahasa sederhana dan Nama Menu di Sidebar Kiri** (tanpa istilah kodingan / nama file rumit).
> 2. Gaya presentasi kita adalah **PRESENTASI SAMBIL LANGSUNG DEMO**: buka menu di Sidebar kiri $\to$ ucapkan penjelasannya $\to$ langsung klik tombol langkah demi langkah di layar.
> 3. Dosen sangat menilai tinggi (**Bobot 20% Mitigasi Risiko**) kemampuan sistem menghadapi masalah. Karena itu, di setiap bagian sudah dilengkapi **Contoh Kasus Gagal / Anomali** beserta **Langkah Klik Cara Mengatasinya** sampai beres!

---

## 📌 BAGIAN 1: Peta 16 Menu di Sidebar Kiri & Pembagian Tugas 5 Anggota

Kenali posisi menu di **Sidebar Sebelah Kiri** layar aplikasi dan siapa yang menjelaskannya:

| Grup di Sidebar Kiri | Nama Menu Persis di Sidebar | Penanggung Jawab (PIC) | Apa yang Ditunjukkan (Normal + Saat Ada Masalah/Gagal) |
| :--- | :--- | :--- | :--- |
| *(Halaman Awal)* | **Halaman Depan & Login** | **1. Zulfikar** *(Ketua)* | Profil kawasan Dry Port 35 Ha & masuk satu pintu ke konsol utama. |
| **EXEC • Ringkasan** | **Beranda Utama** | **1. Zulfikar** *(Ketua)* | Angka kinerja utama (OTIF, akurasi antrean, waktu layanan, pendapatan) & pelacak posisi kontainer instan. |
| **EXEC • Ringkasan** | **Peta 3D (Live)** *(+ tombol **Tour Simulator 3D**)* | **1. Zulfikar** *(Layar Proyektor Standby)* | Visual 3D seluruh terminal *real-time*, denah petak **KOSONG vs TERISI**, serta **Demo 6 Anomali Lapangan & Tombol SOP Tolak / Atasi**. |
| **EXEC • Ringkasan** | **Integrasi API** | **3. Juan** *(dibantu Armansyah & Afriansayah)* | Daftar rencana truk masuk, **Demo 6 Kegagalan Jaringan/Keamanan (Anti-Input Dobel, Data Palsu, Truk Liar, Internet Down)**, & koneksi **Odoo**. |
| **EXEC • Ringkasan** | **AI Agent Otonom** | **1. Zulfikar** *(Penutup)* | Chat pintar **Google AI Studio (Gemini)** pembuat grafik otomatis + **Demo Aksi AI yang Ditahan Pengaman Manusia (HITL)**. |
| **TMS • Transportasi** | **Gerbang & Timbang** | **2. Armansyah** | 10 lajur gerbang otomatis, timbangan 80 Ton, cetak Surat Jalan A4 + **Demo Gagal Keluar Gerbang karena Belum Bayar / Belum SPPB**. |
| **TMS • Transportasi** | **Truk & Antrean** | **3. Juan** | Daftar pergerakan truk pengangkut, waktu tunggu, & riwayat perjalanan. |
| **TMS • Transportasi** | **Rel Kereta Api** | **3. Juan** | Muat/bongkar kontainer ke gerbong Kereta Api `KA 2518`/`KA 2519` & cek sensor roda rel. |
| **YMS • Lapangan (Yard)** | **Lapangan Yard** | **3. Juan** | Peta tumpukan **Blok–Bay–Row–Tier** & memindahkan kontainer ke petak kosong secara *live*. |
| **YMS • Lapangan (Yard)** | **Alat Berat** | **2. Armansyah** | Posisi GPS 15 alat berat (*Reach Stacker, RTG, Forklift, Truk Langsir*) & kirim tugas ke kabin operator. |
| **YMS • Lapangan (Yard)** | **Data Kontainer** | **3. Juan** | Daftar seluruh kontainer beserta tombol jejak riwayat (*Milestone*) dari awal sampai akhir. |
| **YMS • Lapangan (Yard)** | **Pendingin (Reefer)** | **2. Armansyah** | Pantau 300 colokan listrik 380V kontainer dingin + **Demo Alarm Suhu Bocor & Genset Cadangan Otomatis (ATS)**. |
| **WMS • Gudang & Scan** | **Gudang CFS** | **3. Juan** | Bongkar isi kontainer di 5 pintu rampa & susun palet ber-barcode ke 144 rak gudang. |
| **WMS • Gudang & Scan** | **Scan QR / Box** | **4. Naufal** | Pindai kamera/gambar barcode palet GS1 & kontainer + **Demo Deteksi Barcode Palsu/Salah Angka Cek**. |
| **ERP • Pabean & Tagihan** | **Bea Cukai** | **4. Naufal** | Integrasi **CEISA 4.0**, **Demo Tahan Kontainer ke Jalur Merah, Simulasi Kawat Segel Putus, Scan X-Ray, & Rilis SPPB Hijau**. |
| **ERP • Pabean & Tagihan** | **Tagihan & Bayar** | **5. Afriansayah** | Hitung tarif otomatis tanpa kebocoran, lunasi tagihan untuk membuka kunci gerbang keluar, cetak Faktur A4, & kirim ke **Cloud ERP Odoo**. |
| *(Pojok Kiri Bawah)* | **Pengaturan** | **1. Zulfikar** | Atur batas toleransi keselamatan (berat maksimal, suhu aman), akun pengguna, ganti bahasa ID/EN, & backup data. |

---

## 🔄 BAGIAN 2: Gambaran Besar Alur End-to-End (Normal vs Saat Terjadi Masalah)

Bagaimana seluruh halaman di atas saling menyambung dari awal sampai akhir? Ikuti alur cerita sederhana ini:

1. **Pendaftaran Awal Tanpa Ketik Ulang (*Pre-Advice*):** Sebelum truk berangkat dari pabrik/pelabuhan, datanya sudah masuk di menu **`Integrasi API`**. Jadi petugas di lapangan **tidak pernah mengetik ulang** nomor plat atau nomor kontainer (*Zero Re-Entry Data*).
2. **Masuk Pintu Gerbang & Timbang 80 Ton:** Truk tiba di menu **`Gerbang & Timbang`**.
   * *Jika Normal:* Palang buka otomatis, truk ditimbang, biaya timbang otomatis masuk ke tagihan.
   * *Jika Bermasalah (Misal surat jalan mati, salah bawa kontainer, segel putus, atau muatan kelebihan berat > 5%):* Sistem langsung **mengunci palang merah**! Petugas diberi 2 pilihan SOP: **Tolak & Putar Balik (cetak Berita Acara Penolakan)** atau **Atasi Masalah Sesuai SOP** baru boleh lanjut.
3. **Diangkat Alat Berat ke Lapangan / Gudang / Pendingin:**
   * Kontainer diangkat oleh *Reach Stacker* (menu **`Alat Berat`**) menuju susunan petak di menu **`Lapangan Yard`**, atau dibongkar isinya menjadi palet di menu **`Gudang CFS`**, atau dicolokkan ke listrik $-18^\circ\text{C}$ di menu **`Pendingin (Reefer)`**.
   * Semua gerakan ini **langsung terlihat hidup secara 3D** di layar proyektor **`Peta 3D (Live)`** (kotak **`KOSONG`** langsung berubah jadi **`TERISI`**).
4. **Pemeriksaan Pajak & Dokumen Impor/Ekspor:** Di menu **`Bea Cukai`** dan **`Scan QR / Box`**.
   * *Jika Bermasalah:* Barang mencurigakan dikunci ke **Jalur Merah** (warna kontainer di 3D berubah merah menyala & tidak bisa keluar!).
   * *Cara Mengatasi:* Diperiksa lewat mesin X-Ray di Blok Behandle, setelah aman baru diterbitkan izin **SPPB Jalur Hijau**.
5. ** Tagihan Otomatis & Pembayaran ke Odoo ERP:** Di menu **`Tagihan & Bayar`**, seluruh kegiatan dari nomor 2–4 otomatis berkumpul menjadi tagihan Rupiah. Pelanggan melunasi tagihan, dan datanya dikirim *online* ke aplikasi akuntansi pihak ketiga **Cloud ERP Odoo**.
6. **Keluar Terminal / Naik Kereta Api:** Setelah **2 syarat kunci terpenuhi sekaligus** (**Bea Cukai Hijau** + **Tagihan Lunas**), kontainer resmi diizinkan keluar lewat **`Gerbang & Timbang`** atau dimuat ke gerbong di menu **`Rel Kereta Api`**!

---

## 🎤 BAGIAN 3: GILIRAN 1 — ZULFIKAR (Ketua Tim: Pembukaan, Beranda & Peta 3D Live)

### Langkah A — Halaman Depan & Login
1. Buka aplikasi di browser $\to$ klik tombol oranye **`MASUK PORTAL DPMS`** di kanan atas $\to$ klik tombol **`Masuk`**.
2. **Ucapkan Pembukaan Singkat:**
   > *"Selamat pagi/siang Bapak Dr. Tigor dan rekan-rekan. Kami dari Kelompok 7 mempresentasikan sistem **Conclusion Intermodal Dry Port (CIDP)** seluas 35 Hektar. Dry Port adalah pelabuhan darat di kawasan industri yang terhubung langsung ke pelabuhan laut lewat jalan tol dan jalur rel kereta api. Aplikasi kami ini dibangun dengan PHP, database terpusat MySQL, visualisasi 3D WebGL, serta terhubung ke pihak ketiga **Cloud ERP Odoo** dan **Google AI Studio (Gemini)** untuk menyatukan 3 aliran sekaligus—Fisik, Informasi, dan Keuangan—tanpa ketik ulang manual."*

### Langkah B — Menu Sidebar: `Beranda Utama`
1. Pastikan berada di menu **`Beranda Utama`** (grup **EXEC • Ringkasan**).
2. **Langkah 1 (Tunjuk Angka Kinerja Rubrik Dosen):** Tunjuk kartu KPI di atas — sebutkan bahwa ketepatan waktu **OTIF terjaga di atas 95%**, selisih peramalan kedatangan truk **MAE & MAPE di bawah 10%** (pada grafik *Gate vs VBS Demand*), waktu layanan gerbang **18,2 menit**, dan **0% kebocoran tagihan**.
3. **Langkah 2 (Demo Lacak Posisi Instan):** Pada kotak **`Pusat Kendali TOC: Pelacak Kargo, Palet CFS & 15 Armada Real-Time`**, klik salah satu tombol nomor kontainer contoh di samping kolom cari, lalu klik **`Lacak`** $\to$ tunjukkan posisi, truk, status Bea Cukai, dan tagihannya langsung muncul dari satu sumber data!

### Langkah C — Menu Sidebar: `Peta 3D (Live)` + Demo Desain Kosong/Terisi + Demo Anomali 3D!
1. Di Sidebar kiri, klik menu **`Peta 3D (Live)`** (pasang halaman ini di **Layar Proyektor** supaya dilihat terus selama presentasi).
2. **Langkah 1 (Tunjukkan Desain Petak Kosong vs Terisi Secara Real-Time):**
   * Di baris tombol bawah kanvas 3D (**`Inspeksi Desain Slot Live (Kosong vs Terisi)`**), klik **`Yard A`** (atau klik langsung lantai Blok A di gambar 3D) $\to$ tunjukkan kamera 3D mendekat dan di panel kanan muncul denah kotak **`KOSONG`** (garis putus-putus) vs **`TERISI`**.
   * Klik tab **`Gudang CFS`** $\to$ tunjukkan 5 pintu rampa dan 144 rak gudang mana yang **`KOSONG`** dan **`TERISI`**.
   * Klik tab **`Gate 10 Lajur`** $\to$ tunjukkan 6 pintu masuk & 4 pintu keluar mana yang **`LAJUR KOSONG`** dan **`TERISI / OPEN`**.
   * Klik tab **`Rel KA`** $\to$ tunjukkan gerbong kereta mana yang **`KOSONG`** dan **`TERISI`**.
3. **Langkah 2 (DEMO CONTOH GAGAL / ANOMALI LANGSUNG DI 3D & CARA MENGATASINYA!):**
   * Klik tombol **`Pemicu Event Fisik (Yard & Gudang)`** di kanan atas halaman.
   * Gulir ke bagian bawah **`D. Simulasi Anomali & Masalah Lapangan (SOP Tolak / Atasi)`** — tunjukkan ke dosen bahwa kita punya **6 skenario masalah nyata di lapangan**!
   * **Contoh Uji Gagal 1 (Kita pilih Tolak):** Klik **`1. Anomali e-DO Expired & Pajak Belum Lunas (Lock Gate)`**.
     * *Apa yang Terjadi (Gagalnya):* Kamera 3D langsung mengarah ke Gerbang, dan di atas layar muncul pita peringatan merah besar **`INTERLOCK 3D AKTIF — OPERASI DITAHAN`** karena masa berlaku surat DO sudah habis! Palang gerbang mengunci rapat.
     * *Cara Mengatasinya (Opsi Tolak):* Tunjuk ada 2 kotak pilihan SOP resmi. Klik tombol merah kiri **`Tolak & Putar Balik (Cetak BA Penolakan)`** $\to$ tunjukkan sistem langsung menolak truk dan menerbitkan nomor **Berita Acara Penolakan (`BA-CIDP-...`)**!
   * **Contoh Uji Gagal 2 (Kita pilih Atasi & Lanjutkan):** Klik lagi **`Pemicu Event Fisik (Yard & Gudang)`** $\to$ klik **`3. Anomali Timbangan 80T SOLAS VGM > 5% (Overload 39,2T)`**.
     * *Apa yang Terjadi (Gagalnya):* Muncul peringatan merah bahwa di surat tertulis 26 Ton tetapi timbangan mencatat **39,25 Ton** (kelebihan 51%!), sehingga sistem otomatis **memblokir alat berat Reach Stacker** agar tidak celaka!
     * *Cara Mengatasinya (Opsi Selesaikan SOP):* Klik tombol hijau kanan **`Atasi Masalah Sesuai SOP & Lanjutkan 3D`** $\to$ sistem otomatis menerbitkan revisi sertifikat berat VGM (+ denda timbang ulang), membuka kunci blokir, dan operasi di 3D langsung berjalan normal kembali!
4. *(Sekilas 15 detik)* Tunjuk tombol ungu **`Tour Simulator 3D`** di kanan atas: jelaskan bahwa itu ruang simulasi murni yang tidak mengubah database, sedangkan **`Peta 3D (Live)`** ini murni digerakkan oleh database nyata. Biarkan **`Peta 3D (Live)`** tetap menyala di proyektor!

---

## 🛠️ BAGIAN 4: GILIRAN 2 — ARMANSYAH (Hardware, Gerbang, Alat Berat & Pendingin)

### Pembuka Armansyah (Kenapa Pakai Tombol Trigger Tanpa Alat Fisik Asli)
> *"Saya Armansyah di bagian Hardware & Infrastruktur. Karena di kelas tidak ada kamera gerbang, jembatan timbang 80 ton, dan mesin Reach Stacker asli, kami memakai **Tombol Trigger Sensor**. Di pelabuhan modern sekalipun, server pusat tidak dicolok kabel langsung ke palang, melainkan menerima kiriman data dari komputer tepi gerbang. Tombol Trigger kami mengirimkan paket data dan segel keamanan yang **100% sama persis** seperti kiriman sensor asli di lapangan."*

### Menu 1 Armansyah — Sidebar: `Gerbang & Timbang` (Grup `TMS • Transportasi`)
1. Klik menu **`Gerbang & Timbang`** di Sidebar kiri.
2. **Alur Normal (Memasukkan & Menimbang Truk):**
   * **Langkah 1:** Tunjuk **`Monitor Telemetri Plaza Gate 10 Lajur`** (6 pintu masuk `IN-01..06` dan 4 pintu keluar `OUT-01..04`).
   * **Langkah 2:** Klik tombol **`Trigger ANPR Masuk & Buka Palang`** (atau **`1-Click Gate-In Ekspor (VGM + Blok B)`**) $\to$ tunjuk ke proyektor 3D bahwa palang pintu terbuka otomatis tanpa ketik ulang nomor plat!
   * **Langkah 3:** Klik tombol **`Trigger Timbang & Terbitkan VGM`** $\to$ berat truk tercatat otomatis dan biaya timbang langsung masuk ke tagihan.
   * **Langkah 4:** Klik tombol kecil **`Pass`** pada tabel transaksi di bawah untuk membuka **Surat Jalan Resmi A4** ber-QR Code.
3. **Contoh Kasus Gagal di Gerbang & Cara Mengatasinya:**
   * *Contoh Gagal 1 (Nomor Kontainer Rusak / Salah Ketik):* Klik tab kedua **`Interactive OCR & ISO 6346`**. Di kotak kalkulator nomor kontainer, coba ubah 1 angka terakhirnya sembarang $\to$ sistem langsung menandai **TIDAK VALID (Merah)** karena rumus cek standar internasional tidak cocok! *Cara Mengatasinya:* Sistem langsung memberi tahu **angka cek yang benar** setelah petugas mengecek plat besi asli kontainer.
   * *Contoh Gagal 2 (Truk Nekat Mau Keluar Sebelum Lunas / Belum SPPB):* Kembali ke tab **`Monitoring Arus Gerbang`**, coba pilih kontainer yang tagihannya belum lunas lalu klik **`Trigger Rilis Gate-Out`** $\to$ sistem **MENOLAK & MENGUNCI PALANG KELUAR**! *Cara Mengatasinya:* Nanti akan diselesaikan oleh Naufal (di menu `Bea Cukai`) dan Afriansayah (di menu `Tagihan & Bayar`).

### Menu 2 Armansyah — Sidebar: `Alat Berat` (Grup `YMS • Lapangan (Yard)`)
1. Klik menu **`Alat Berat`** di Sidebar kiri.
2. **Langkah 1:** Tunjuk peta 15 unit armada (`4 Reach Stacker`, `5 E-RTG Crane`, `4 Forklift CFS`, `2 Shuttle Tractor`) beserta indikator BBM dan nama operatornya.
3. **Langkah 2:** Klik tombol **`+ Dispatch Job`** di kanan atas $\to$ pilih alat berat **`RS-01`** atau **`RS-02`**, pilih kontainer & blok tujuan $\to$ klik **`Kirim ke VMT Terminal`**. Tunjuk di proyektor 3D alat beratnya langsung jalan!

### Menu 3 Armansyah — Sidebar: `Pendingin (Reefer)` (Grup `YMS • Lapangan (Yard)`)
1. Klik menu **`Pendingin (Reefer)`** di Sidebar kiri.
2. **Alur Normal:** Klik **`+ Plug-In Baru`** $\to$ pilih kontainer pendingin & nomor colokan rak $\to$ klik **`Konfirmasi Plug-In`** (suhu terjaga $-18^\circ\text{C}$ & tagihan listrik otomatis berjalan).
3. **Contoh Kasus Gagal (Suhu Naik / Listrik Padam) & Cara Mengatasinya:**
   * *Contoh Gagalnya:* Bagaimana kalau karet pintu kontainer bocor sehingga suhu daging beku naik panas, atau listrik PLN tiba-tiba mati? (Bisa dipicu lewat tombol **`Alarm Suhu`** di menu `Integrasi API` atau klik **`Trigger Pemindaian Termal`** di halaman ini). Di layar langsung muncul indikator **ALARM MERAH** deviasi suhu!
   * *Cara Mengatasinya Step-by-Step:*
     1. Buka tab **`Kamera Termal HW-16 & Proteksi K3`** atau klik **`Trigger Pemindaian Termal`** untuk mendeteksi titik panas pada bodi kontainer.
     2. Jika listrik utama terganggu, klik tombol **`Trigger Simulasi ATS Genset`** $\to$ genset cadangan darurat otomatis menyala mengambil alih daya listrik 380V tanpa jeda sehingga muatan beku selamat!
     3. Klik **`Cetak Dokumen HACCP Suhu`** untuk mencetak bukti laporan suhu A4.

---

## 📦 BAGIAN 5: GILIRAN 3 — JUAN (Lapangan Yard, Gudang CFS, Rel KA & Pengaman Error Jaringan)

### Menu 1 Juan — Sidebar: `Lapangan Yard` (Grup `YMS • Lapangan (Yard)`)
1. Klik menu **`Lapangan Yard`** di Sidebar kiri. *(Minta Zulfikar klik tombol `Yard C` di proyektor `Peta 3D (Live)` agar terlihat petak-petak `KOSONG`).*
2. **Langkah 1:** Klik tombol **`+ Relokasi (VMT)`** di kanan atas halaman.
3. **Langkah 2:** Pilih kontainer yang mau dipindah, lalu klik tombol **`Auto-Slot Optimal`** (sistem pintar otomatis memilihkan petak kosong terbaik agar tidak menumpuk sembarangan / *anti-shuffling*), lalu klik **`Eksekusi Relokasi`**.
4. **Tunjuk Hasilnya:** Di proyektor 3D muncul cincin cahaya di Blok tujuan dan kotak **`KOSONG`** langsung berubah menjadi **`TERISI`** detik itu juga!
5. *(Sekilas 15 detik)* Klik menu **`Data Kontainer`** (klik tombol **`Milestone`** pada 1 kontainer untuk lihat jejak lengkapnya) dan menu **`Truk & Antrean`**.

### Menu 2 Juan — Sidebar: `Gudang CFS` (Grup `WMS • Gudang & Scan`)
1. Klik menu **`Gudang CFS`** di Sidebar kiri. *(Di proyektor 3D, klik tab desain `Gudang CFS`).*
2. **Langkah 1:** Klik tombol **`+ Job Order`** $\to$ pilih kontainer & pintu rampa (`D1`–`D5`) $\to$ klik **`Konfirmasi & Buka Rampa`**.
3. **Langkah 2:** Klik tombol **`Palet`** $\to$ masukkan barang ke petak rak yang kosong $\to$ klik **`Simpan & Cetak Barcode GS1`**. Tunjuk di proyektor bahwa Forklift bergerak dan rak gudang langsung berubah dari **`KOSONG`** menjadi **`TERISI`**!

### Menu 3 Juan — Sidebar: `Rel Kereta Api` (Grup `TMS • Transportasi`)
1. Klik menu **`Rel Kereta Api`** di Sidebar kiri. *(Di proyektor 3D, klik tab desain `Rel KA`).*
2. **Langkah 1:** Klik tombol hijau **`Muat ke Gerbong (Load)`** $\to$ pilih kontainer & gerbong kosong pada kereta `KA 2519` $\to$ konfirmasi muat. Gerbong di denah 3D langsung berubah menjadi **`TERISI`**.
3. **Langkah 2 (Cek Keselamatan Sensor Rel):** Klik tombol **`Uji Diagnostik Sinyal Sensor Roda Dual Track (Self-Test)`** di bagian sensor bawah untuk memastikan sensor penghitung roda kereta api tidak gagal baca sebelum kereta diberangkatkan!

### Menu 4 Juan — Sidebar: `Integrasi API` (DEMO LENGKAP SEMUA CONTOH ERROR DATA / JARINGAN DOWN & CARA MENGATASINYA!)
*(Bagian ini WAJIB ditunjukkan lengkap karena bernilai 20% penuh pada rubrik dosen!)*

1. Klik menu **`Integrasi API`** di Sidebar kiri.
2. **Di Tab Pertama (`Antrean & Alur Gate`):**
   * Tunjukkan bahwa di daftar antrean truk sudah ditandai beberapa truk bermasalah (ada label merah anomali seperti **e-DO Kadaluarsa**, **Salah Kontainer**, **Overload Timbangan 39,2 Ton**, **Segel Putus**, dan **Stiker Nomor Kontainer Rusak**).
   * Jika salah satu tombol merah di kotak kanan (**`1. e-DO Expired`** s/d **`6. Gate-Out Ditolak`**) diklik, langsung muncul kotak merah dengan 2 tombol solusi: **`Tolak & Putar Balik (Cetak Berita Acara Penolakan)`** atau **`Atasi Masalah Sesuai SOP & Lanjutkan Operasi`**!
3. **Pindah ke Tab Kedua: `Antrean Error (DLQ)` — Klik & Jelaskan 6 Kasus Kegagalan Jaringan Ini Satu per Satu:**

| Urutan Klik Tombol Uji | Contoh Gagal / Masalah yang Disimulasikan | Apa yang Terjadi di Layar | Bagaimana Sistem / Petugas Mengatasinya |
| :--- | :--- | :--- | :--- |
| **1. Klik `Cegah Kirim Ganda`** | Sinyal Wi-Fi lapangan tersendat sehingga alat mengirim data kontainer yang sama **2 kali berturut-turut**. | Muncul pesan bahwa kiriman ke-2 dikenali sebagai **Duplikat**. | **Otomatis Teratasi Sendiri:** Berkat nomor unik transaksi (`event_id`), kiriman kedua langsung dihentikan sehingga **kontainer tidak terinput 2 kali dan tagihan tidak dobel**! |
| **2. Klik `Payload Palsu (401)`** | Ada oknum/gangguan yang mengubah angka berat timbangan dari `34.850 kg` menjadi `20.000 kg` di tengah jalan. | Ditolak merah (`401`) dan masuk ke tabel bawah berstatus **`QUARANTINED` (Dikarantina)**. | Data palsu **tidak masuk ke database utama** dan tidak membuat antrean truk lain macet. Petugas tinggal klik tombol **`Tolak & BA`** di baris tabel DLQ untuk membuang data palsu tersebut. |
| **3. Klik `Izin Ditolak (403)`** | Alat sensor pintu gerbang mencoba mengirim perintah "Tagihan Lunas" (melampaui wewenangnya). | Ditolak merah (`403`) dan masuk karantina DLQ. | Sistem membatasi hak tiap alat: sensor gerbang hanya boleh lapor truk masuk, urusan uang hanya boleh dari sistem Kasir/Bank. |
| **4. Klik `Truk Tak Terdaftar (422)`** | Truk liar berplat `B 0000 XXX` tiba-tiba masuk tanpa surat pendaftaran awal (*Pre-Advice*). | Ditolak (`422`) dan masuk daftar karantina. | Klik tombol **`SOP`** pada baris error tersebut $\to$ pilih **Putar Balikkan Truk**, atau jika punya surat fisik resmi, daftarkan dulu lewat tombol **`Pre-Gate`** di Tab 1. |
| **5. Klik `Uji Lonjakan (12 Req)`** | Jam sibuk ekstrem: **12 truk masuk serentak dalam 1 detik** melebihi kapasitas normal. | 6 truk diproses langsung, dan **6 sisanya disimpan aman berstatus `BUFFERED`** (0 data hilang!). | **Cara Mengatasinya:** Begitu lalu lintas reda, klik tombol hijau **`Pulihkan & Flush Buffer`** $\to$ ke-6 antrean yang ditampung tadi langsung diproses masuk semuanya tanpa satu pun hilang! |
| **6. Klik `Toggle BCP Failover`** | **Jaringan server pusat sedang mati/down!** | Indikator berubah ke **Mode Darurat BCP Aktif**; setiap kiriman data ditampung aman sebagai **`BUFFERED`**. | **Cara Mengatasinya saat internet nyala kembali:** Klik lagi **`Toggle BCP Failover`** untuk mematikan mode darurat, lalu klik **`Pulihkan & Flush Buffer`** $\to$ dalam kurang dari 10 detik semua data selama jaringan mati langsung masuk ke sistem! |

---

## 🛡️ BAGIAN 6: GILIRAN 4 — NAUFAL (Bea Cukai, Scan Barcode & Analisis Finansial)

### Menu 1 Naufal — Sidebar: `Bea Cukai` (Grup `ERP • Pabean & Tagihan`)
1. Klik menu **`Bea Cukai`** di Sidebar kiri.
2. **Demo Contoh Gagal 1 — Kontainer Kena Jalur Merah & Cara Mengatasinya Sampai Terbit SPPB Hijau:**
   * **Langkah 1 (Menahan Barang Mencurigakan ke Jalur Merah):** Di tab **`1. Monitoring Dokumen & SPPB`**, pilih salah satu baris kontainer, lihat kolom paling kanan **`Aksi Pabean`**, klik **ikon Tanda Larang Merah (🚫 — *Hold / Tahan ke Jalur Merah*)** lalu klik **`Konfirmasi`**! *(Atau buka tab **`2. Gateway Simulasi PIB CEISA 4.0`** $\to$ klik **`Muat Contoh Kasus Risiko Tinggi (Jalur Merah)`** $\to$ klik **`Kirim ke CEISA 4.0 & Analisis Risiko`**).*
   * **Apa Dampak Gagalnya:** Kontainer di layar proyektor 3D langsung berubah **Merah Menyala (HOLD)**, paletnya di Gudang CFS ikut terkunci tidak boleh keluar, dan palang pintu keluar otomatis menolak!
   * **Langkah 2 (Cara Mengatasinya Lewat Pemeriksaan X-Ray):** Klik tab **`3. Behandle & Gantry X-Ray 6 MeV`** $\to$ klik tombol **`Jalankan Pemindaian Gantry X-Ray 6 MeV`** untuk memeriksa isi dalam kontainer $\to$ setelah dinyatakan aman/sesuai, klik **`Setujui LHP & Rilis SPPB`** (atau kembali ke Tab 1 lalu klik **ikon Centang Bulat Hijau ✅** di kolom `Aksi Pabean`)!
   * **Langkah 3 (Bukti Dokumen Resmi):** Klik **ikon Printer Hijau (🖨️)** pada baris kontainer tersebut untuk menampilkan **Surat Resmi SPPB Bea Cukai A4**!
3. **Demo Contoh Gagal 2 — Kawat Segel Elektronik Diputus Paksa di Jalan Tol (`Tampering`):**
   * **Langkah 1:** Klik tab keempat **`4. Smart GPS E-Seal (Transit Priok) JT701`**.
   * **Langkah 2 (Pemicu Masalah):** Klik tombol merah **`Simulasi Putus Kawat (Tampering)`** pada salah satu unit kontainer yang sedang transit dari Tanjung Priok $\to$ status langsung berubah merah darurat karena segel dibuka paksa di jalan!
   * **Langkah 3 (Cara Mengatasinya):** Petugas pengamanan memeriksa fisik kontainer di gerbang, lalu klik **`Buka Kunci`** / **`Reset Status Normal`** setelah diverifikasi aman.

### Menu 2 Naufal — Sidebar: `Scan QR / Box` (Grup `WMS • Gudang & Scan`)
1. Klik menu **`Scan QR / Box`** di Sidebar kiri (atau **`QR Scanner`** jika bahasa Inggris aktif).
2. **Langkah 1 — Tunjukkan Galeri Barcode & QR Dinamis dari Database Live:**
   * Gulir sedikit ke bagian **`Galeri Barcode & QR Dinamis (Live Database MySQL)`** — tunjukkan bahwa sistem tidak hanya memuat 4 sampel statis, melainkan menarik otomatis **ratusan identitas aktif** dari database lapangan: tab **`Palet GS1 SSCC-18`**, **`Kontainer ISO 6346`**, **`CEISA Smart E-Seal`**, **`Truk Gate Pass`**, hingga tab merah **`Uji Kode Palsu / Anomali`**, lengkap dengan kotak pencarian dan tombol **`Sync DB Terbaru`**.
   * **Alur Normal:** Klik **`Uji Dekode Ini →`** pada salah satu kartu **Palet GS1 SSCC-18** atau **Kontainer ISO 6346** $\to$ tunjukkan kotak kanan **`Inspector Hasil Pemindaian`** langsung menampilkan status hijau **`PASSED`**, pemilik barang, berat/volume, serta posisi aktual Rak Gudang CFS atau Blok Lapangan Yard, lalu klik **`Simpan ke Log Pemeriksaan QA`**. *(Setiap kartu juga punya ikon **Unduh PNG** jika ingin diuji lewat tab **`Unggah Gambar / Dokumen`** atau dipindai langsung dari layar HP lewat **`Kamera Langsung`**).*
3. **Langkah 2 — Demo Contoh Gagal (Barcode Palsu / Segel Putus / Anomali) & Cara Mengatasinya:**
   * Klik tab merah **`Uji Kode Palsu / Anomali`** pada galeri $\to$ klik tombol merah **`Uji Deteksi Gagal →`** pada kartu stiker rusak/salah angka cek, kawat segel putus, atau tiket truk anomali *(atau buka tab **`Uji Sampel Instan`** di kiri atas untuk mengetik kode bebas lalu klik **`Simulasikan Kode Palsu/Salah Digit`**)*.
   * **Apa Dampak Gagalnya:** Kotak audit kanan langsung berubah merah **`FAILED`** dan status database mengunci menjadi **`DITOLAK SISTEM QA`** sehingga stiker palsu atau barang salah tidak mungkin masuk ke rak gudang maupun lapangan!
   * **Cara Mengatasinya:** Klik tautan biru **`Koreksi ke ... →`** yang muncul otomatis di kotak merah Inspector (atau klik tombol hijau **`Hitung Check Digit Valid`** di generator atas) untuk memverifikasi kode asli sesuai rumus matematis ISO Modulo-11 / GS1 Modulo-10, atau klik **`Tahan di Pemeriksaan Bea Cukai`** jika kawat E-Seal terbukti putus.
4. **Penutup Naufal (Ringkasan Hitungan Bisnis):** Sampaikan bahwa dengan tertutupnya kebocoran tagihan (**0% Revenue Leakage**) dan turunnya waktu inap kontainer dari **4,2 hari ke 2,1 hari**, investasi sistem IT & otomasi ini balik modal sangat cepat (~8,4 bulan) dengan nilai NPV dan IRR positif.

---

## 💰 BAGIAN 7: GILIRAN 5 — AFRIANSAYAH (Tagihan Otomatis, Pembayaran & Odoo ERP)

### Menu Utama Afriansayah — Sidebar: `Tagihan & Bayar` (Grup `ERP • Pabean & Tagihan`)
1. Klik menu **`Tagihan & Bayar`** di Sidebar kiri.
2. **Langkah 1 (Tunjukkan Tarif Otomatis Tanpa Ketik Manual):** Buka tab **`Kalkulator Tarif`**, ubah jumlah hari inap untuk memperlihatkan hitungan masa bebas sewa (Masa I) dan tarif progresif hari berikutnya.
3. **Langkah 2 (Cara Mengatasi Kontainer yang Tertahan di Pintu Keluar karena Belum Bayar):**
   * Kembali ke tab **`Daftar Faktur & Invoice`**.
   * Tunjukkan baris kontainer yang statusnya masih **`MENUNGGU / PENDING`** — jelaskan bahwa selama status ini belum lunas (walaupun hanya tersisa 1 faktur kecil!), pintu keluar di menu **`Gerbang & Timbang`** akan terus mengunci kontainer tersebut!
   * **Langkah Penyelesaiannya:** Pada kolom paling kanan **`Aksi Pintas`**, klik **ikon Centang Hijau (`✓` — *Konfirmasi Bayar / Set LUNAS*)** lalu klik **`Konfirmasi`** $\to$ status berubah menjadi **`LUNAS`**, lalu klik **ikon Printer Hijau (🖨️)** untuk menampilkan **Faktur Resmi A4**!
4. **Langkah 3 (Koneksi Pihak Ketiga Cloud ERP Odoo & Cara Cek Kalau Koneksi Putus):**
   * Klik tab ketiga **`Integrasi Odoo ERP`**.
   * Klik tombol **`Test Koneksi Ulang (Live Ping)`** untuk membuktikan koneksi *live* ke server akuntansi **Cloud Odoo Enterprise (`conclusion-intermodal-dry-port.odoo.com`)**.
   * Klik tombol **`Sinkronisasi Data Invoice`** untuk mengirim faktur lapangan ke pembukuan akuntansi pusat Odoo! *(Jelaskan juga: kalaupun internet ke Cloud Odoo sedang lambat/gangguan, data faktur di aplikasi lokal Dry Port kita tetap tersimpan utuh di database dan bisa diklik **`Sinkronisasi Data Invoice`** ulang kapan saja tanpa takut tercatat ganda).*
5. **Langkah 4 (Finalisasi End-to-End — Kontainer Resmi Keluar!):**
   * Karena izin **Bea Cukai sudah Hijau** (Naufal) DAN **Tagihan sudah Lunas** (Afriansayah), kembali ke menu **`Gerbang & Timbang`** $\to$ klik **`Trigger Rilis Gate-Out`** $\to$ palang keluar kini berhasil terbuka hijau dan perjalanan kontainer selesai sempurna dari awal hingga akhir!

---

## 🤖 BAGIAN 8: PENUTUP PAMUNGKAS — ZULFIKAR (`AI Agent Otonom` & `Pengaturan`)

### Menu 1 Penutup — Sidebar: `AI Agent Otonom` (Grup `EXEC • Ringkasan`)
1. Klik menu **`AI Agent Otonom`** di Sidebar kiri.
2. **Langkah 1 (Demo Normal — Munculkan Grafik Otomatis di Ruang Chat Bersih):**
   * Jelaskan bahwa halaman ini terhubung ke pihak ketiga **Google AI Studio (Gemini)** dan sengaja dibuat bersih hanya kolom chat—grafik baru muncul sesuai permintaan.
   * Klik tombol cepat **`Grafik bottleneck`** atau **`Okupansi blok Yard`** $\to$ tunjukkan grafik analitik langsung tergambar otomatis di layar chat!
   * Klik tombol **`Riwayat Chat`** di kiri atas untuk memperlihatkan riwayat percakapan sebelumnya tetap tersimpan.
3. **Langkah 2 (Demo Contoh Tertahan / Pengaman Manusia HITL & Anti-Error AI!):**
   * *Contoh Kasus Berisiko:* Bagaimana kalau AI diminta mengambil tindakan bernilai uang besar (di atas Rp 5 Juta) atau tindakan berisiko?
   * **Klik tombol `Uji HITL Billing (≥5Jt)`** di layar!
   * **Apa yang Terjadi:** AI **TIDAK berani langsung mengeksekusi**, melainkan otomatis mengerem dan memunculkan status kuning **Menunggu Persetujuan Manusia (`HITL`)**!
   * **Cara Mengatasinya Step-by-Step:** Manajer mengeklik tombol **`Audit & Tools`** di kanan atas ruang chat $\to$ buka tab **`Antrean HITL`** $\to$ periksa rinciannya, lalu klik tombol **`Setujui`** (untuk menjalankan) atau **`Tolak`** (untuk membatalkan)!
   * Jelaskan juga: *"Selain itu, jika seseorang mencoba menyuruh AI menghapus data, pengaman **Guardrail** otomatis memblokir perintah tersebut; dan jika salah satu server model Google AI sedang sibuk, sistem otomatis berpindah sendiri ke model cadangan (**Auto-Failover**) sehingga chat tidak pernah macet saat operasional."*

### Menu 2 Penutup — Sidebar Pojok Kiri Bawah: `Pengaturan`
1. Klik sekilas menu **`Pengaturan`** di paling bawah Sidebar kiri.
2. Tunjukkan tab **`Fasilitas & SLA`** (tempat mengatur batas berat timbangan & suhu aman), tab **`Gateway API & EDI`** (tempat tombol **`Uji Ping`** seluruh koneksi luar), tab **`Basis Data & Log`** (tombol **`Unduh Backup SQL`** jika terjadi darurat server), serta fitur ganti bahasa **Indonesia / Inggris**.
3. Tutup presentasi dengan salam kompak seluruh 5 anggota tim!


---

## 🚨 BAGIAN 9: Tabel Lengkap Seluruh Data Anomali Lapangan & 2 Pilihan Cara Mengatasinya
*(Bisa dipicu kapan saja baik dari menu Sidebar **`Peta 3D (Live)` $\to$ tombol `Pemicu Event Fisik`** maupun dari menu Sidebar **`Integrasi API` $\to$ tab `Antrean & Alur Gate`**)*

Setiap kali salah satu anomali di bawah ini diklik saat demo, sistem otomatis memunculkan **Peringatan Merah Interlock** dan menyediakan **2 Tombol Cara Mengatasi** (lengkap dengan pencetakan nomor **Berita Acara `BA-CIDP-...`** otomatis):

| No | Tombol Anomali yang Diklik | Contoh Gagalnya di Lapangan (Kenapa Sistem Mengunci?) | Cara Mengatasi Opsi 1: Klik Tombol Merah (`Tolak & Putar Balik`) | Cara Mengatasi Opsi 2: Klik Tombol Hijau (`Atasi Masalah Sesuai SOP`) |
| :-: | :--- | :--- | :--- | :--- |
| **1** | **`1. e-DO Expired`** *(Surat DO Mati & Pajak Belum Lunas)* | Masa berlaku surat *Delivery Order* sudah habis H-2 dan pajak impor belum lunas. Palang pintu masuk otomatis mengunci rapat. | Truk ditolak masuk terminal, diarahkan putar balik lewat jalur darurat, & otomatis terbit **Berita Acara Penolakan Gate**. | Petugas memverifikasi bukti perpanjangan e-DO & bukti bayar pajak di Klinik Dokumen Gate $\to$ kunci palang dibuka & truk lanjut masuk. |
| **2** | **`2. Salah Kontainer (OCR ≠ B/L)`** *(Tertukar di Pabrik)* | Kamera gerbang membaca nomor fisik bodi kontainer berbeda dengan nomor yang tertulis di surat jalan/manifest pelayaran. | Truk ditolak masuk & supir diperintahkan kembali ke gudang pengirim untuk menukar kontainer sesuai booking. | Dilakukan revisi/amandemen manifest atas persetujuan resmi pihak pelayaran $\to$ nomor kontainer disinkronkan & palang dibuka. |
| **3** | **`3. Overload Timbangan VGM (+51%)`** *(Kelebihan Berat 39,25 Ton)* | Di dokumen tertulis 26 Ton, tetapi jembatan timbang 80T mencatat **39,25 Ton** (melanggar batas keselamatan pelayaran $\pm 5\%$). Alat berat `RS-02` otomatis diblokir agar tidak patah/terguling! | Penumpukan ditolak (*Safety Hold*) & truk diputar balik untuk mengurangi isi muatan sebagian. | Diterbitkan **Sertifikat Revisi Berat SOLAS VGM** (+ biaya timbang ulang Rp 150.000 otomatis ditagihkan) $\to$ blokir `RS-02` dibuka & kontainer diangkat. |
| **4** | **`4. Segel Putus & Cacat Fisik`** *(Segel Rusak & Bodi Penyok)* | Petugas & kamera mendeteksi segel pelayaran sudah putus (`TAMPERED-BROKEN`) serta dinding kanan kontainer penyok. Jika langsung diterima, Dry Port bisa disalahkan ganti rugi! | Menolak serah-terima kontainer rusak agar tanggung jawab klaim tidak pindah ke pihak Dry Port. | Menerbitkan **Laporan Kerusakan (EIR Damage Report)** yang ditandatangani supir, memasang segel baru resmi (`RESEAL-CIDP`), & mengarahkan ke **Blok E Karantina**. |
| **5** | **`5. BC 2.3 Tidak Cocok (Jalur Merah)`** *(Data Pabean Selisih)* | Jumlah kemasan/kode barang di daftar muatan tidak cocok dengan sistem Bea Cukai CEISA 4.0 sehingga otomatis dikunci ke **Jalur Merah**. | Membekukan pengeluaran barang (*Red-Line Lock*) & menolak permohonan keluar gerbang. | Melaksanakan pemeriksaan fisik X-Ray & Forklift `FL-02` di **Blok E Behandle**, menerbitkan nota pembetulan BC 2.3, lalu merilis izin **SPPB Hijau**. |
| **6** | **`6. Gate-Out Ditolak (Belum Lunas)`** *(Mau Keluar Sebelum Bayar)* | Truk maju ke pintu keluar (`OUT-01..04`) padahal masih ada tagihan berstatus `PENDING` atau izin SPPB belum terbit. | Menolak buka palang keluar & menahan truk di kantong parkir tunggu (*Buffer Outbound*). | Melunasi seluruh faktur di menu **`Tagihan & Bayar`** & merilis SPPB di menu **`Bea Cukai`** $\to$ kunci ganda terbuka & truk resmi keluar! |
| **7** | **Data Antrean #18: Stiker Nomor Kontainer Terkelupas** *(di tabel `Integrasi API`)* | Stiker angka terakhir pada bodi kontainer mengelupas karena cuaca sehingga kamera OCR gagal memvalidasi angka cek (*Check Digit ISO 6346*). | Menolak masuk otomatis & meminta ekspedisi memperbaiki marka nomor kontainer. | Petugas mengecek plat besi asli (*CSC Plate*) di pintu kontainer, mengoreksi angka cek di kalkulator **`Gerbang & Timbang`**, lalu membuka palang. |
