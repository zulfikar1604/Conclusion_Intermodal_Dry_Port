# PANDUAN KHUSUS SIMULASI ERROR, KEAMANAN API & GANGGUAN JARINGAN (BCP)
## Conclusion Intermodal Dry Port (CIDP) — Langkah Uji Step-by-Step, Efek Simulasi & Cara Mengatasi Sampai Selesai

- **Pembaruan Terakhir:** 8 Desember 2026 (Terverifikasi 100% terhadap Kode Backend, Banner Global & Tes Otomatis)
- **Fokus Dokumen:** Panduan lengkap langkah-demi-langkah (step-by-step) dari awal uji hingga pemulihan tuntas untuk semua skenario error operasional, serangan keamanan API, interlock lapangan, dan simulasi gangguan jaringan (`Server Lag`, `Server Offline` BCP `RPO=0`, dan `Surge`), lengkap dengan isolasi keamanan agar kontainer live demo utama tidak terganggu.

---

## 1. Pusat Kendali & Perlindungan Isolasi Simulasi

### 1.1 Lokasi Panel Simulasi
- **Menu:** **Pre-Advice & Booking** -> tab `2. Proteksi Jaringan & Error (DLQ)`
- **3 Blok Utama di Panel `Uji Simulasi Error, Keamanan & Gangguan Jaringan`:**
  1. `1. Mode Jaringan & Edge Buffer BCP`: tombol `Normal Online`, `Simulasi Lag`, `Server Offline`, dan `Pulihkan Koneksi & Replay Buffer (RPO=0)`.
  2. `2. Injeksi Error Jaringan & Keamanan API`: 6 tombol uji (`Truk Ilegal (DLQ)`, `Tamper HMAC (401)`, `Scope Salah (403)`, `Surge 12 Req`, `Timeout 504 CEISA`, `Paket Ganda`).
  3. `3. Uji Interlock Anomali & SOP BA`: dropdown 6 anomali lapangan + tombol `Picu Simulasi Anomali & Lihat SOP`.
- **Panel Hasil & Tindak Lanjut:** `Lihat Log JSON Respons Pengujian Terbaru (Teknis)` dan tabel `Antrean Error (DLQ) & Edge Buffer`.

### 1.2 Jaminan Isolasi Terhadap Simulasi Demo Utama
Sistem telah dilengkapi pengamanan agar pengujian error dan jaringan tidak membuat kontainer live Anda macet tanpa sengaja:
1. **Aset Sandbox Terisolasi (`SIMU990...`):** Skenario `Timeout 504 CEISA`, `Paket Ganda`, `Tamper HMAC (401)`, dan `Scope Salah (403)` memakai identitas sandbox (`SIMU990504...`, `SIMU990409...`, `SIMU990401...`, `SIMU990403...`) serta dikecualikan dari `cidp_get_unresolved_container_errors()`, sehingga **kontainer `in_yard` demo utama Anda tetap bebas dioperasikan** di Alat Berat, Kereta, maupun Gate-Out.
2. **Pemulihan Alat Otomatis Pasca `Surge 12 Req`:** Setelah gelombang 12 request selesai (maupun setelah flush buffer), Reach Stacker `RS-01` dan `RS-02` yang tidak memegang kontainer dikembalikan otomatis ke status `idle` (`standby`).
3. **Banner Jaringan Global Lintas Halaman (`components/network_sim_banner.php`):** Saat mode `Server Offline` atau `Simulasi Lag` menyala (atau masih ada antrean `BUFFERED`), pita peringatan muncul di bagian atas **seluruh halaman** lengkap dengan tombol 1-klik `Pulihkan Normal Online`. Ketika mode kembali `ONLINE` dan buffer kosong, banner langsung hilang otomatis.
4. **Notifikasi Toast Buffer (`assets/js/action-guard.js`):** Jika operator menjalankan transaksi di halaman lain (seperti **Billing** `Bayar Lunas` atau **Bea Cukai** `Rilis D/O`) saat mode `Server Offline` aktif, sistem menampilkan toast peringatan kuning (`Mode Offline — Masuk Edge Buffer (RPO=0)`) agar tidak disalahpahami sebagai transaksi selesai permanen sebelum di-replay.
5. **Rollback Bersih Gate-Out Interlock:** Jika pengujian `GATE_OUT_INTERLOCK_BLOCK` meminjam 1 box `in_yard` yang sebelumnya `SPPB_CLEARED`, kedua tombol penutup (`Tolak & BA` maupun `SOP Atasi`) mengembalikan status pabeannya dengan bersih.

