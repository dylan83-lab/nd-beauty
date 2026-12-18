# ND Japanese Head Spa — ndbeauty.id

Landing page (`index.html`) + **aplikasi bisnis** di `app/` (PHP 8.1+ & MySQL, cocok untuk cPanel/phpMyAdmin/cron):
reservasi pelanggan, antrean, kasir, terapis, absensi lokasi (radius 100 m), stok, membership, kas/keuangan, dashboard & laporan.

Zona waktu **Asia/Jakarta (WIB)**, mata uang **Rupiah**, bahasa Indonesia.

## Memasang di server (cPanel)
1. **Select PHP Version**: pilih PHP 8.1+ dan aktifkan `pdo_mysql`, `mbstring`, `zip`.
2. **Git™ Version Control** → clone repo ini → *Deploy HEAD Commit* (`.cpanel.yml` menyalin ke `public_html`).
3. **MySQL® Databases**: buat database + pengguna (beri semua hak).
4. Di **File Manager** buat berkas kosong `public_html/app/storage/.allow-install`, lalu buka `https://ndbeauty.id/app/install.php`, isi data database dan akun admin. Berkas kunci itu terhapus otomatis setelah berhasil. (Alternatif: impor `app/sql/schema.mysql.sql` lewat phpMyAdmin.)
5. **Cron Jobs** (tiap 10 menit) — menandai pelanggan tidak hadir & membersihkan data login:
   `*/10 * * * * /usr/local/bin/php $HOME/public_html/app/cron/maintenance.php`
6. Aktifkan **AutoSSL**. Paksa HTTPS sudah aktif di `.htaccess` dan `app/.htaccess` (ubah di repo, bukan di server — deploy menimpa berkas server).

`app/config.local.php` (berisi password database) dibuat installer dan **tidak** masuk Git.

## Masuk
Cukup **nama pengguna** (3–30 karakter tanpa spasi, harus ada huruf), atau nomor HP; email lama tetap bisa dipakai. Admin mengatur nama pengguna & kata sandi di **Pengaturan → Pegawai & Akses** (kata sandi pegawai min. 4 karakter; admin & pelanggan min. 6). Delapan kali salah menahan akun 15 menit.

Saat versi ini pertama dibuka di instalasi lama, pegawai otomatis mendapat nama pengguna dari bagian depan emailnya (`kasir@ndbeauty.id` → `kasir`).

Akun contoh (bila opsi "akun contoh" dicentang) — kata sandi `ND-Demo2026`:

| Peran | Nama pengguna |
|---|---|
| Admin | yang Anda isi saat pemasangan |
| Manager | `manager` |
| Kasir | `kasir` |
| Terapis | `terapis1` … `terapis3` |
| Pelanggan | `pelanggan` (atau daftar sendiri di `/app/daftar`) |

**Ganti semua kata sandi contoh** sebelum dipakai nyata.

## Toleransi jam booking & menyelesaikan promo
- **Jam booking**: di Pengaturan → Profil & Jam, atur *Booking boleh sebelum jam buka* (bawaan 120 menit) dan *setelah jam tutup* (bawaan 60 menit). Yang dibatasi adalah **jam mulai** perawatan: buka 09:00–20:00 berarti bisa dipesan 07:00–21:00, dan perawatan boleh selesai setelah itu. Shift pembuka/penutup (selisih maksimal 1 jam dari jam buka/tutup) otomatis ikut melayani jam tambahan.
- **Selesaikan promo**: Pengaturan → Promo → **✔ Selesaikan Promo**. Promo hilang dari halaman pelanggan, booking, dan kasir; reservasi yang sudah dibuat dan riwayat transaksi tidak berubah. Halaman depan (`index.html`) statis — teks promo di sana diubah lewat kode.

