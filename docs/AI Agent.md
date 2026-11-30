MINGGU 9 • E-LOGISTICS & ARSITEKTUR INTEGRASI DATA

## AI Agent & Orkestrasi Rantai Pasok Otonom

Transformasi sistem logistik dari asisten pasif menjadi eksekutor mandiri lintas ERP, WMS, dan TMS.


## Dari Sistem Pencatat ke Orkestrator Otonom

Gudang Digital Otomatis

## Era Pencatatan Pasif

Sistem lama hanya menyimpan histori transaksi dan menunggu perintah manusia.

## Era Orkestrasi Otonom

AI memantau sinyal lapangan secara langsung dan mengeksekusi tindakan lintas aplikasi.


## Dari Chatbot ke Autonomous Agent

## Chatbot Konvensional

Sifat Reaktif: Menjawab pertanyaan saat diminta pengguna.

Batas Akses: Terisolasi pada satu antarmuka percakapan.

Eksekusi: Manusia tetap mengetik perintah di sistem.

## Autonomous AI Agent

Sifat Proaktif: Mendeteksi anomali tanpa menunggu instruksi.

Lintas Aplikasi: Menjalankan alur kerja ERP, WMS, dan TMS.

Eksekusi: Mengambil keputusan mandiri sesuai batas

aturan.


## Prinsip Kerja Agentic AI dalam Logistik

1

2

3

4

## Persepsi (Sensing)

Menangkap sinyal real- time dari sensor IoT, cuaca, dan stok.

## Penalaran (Planning)

Memecah tujuan bisnis menjadi urutan langkah solusi.

## Aksi Alat (Tool Use)

Memanggil API untuk mengubah data di ERP, WMS, dan TMS.

## Memori & Evaluasi

Menyimpan hasil tindakan untuk menyempurnakan keputusan.


## Eksekusi Alur Kerja Lintas Aplikasi

1

2

3

## ERP (Pesanan)

Validasi stok dan penyesuaian alokasi pesanan.

## WMS (Gudang)

Prioritas ulang tugas picking dan pengemasan.

## TMS (Armada)

Penjadwalan ulang truk dan pembaruan rute.


STUDI KASUS OPERASIONAL

# Aplikasi Nyata: Mitigasi Gangguan Cuaca Buruk


## Respons Otomatis Saat Terjadi Cuaca Buruk

## 1. Deteksi Dini Risiko

AI membaca sinyal badai pada jalur distribusi utama.

## 2. Kalkulasi Ulang Rute

TMS mengalihkan armada menuju koridor jalan alternatif aman.

## 3. Realokasi Stok Gudang

ERP memindahkan pemenuhan pesanan ke gudang terdekat tujuan.


## Lonjakan Permintaan & Pengisian Stok Otomatis

## Deteksi Tren Penjualan

AI membaca lonjakan pesanan produk viral secara instan.

## Penerbitan PO Otomatis

ERP menerbitkan pesanan ke pemasok sebelum stok habis.

## Penyiapan Slot Gudang

WMS menyiapkan area penerimaan barang masuk lebih awal.


## Orkestrasi Otomatis Penanganan Retur Barang

- Validasi Keluhan Otomatis AI memverifikasi foto kerusakan barang dari aplikasi pelanggan.

- Penjadwalan Kurir Penjemputan TMS menugaskan armada terdekat untuk mengambil paket retur.

- Pembaruan Stok & Penggantian WMS mengalokasikan zona inspeksi dan ERP mengirim barang pengganti.


## Pengalihan Vendor 3PL saat Kapasitas Penuh

1

2

3

## Deteksi Antrean SLA

AI mendeteksi keterlambatan pickup pada vendor utama.

## Lelang Tarif Instan

TMS membandingkan tarif dan kuota mitra 3PL cadangan.

## Cetak Resi Otomatis

WMS mencetak ulang label pengiriman vendor baru.


## Penyelamatan Muatan Rantai Dingin (Vaksin & Pangan)

Tindakan Orkestrasi AI

## Sinyal Anomali Sensor

Deteksi Suhu: Sensor IoT kontainer mendeteksi kenaikan suhu 2°C.

Prediksi Kerusakan: AI menghitung sisa waktu ketahanan produk.

Risiko Bisnis: Muatan bernilai tinggi terancam rusak total.

Pengalihan Rute: TMS mengarahkan truk ke cold storage terdekat.

Reservasi Dermaga: WMS gudang tujuan menyiapkan pintu bongkar.

Pengiriman Pengganti: ERP menjadwalkan ulang pengiriman baru.


## Tiga Kemampuan Inti Orkestrasi Otonom

## Sense (Pemantauan)

Menyerap data cuaca dan lalu lintas seketika.

## Decide (Evaluasi)

Menghitung dampak biaya dan tenggat pengiriman.

## Act (Eksekusi)

Memperbarui instruksi API tanpa input ulang.


## Eliminasi Latensi Keputusan Operasional

# Jam → Detik

Waktu respons terhadap kendala rantai pasok menyusut drastis tanpa rapat

koordinasi manual.


DAMPAK BISNIS AI AGENT • 02

## Efisiensi Tenaga Kerja & Beban Admin

-70%

85%+

Waktu pemantauan dashboard rutin

Anomali rutin selesai otomatis

Pengetikan ulang data lintas sistem


PERGESERAN PERAN TIM OPERASIONAL

## Dari Operator Input ke Pengawas Strategis

| Aktivitas Operasional | Sebelum AI Agent | Sesudah AI Agent |
| --- | --- | --- |
| Pemantauan Status | Cek manual layar dashboard | Notifikasi pengecualian otomatis |
| Penanganan Keterlambatan | Telepon vendor dan ubah jadwal manual | Rute baru terhitung otomatis |
| Alokasi Stok Darurat | Input ulang pesanan di ERP | Transfer stok antar-gudang instan |
| Fokus Utama Staf | Administrasi dan pemadaman krisis | Evaluasi SLA dan optimasi mitra |


## Prinsip Human-in-the-Loop (HITL)

## Batas Otoritas Keputusan (Guardrails)

AI mengeksekusi perubahan rutin di bawah batas biaya tertentu.

## Eskalasi Keputusan Kritis

Perubahan kontrak bernilai besar tetap memerlukan persetujuan manajer.

## Jejak Audit Transparan (Audit Trail)

Setiap keputusan otonom tercatat lengkap untuk evaluasi kepatuhan.


## INTISARI PERTEMUAN

## Rangkuman Minggu ke-9

Orkestrasi Mandiri: AI Agent bertindak melampaui chatbot dengan mengeksekusi alur lintas ERP, WMS, dan TMS.

Respons Adaptif: Mitigasi gangguan cuaca dan realokasi inventori terjadi secara otomatis dalam hitungan detik.

Efisiensi Operasional: Beban pemantauan manual berkurang signifikan sementara metrik OTIF tetap terjaga.

Tata Kelola Aman: Penerapan guardrails dan audit trail menjaga akuntabilitas setiap tindakan otonom.


DISKUSI & STUDI KASUS KELAS

## Tanya Jawab & Refleksi Operasional

Bagaimana batas otoritas ideal yang perlu ditetapkan manajer logistik saat

menyerahkan keputusan rute dan stok kepada AI Agent?


## Image Sources

https://congnghiepviet.com.vn/uploads/noidung/images/3d-logistics-center.jpg

Source: congnghiepviet.com.vn

https://cdn.prod.website-files.com/6352f49d6e708a64f34c35f7/63a0ca080bea3318388e1771_Truck%20Route%20Planning.jpg

Source: atob.com