---

## 2. Panduan Step-by-Step: Simulasi Gangguan Jaringan (Lag, Offline & Pemulihan RPO=0)

### Skenario A — Simulasi `Server Offline` (BCP Edge Buffer `RPO=0`) Sampai Selesai
**Kondisi awal:** Koneksi berstatus `PRIMARY ONLINE` (`Normal Online`).
**Efek saat diaktifkan:** Seluruh transaksi ketergantungan sistem eksternal (Pre-Advice, CEISA/D/O, Pembayaran Billing, dan Telemetri IoT) tidak gagal/hilang, melainkan ditampung ke `integration_dlq` status `BUFFERED`.

**Langkah demi langkah sampai selesai:**
1. Buka menu **Pre-Advice & Booking** -> klik tab `2. Proteksi Jaringan & Error (DLQ)`.
2. Pada blok `1. Mode Jaringan & Edge Buffer BCP`, klik tombol merah `Server Offline`.
   - **Hasil yang tampak:** Badge BCP berubah menjadi `BCP EDGE BUFFER`, badge atas menjadi `BERMASALAH`, dan di bagian paling atas halaman muncul **Banner Merah Global**: `MODE SIMULASI SERVER OFFLINE (BCP EDGE BUFFER AKTIF)`.
3. Pindah ke menu operasional lain untuk membuktikan sistem tetap tangguh (misal buka **Billing & Tarif** dan klik `Bayar Lunas` pada 1 faktur, ATAU buka **Bea Cukai & D/O** dan klik `Rilis D/O`, ATAU daftarkan 1 Pre-Advice di Tab 1 **Pre-Advice & Booking**).
   - **Hasil yang tampak:** Aplikasi memunculkan toast kuning **`Mode Offline — Masuk Edge Buffer (RPO=0)`** dan angka antrean di Banner Merah Global bertambah (`1 antrean`, dst.). Data transaksi aman di Edge Buffer (`0% Data Loss`).
   - *(Opsional Jalur Darurat Manual)*: Jika butuh pencatatan dokumen fisik langsung di tengah kondisi offline, gunakan form `Mode Darurat Manual` (`manual_override_with_audit`), pastikan nomor kontainer benar-benar terdaftar di terminal, isi no. dokumen, nama petugas, dan alasan audit minimal 5 karakter (`MANUAL_FALLBACK_AUDIT`).
4. **Cara Mengatasi Sampai Selesai (Pemulihan `RPO=0`):**
   - Dari halaman mana pun Anda berada, klik tombol **`Pulihkan Normal Online & Replay`** langsung pada **Banner Merah Global** di atas layar — ATAU kembali ke Tab 2 DLQ dan klik tombol hitam **`Pulihkan Koneksi & Replay Buffer (RPO=0)`**.
5. **Verifikasi Hasil Akhir:**
   - Banner global menghilang otomatis.
   - Status BCP kembali ke `PRIMARY ONLINE`, mode jaringan kembali `Normal Online`.
   - Seluruh transaksi `BUFFERED` selesai diputar ulang secara FIFO (`RESOLVED`), metrik pelaporan mencatat **`RPO = 0`**, dan status faktur/D/O/Pre-Advice yang tadi ditampung kini otomatis terproses di database.

---

### Skenario B — Simulasi `Simulasi Lag` (Latensi Tinggi 1.500 ms) Sampai Selesai
**Efek saat diaktifkan:** Setiap aksi API ke `api/dryport_action.php` (kecuali kontrol mode jaringan & flush buffer) mengalami jeda nyata **`1.500 ms` (1,5 detik)** untuk meniru keterlambatan server pihak ketiga, lalu otomatis menyelesaikan proses (`auto-retry`).

**Langkah demi langkah sampai selesai:**
1. Di **Pre-Advice & Booking** Tab 2, klik tombol kuning `Simulasi Lag`.
   - **Hasil yang tampak:** Muncul **Banner Kuning Global** di atas layar (`MODE SIMULASI SERVER LAG (+1.500ms LATENSI EKSTERNAL AKTIF)`).
2. Coba jalankan 1 transaksi normal di menu mana pun (misalnya klik `Analisis Risiko` di **Bea Cukai & D/O** atau buka **Yard** / **Gate**).
   - **Hasil yang tampak:** Tombol berputar ~1,5 detik lebih lama lalu tetap sukses dengan keterangan `[SIMULASI SERVER LAG 1.500ms: Sempat melambat, otomatis retry & berhasil]`.