## Promo di kasir & hapus transaksi
- **Promo di kasir**: tab **🎁 Promo** menampilkan item dari promo yang berstatus **Aktif** dan periodenya mencakup hari ini; harga promo dibekukan dari data promo. Diskon member tidak berlaku pada baris promo kecuali paket member mengizinkan "digabung promo". Jika tab kosong, kasir melihat alasannya (Draf / belum mulai / berakhir) — atur di Pengaturan → Promo.
- **Hapus data (khusus admin)** — tombol **Hapus** di tiap daftar: penjualan (Cetak Struk), reservasi (Antrean & Kalender; juga dari riwayat pelanggan), pelanggan (Pelanggan), mutasi kas manual (Kas & Keuangan → Mutasi), dan catatan stok masuk/penyesuaian (Stok → Kartu Stok). Sebelum menghapus, aplikasi menampilkan **akibatnya** (kas, stok, poin, keanggotaan, status bayar), meminta **alasan** dan **mengetik teks konfirmasi** (nomor struk / kode reservasi / `HAPUS`). Akibatnya dibalik seolah data tak pernah ada; jejaknya tersimpan di log audit.
  - Menghapus **pelanggan**: akun login dan poinnya ikut dihapus, sedangkan reservasi dan transaksinya **dipertahankan atas nama "Pelanggan Umum"**.
  - Menghapus **reservasi** ikut menghapus transaksinya dan mengembalikan pemakaian bahannya ke stok.
  - Mutasi kas dari penjualan/refund/tutup kas dan stok dari transaksi tidak dihapus langsung — hapus lewat transaksi/reservasinya. Uang yang harus dikembalikan ke pelanggan: pakai **Refund**, bukan hapus.
## Booking bebas (petugas)
Di **Antrean → + Booking Baru**, bagian **Jam** punya dua pilihan: **Jam tersedia** (kisi slot seperti biasa) dan **Atur jam sendiri** — pilih tanggal, ketik jam mulai apa pun, dan terapis (bawaan **Bebas**, ditentukan saat check-in). Booking selalu bisa disimpan; bila jam itu di luar jam operasional, di luar shift terapis, bentrok, atau kursi penuh, muncul **peringatan** (tidak memblokir). Pelanggan yang sama tetap tidak bisa punya dua reservasi yang bertabrakan, dan tanggal yang sudah lewat ditolak. Booking tanpa terapis tampil di kolom **Belum ada terapis** pada Kalender. Pemesanan online oleh pelanggan tetap memakai slot yang tersedia.

Di menu **Laporan**, admin melihat tombol **Hapus** pada tiap transaksi (laporan Penjualan), mutasi (Kas), dan reservasi (Reservasi); dialognya sama dengan menu hapus lain.
## Kondisi terapis langsung & timer perawatan
- **Kasir/manager/admin**: pada kartu antrean berstatus **Check-in** ada tombol **▶ Mulai Perawatan** (bisa dimundurkan 5–30 menit bila lupa menekan); setelah itu kartu menampilkan **pewaktu** (berjalan berapa menit, perkiraan selesai = jam mulai + durasi, sisa/melebihi) dan tombol **✔ Selesai**. Terapis tetap bisa memulai/menyelesaikan dari akunnya sendiri. **Papan terapis** di Antrean, Beranda kasir, dan Dashboard menunjukkan siapa melayani, siap, istirahat, beserta perkiraan selesai.
- **Pelanggan** (halaman Booking & Beranda): panel **Kondisi terapis sekarang** — terapis yang benar-benar sedang melayani, perkiraan selesai, dan **perkiraan terapis kosong paling cepat**, dihitung dari perawatan yang berjalan dan pelanggan yang sudah check-in (bukan dari jadwal reservasi). Tanpa nama pelanggan lain.
- Pada booking online, di atas kisi jam tampil **Jam kosong** berupa rentang (mis. `14:00 – 17:00 · mulai paling lambat 15:30`).
## Kuota layanan bersamaan
**Pengaturan → Layanan & Tarif**: tiap layanan punya kolom **Kuota bersamaan** — jumlah pelanggan yang bisa dilayani **sekaligus** (mis. 4). Booking (online maupun petugas) pada jam yang tumpang tindih diterima sampai kuota habis, **tanpa dibatasi jumlah terapis dan kursi/ruang**; booking tanpa terapis kosong diterima dan terapisnya ditentukan saat check-in. Kolom itu juga menampilkan **kuota yang terpakai sekarang** (mis. `terpakai sekarang 2/3 · sisa 1`). Kuota **0/kosong** = perilaku lama (mengikuti terapis, keahlian, shift, dan kursi/ruang). Aturan campuran: layanan berkuota mengikuti kuotanya; layanan tanpa kuota dan pilihan terapis tertentu tetap mengikuti jadwal & kursi; yang paling sempit menentukan. Jam operasional dan hari libur tetap berlaku. Booking bebas petugas boleh melampaui kuota (dengan peringatan).
## Lupa kata sandi (lewat email)
Halaman masuk punya tautan **Lupa kata sandi?** → pengguna mengisi nama pengguna / HP / email → tautan berlaku **60 menit, sekali pakai** dikirim ke **email yang terdaftar** pada akunnya (akun tanpa email: admin mengaturnya di Pengaturan → Pegawai & Akses). Jawaban di layar selalu sama, permintaan dibatasi (3/jam per akun, 10/jam per IP), token hanya disimpan sebagai hash, dan sesi lama otomatis keluar setelah kata sandi diganti.