3. **Cara Mengatasi Sampai Selesai:**
   - Klik tombol **`Pulihkan Normal Online`** pada Banner Kuning Global di atas layar — ATAU klik `Normal Online` pada Tab 2 DLQ.
4. **Verifikasi Hasil Akhir:** Banner kuning hilang dan waktu respons aksi kembali normal (~24 ms simulasi lokal).

---

## 3. Panduan Step-by-Step: Injeksi Error Jaringan & Keamanan API (6 Skenario)

Tabel rinci setiap tombol pada blok `2. Injeksi Error Jaringan & Keamanan API`:

| Skenario Uji | Apa yang Terjadi di Sistem Saat Diklik | Efek ke Simulasi Lain | Cara Mengatasi Sampai Selesai |
|---|---|---|---|
| **1. `Truk Ilegal (DLQ)`** | Mengirim `TRUCK_GATE_ARRIVAL` plat fiktif `B 0000 XXX`. Ditolak `UNREGISTERED_TRUCK_REJECT` (`BARRIER_GATE_LOCKED_RED`, HTTP `422`), masuk tabel DLQ status `QUARANTINED`. | Aman; tidak mengganggu antrean Pre-Advice lain atau kontainer yard. | Di tabel `Antrean Error (DLQ)`, klik `Tolak & BA` (menerbitkan `BA-TOLAK/CIDP/...`) atau klik `SOP Atasi` untuk menutup entri DLQ. |
| **2. `Tamper HMAC (401)`** | Tanda tangan `HMAC-SHA256` dihitung untuk berat `34.850 kg` lalu payload dimanipulasi ke `20.000 kg` (simulasi MITM) memakai aset sandbox `SIMU990401...`. Ditolak HTTP `401 Unauthorized` (`hmac_signature_mismatch`). | **Terisolasi penuh.** Kontainer `in_yard` live Anda tidak ikut terblokir. | Buka `Lihat Log JSON` untuk menunjukkan HTTP `401`, lalu di tabel DLQ klik `SOP Atasi` (audit IT) atau `Tolak & BA` hingga status menjadi `RESOLVED` / `DISCARDED`. |
| **3. `Scope Salah (403)`** | Token perangkat timbangan Gate (`cidp-edge-gate-01`) dipakai menembak event `PAYMENT_SETTLED` memakai aset sandbox `SIMU990403...`. Ditolak HTTP `403 Forbidden` (`insufficient_scope`). | **Terisolasi penuh.** Tidak ada tagihan asli yang lunas palsu & box live aman. | Di tabel DLQ klik `SOP Atasi` atau `Tolak & BA` untuk menutup catatan pelanggaran kredensial. |
| **4. `Surge 12 Req`** | Menembak **12 request** `EQUIPMENT_MOVE` beruntun terhadap batas **6 req / 5 detik**. 6 paket diproses ke MySQL, 6 paket berlebih dialihkan `SURGE_BACKPRESSURE` (HTTP `202`) ke status `BUFFERED` (`0` hilang). | `RS-01` & `RS-02` otomatis dikembalikan ke `idle`; muncul banner jumlah buffer di atas layar. | Klik `Pulihkan Koneksi & Replay Buffer (RPO=0)` (atau `Coba Ulang Semua Gagal`) hingga 6 antrean `BUFFERED` kembali bersih (`0` tersisa). |
| **5. `Timeout 504 CEISA`** | Menyimulasikan **HTTP 504 Gateway Timeout** setelah 3.000 ms pada aset sandbox `SIMU990504...` (`GATEWAY_TIMEOUT_504`), tercatat di DLQ `QUARANTINED`. | **Terisolasi penuh.** Kontainer live Anda bebas digunakan di Yard, Kereta, dan Gate. | Klik `SOP Atasi` atau `Tolak & BA` pada baris `CEISA_HOST_TIMEOUT` di tabel DLQ hingga antrean bersih. |
| **6. `Paket Ganda`** | Menyimulasikan pencegatan webhook kembar pada aset sandbox `SIMU990409...` (`IDEMPOTENT_BLOCKED`); pada jalur live `ingest_event.php`, tabel `processed_events` (`event_id`) memblokir eksekusi ulang (`duplicate: true`). | **Terisolasi penuh.** Anti-double-billing tetap menjaga integritas faktur & box live. | Klik `SOP Atasi` atau `Tolak & BA` pada baris `DUPLICATE_WEBHOOK` di tabel DLQ untuk menutup log audit. |

---

## 4. Panduan Step-by-Step: 6 Skenario Interlock Anomali Operasional & SOP

Pada blok `3. Uji Interlock Anomali & SOP BA`, pilih salah satu opsi di dropdown lalu klik `Picu Simulasi Anomali & Lihat SOP`:

**Catatan Persiapan Khusus:**
- 5 skenario pertama (`doc_expired`, `vgm_overweight`, `seal_tampered`, `customs_mismatch`, `ocr_checkdigit`) otomatis memakai baris Pre-Advice kategori anomali/tersedia.
- Khusus **`gate_out_unpaid` (`GATE_OUT_INTERLOCK_BLOCK`)**, pastikan minimal ada **1 kontainer berstatus `in_yard`** (jika yard masih kosong 0 box setelah reset, Gate-In dan Lift-Off 1 kontainer terlebih dahulu).

### Daftar Efek & Cara Mengatasi Tiap Skenario Sampai Selesai

| Kode Anomali | Apa yang Terjadi di Sistem & Efeknya | Cara Tepat Mengatasi Sampai Selesai (`SOP Atasi` vs `Tolak & BA`) |
|---|---|---|
| **1. `DOC_DO_EXPIRED`** (e-DO Kadaluarsa) | Menahan truk di `GATE_IN` (`BARRIER_GATE_LOCKED_RED`), status Pre-Advice menjadi `HOLD_ANOMALY`, muncul banner merah di Tab 2 & **Peta 3D (Live)**. | Klik **`Tolak & BA`** jika ingin membatalkan & putar balik truk (kembali `expected`), ATAU klik **`SOP Atasi`** untuk menerbitkan e-DO perpanjangan (`DO-EXT-...`) & langsung memproses Gate-In masuk. |
| **2. `VGM_OVERWEIGHT`** (Timbangan 80T Overload) | Truk berhasil Gate-In lalu diblokir di Timbangan 80T (`39.250 kg` vs deklarasi `26.000 kg`, deviasi `+51,0%`), mengunci `RS-02` (`WEIGHBRIDGE_HOLD_RS02_LOCKED`). | Klik **`Tolak & BA`** untuk memutar balik truk & mereset posisinya ke `expected`/`OUTSIDE`, ATAU klik **`SOP Atasi`** untuk menerbitkan amandemen SOLAS VGM + tagihan timbang ulang Rp 150.000 & membuka kunci `RS-02`. |
| **3. `SEAL_TAMPERED`** (Segel Pelayaran Putus) | Deteksi segel `TAMPERED-BROKEN` menahan truk di `GATE_IN` agar terminal tidak menanggung klaim kerusakan. | Klik **`Tolak & BA`** untuk menolak masuk, ATAU klik **`SOP Atasi`** untuk memasang segel pengganti `RESEAL-CIDP-...`, mengarahkan target ke `Blok E`, & membuka palang Gate-In. |
| **4. `CUSTOMS_DOC_MISMATCH`** (BC 2.3 Tak Sinkron CEISA) | Memasukkan kontainer sampel hingga `Blok E` berstatus `RED_LANE_CHECK` (`CUSTOMS_RED_LINE_LOCKED`). | **Sangat disarankan pilih `SOP Atasi`**: sistem otomatis menjalankan `PHYSICAL_BEHANDLE` (`CLEAR`) dan merilis `SPPB-REV-...` sehingga kontainer kembali hijau (`SPPB_CLEARED`). *(Jika Anda memilih `Tolak & BA`, kontainer tetap dibekukan di karantina `Blok E` sebagai tahanan Jalur Merah sampai diperiksa lewat menu **Bea Cukai & D/O**)*. |
| **5. `OCR_CHECKDIGIT_ERROR`** (Check Digit ISO Salah) | Kamera Gate membaca `TGHU9186669` yang gagal validasi Modulo-11 ISO 6346 dan mengunci palang (`BARRIER_GATE_LOCKED_RED`). | Klik **`Tolak & BA`** untuk putar balik, ATAU klik **`SOP Atasi`** untuk menyamakan `actual_container_ocr` dengan `container_number` resmi & melanjutkan Gate-In. |
| **6. `GATE_OUT_INTERLOCK_BLOCK`** (Tagihan / SPPB Kurang) | Mencoba `TRUCK_GATE_OUT` pada kontainer `in_yard` yang belum lunas / belum `SPPB_CLEARED` -> palang keluar dikunci (`GATE_OUT_BARRIER_LOCKED_RED`). | Jika hanya ingin menguji interlock lalu mengembalikan kontainer ke posisi yard semula, klik **`Tolak & BA`** (sistem otomatis mengembalikan `customs_status` asalnya). Jika ingin menuntaskan hingga box keluar terminal, klik **`SOP Atasi`** (`PAYMENT_SETTLED` -> `SPPB_CLEARED` -> `TRUCK_GATE_OUT`). |