**Mengatur pengiriman email** (Pengaturan → **Email**, sekali saja):
1. cPanel → **Email Accounts** → buat `no-reply@ndbeauty.id` (kata sandi bebas, simpan).
2. Pengaturan → Email: cara kirim **SMTP**, host `mail.ndbeauty.id`, port `465`, enkripsi **SSL**, pengguna `no-reply@ndbeauty.id` + kata sandinya, alamat pengirim sama.
3. **Simpan**, lalu **Kirim Email Uji** ke email Anda (cek juga folder spam).

Tanpa SMTP, aplikasi memakai fungsi `mail()` server (tanpa pengaturan, tetapi sering masuk spam).
## Struk & printer thermal (VSC TM-58V, 58 mm)
- Menu **Cetak Struk**: daftar transaksi lunas, pratinjau, cetak ulang, kirim WhatsApp. Isi struk diatur di **Pengaturan → Struk**.
- Menu **Printer Thermal** (atur sekali per perangkat; wajib HTTPS). Coba berurutan:
  1. **Bluetooth terpasang**: pasangkan printer di pengaturan Bluetooth HP/komputer, lalu *Pasangkan printer* (Chrome Android terbaru / Chrome-Edge desktop).
  2. **Bluetooth langsung (BLE)**: bila printer mendukung BLE.
  3. **Aplikasi RawBT** (Android) sebagai cadangan. Juga tersedia USB dan dialog cetak browser. iPhone hanya dialog cetak.
- Cetak otomatis setelah pembayaran dapat dimatikan di menu yang sama.

## Yang harus diisi pemilik usaha pertama kali (Pengaturan, admin)
1. **Lokasi Absensi**: tentukan pin di peta, radius 100 m, lalu centang verifikasi — absensi baru aktif setelah itu.
2. **Layanan & Tarif**: isi **durasi** tiap layanan (selain Japanese 90 mnt & Korean 60 mnt masih kosong sesuai poster) — layanan tanpa durasi belum bisa dibooking. Isi juga bahan per layanan.
3. **Promo**: *Promo Launching* tersimpan sebagai **draf**. Tetapkan varian/layanan, isi paket, dan durasi tiap item, lalu aktifkan. (Harga promo tidak otomatis menjadi harga reguler.)
4. **Pegawai**: ganti nama terapis contoh, atur keahlian, **Shift & Jadwal**, kursi/ruang, hari libur, akun kas/bank, produk & stok awal, membership.
5. Profil usaha, jam operasional, dan aturan (batas batal, tenggang tidak hadir, potongan manual kasir).

## Pengembangan lokal
```bash
ND_FAKE_NOW=13:00 php app/tools/setup-local.php   # SQLite + data awal (jam simulasi opsional)
php -S localhost:8080 -t . app/tools/dev-router.php
php app/tests/scenario.php        # skenario lengkap (booking → bayar → refund → absensi)
php app/tests/http.php            # uji kewenangan per peran lewat HTTP (server harus berjalan)
php app/tests/mail.php            # uji klien SMTP dengan server SMTP tiruan
```
SQLite hanya untuk uji lokal; produksi memakai MySQL.

## Catatan teknis
- Ketersediaan slot dihitung di server (jam buka, libur, shift & keahlian terapis, istirahat, kursi/ruang). Konfirmasi booking diperiksa ulang di dalam transaksi terkunci per-hari sehingga hanya satu pemesan yang menang untuk slot terakhir.
- Pembayaran, mutasi kas, stok, dan poin idempoten (kunci unik) — klik ganda / kirim ulang tidak menggandakan.
- Layar kasir/terapis menyegarkan otomatis (polling ringan, kompatibel shared hosting).
- Satu reservasi dipakai dari booking → check-in → terapis → kasir tanpa ketik ulang.
- Satu reservasi dilayani satu terapis dan satu kursi/meja berurutan; paket gabungan dihitung sebagai satu blok durasi.