- **Langkah Penutup Wajib:** Setelah keputusan diambil, cetak atau tutup kartu slip Berita Acara (`Cetak Slip BA (A4)` / `Cetak BA`), lalu cek tabel DLQ agar kolom `Antrean Error` kembali bersih.

---

## 5. Panduan Step-by-Step: Uji Error & Interlock Operasional Harian (Di Halaman Lain)

### 5.1 Uji Scan Gate-In Ganda (`409 ALREADY_SCANNED`)
1. Masuk ke menu **Gate & EIR Digital** -> mode `Gate-In (Masuk)`.
2. Pindai masuk 1 tiket `PG-...` yang berstatus terjadwal (klik `Scan Masuk`).
3. Coba pindai ulang **tiket `PG-...` yang persis sama** -> **Efek:** sistem memblokir dengan **HTTP `409` (`ALREADY_SCANNED`)** karena kolom `gate_scan_locked` terkunci atomik selama siklus berjalan.
4. **Cara Mengatasi:** Tidak ada error yang merusak data; lanjutkan proses kontainer pertama lewat **Alat & Work Order** (`Lift-Off`) -> clearing -> Gate-Out hingga siklus selesai.

### 5.2 Uji Kunci Gate-Out (`BILLING_UNPAID`, Belum `Setujui Keluar`, & `SPPB`)
1. Pada **Gate & EIR Digital**, coba klik `Rilis Out` / `Scan Out` pada kontainer/truk yang faktur billing-nya masih `PENDING` atau belum ditekan tombol `Setujui Keluar`.
2. **Efek:** Backend menolak keras (`DITOLAK GATE-OUT (HARD INTERLOCK)`) dan menyertakan rincian hal yang kurang.
3. **Cara Mengatasi Berurutan Sampai Keluar:**
   - Buka **Bea Cukai & D/O** -> pastikan `SPPB_CLEARED` dan `D/O Released`.
   - Buka **Billing & Tarif** -> klik `Bayar Lunas` (melepas `BILLING_UNPAID`).
   - Buka **Alat & Work Order** -> jalankan `Lift-On` ke truk penjemput (bila muatan Yard) atau di **Gudang CFS (LCL)** klik `Selesai -> Gate-Out`.
   - Buka **Gate & EIR Digital** -> klik **`Setujui Keluar`** -> klik **`Rilis Out`** / **`Scan Out`**.

### 5.3 Uji Interlock Pendingin Reefer 380V (`ALARM` / `Un-Plug`)
1. Jika sebuah kontainer Reefer memiliki telemetri `ALARM` / `OVERHEAT` / `CRITICAL`, percobaan `Lift-On`, muat kereta, atau Gate-Out akan ditolak otomatis oleh `cidp_get_unresolved_container_errors()`.
2. Pada pengecekan yang mensyaratkan lepas steker (`require_reefer_unplugged = true`, seperti Gate-Out & muat gerbong), steker 380V yang masih aktif (`PLUGGED`/`NORMAL`) juga memicu peringatan wajib `Un-Plug`.
3. **Cara Mengatasi:** Buka menu **Pendingin (Reefer)** -> klik **`Lepas Steker & Terbitkan Nota`** (memutus 380V, menutup alarm/tagihan kWh, dan membuka blokir K3) -> baru lanjutkan `Lift-On` / muat KA / Gate-Out.

### 5.4 Uji Gagal Scan Kamera (`Scan QR / Box`) & Pembatasan Peran RBAC (`403`)
1. **Scanner Gagal:** Buka menu **Scan QR / Box** -> klik filter **`Anomali Pre-Advice DB`** -> klik **`Uji Deteksi Gagal ->`** -> sistem menampilkan error validasi ISO/Segel/Hold pada Inspector -> klik **`Koreksi ke ... ->`** untuk mengoreksi check digit yang valid.
2. **Uji RBAC (`403 RBAC_FORBIDDEN`):** Klik profil pengguna di pojok kanan atas (`Mode Simulasi Hak Akses`) -> pilih **`Supir Armada`** atau **`Klien Shipper`** -> buka Tab 2 DLQ atau coba ubah mode jaringan -> backend menolak **HTTP `403` (`RBAC_FORBIDDEN`)**.
3. **Cara Mengatasi:** Klik kembali profil pengguna di pojok kanan atas -> pilih **`Lead System Architect`** untuk mengembalikan hak akses penuh.

### 5.5 Uji Kendali & Alarm Smart GPS E-Seal (JT701 — Pengawas Koridor PLP Bea Cukai)
**Fungsi Nyata di Lapangan:** `Smart GPS E-Seal (JT701)` adalah gembok segel elektronik berbasis GPS pada pintu kontainer pabean selama pengangkutan antar-kawasan berikat/pelabuhan (PLP Tanjung Priok <-> CIDP). Kegunaannya adalah mencegah pembongkaran atau penukaran barang secara ilegal di jalan dan memastikan pintu hanya boleh dibuka (`UNLOCKED`) setelah izin keluar Bea Cukai (`SPPB`/`NPE`) terbit.

**Langkah Uji & Efek Nyata ke Sistem Sampai Selesai:**
1. Buka menu **Bea Cukai & D/O** -> gulir ke bagian `3. Smart GPS E-Seal (JT701)`.
2. **Uji Interlock Sebelum SPPB (`ESEAL_SPPB_REQUIRED`):**
   - Pada baris kontainer bertanda `Belum SPPB` dan `LOCKED_GPS`, klik `Buka Segel` -> **Efek:** sistem menolak keras (HTTP `422`) dengan pesan bahwa E-Seal tidak boleh dibuka sebelum dokumen `SPPB/NPE` terbit.
3. **Uji Alarm Kawat Putus (`TAMPER_ALARM` -> Jalur Merah Otomatis):**
   - Klik tombol `Uji Kawat Putus` pada baris `LOCKED_GPS` -> **Efek ke Seluruh Sistem:**
     - Kolom `seal_number` di database berubah ke prefix `TAMPER-...`, status pabean langsung dikunci ke **`RED_LANE_CHECK` (Jalur Merah / Blok E)**, dan Gate-Out diblokir.
     - Lencana menu **Bea Cukai & D/O** di sidebar menyala merah (`1 Seal`), lonceng notifikasi atas berbunyi (`Alarm E-Seal Putus Kawat`), dan status baris berubah ke `TAMPER_ALARM`.
4. **Cara Mengatasi Alarm Kawat Putus Sampai Selesai:**
   - Klik **`Pasang Segel Ulang`** (`RESET_RESEAL`) pada baris `TAMPER_ALARM` -> sistem mencatat BAP penggantian segel `ESEAL_OK`, mencabut prefix `TAMPER-`, menghilangkan alarm merah di sidebar & header, dan memulihkan status menjadi `LOCKED_GPS` (siap proses CEISA/SPPB).
5. **Uji Pembukaan Sah Pasca-SPPB & Cetak BAP A4:**
   - Pastikan kontainer sudah `SPPB OK` (misal lewat `Analisis Risiko Semua (CEISA)`), lalu klik **`Buka Segel`** -> status berubah dan tersimpan permanen di database menjadi **`UNLOCKED`** (dapat dikunci ulang kapan saja lewat **`Kunci GPS`**, dan dicetak status terkininya lewat **`BAP` / `Cetak BAP E-Seal (A4)`**).

---

## 6. Checklist "Kembali Bersih Total" Sebelum Demo Utama Dimulai

Pastikan 5 indikator berikut semuanya terpenuhi setelah Anda selesai melakukan pengujian error dan jaringan:
1. **Banner Global Atas:** **Tidak muncul** banner merah (`SERVER OFFLINE`) maupun banner kuning (`SERVER LAG`) di atas dashboard/halaman modul.
2. **Antrean Buffer / DLQ:** Pada Tab 2 **Pre-Advice & Booking**, jumlah `BUFFERED` = **`0`** dan `QUARANTINED` = **`0`** (semua sudah diselesaikan via `Pulihkan Koneksi & Replay Buffer (RPO=0)` / `SOP Atasi` / `Tolak & BA`).
3. **Alarm E-Seal Bea Cukai:** Tidak ada baris `TAMPER_ALARM` tersisa di `3. Smart GPS E-Seal (JT701)` (sudah diselesaikan via `Pasang Segel Ulang`).
4. **Alat Berat (`Alat & Work Order`):** Tidak ada alat uji (`RS-01`/`RS-02`) yang tersangkut berstatus operasi palsu.
5. **Hak Akses Aktif:** Profil di kanan atas berstatus **`Lead System Architect`**.
