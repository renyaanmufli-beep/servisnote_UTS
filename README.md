# ServisNote – Sistem Pencatatan Riwayat Servis Kendaraan

Aplikasi web PHP Native untuk mencatat dan melihat riwayat servis kendaraan. Fitur utama dapat dicoba langsung tanpa login.

## Masalah yang diangkat
Pemilik sepeda motor sering lupa kapan terakhir kali melakukan servis atau mengganti oli. Catatan servis yang hanya disimpan dalam nota kertas juga berisiko hilang, sehingga pemilik kesulitan mengetahui riwayat perawatan kendaraannya.

## Siapa yang mengalami masalah ini?
Masalah ini dapat dialami oleh pengguna sepeda motor pribadi, seperti mahasiswa, pekerja, maupun masyarakat umum yang menggunakan motor untuk aktivitas sehari-hari.

## Tujuan aplikasi
ServisNote membantu pengguna mencatat tanggal servis, jenis perawatan, kilometer kendaraan, dan keterangan servis dalam satu tempat. Dengan begitu, pengguna dapat melihat kembali riwayat perawatan kendaraannya dengan lebih mudah.

## Fitur utama
Fitur utama aplikasi adalah pencatatan dan penampilan riwayat servis kendaraan. Pengguna dapat mengisi data servis melalui formulir, kemudian melihat catatan yang tersimpan dalam daftar riwayat. Fitur dapat digunakan tanpa membuat akun atau login.

- Menambahkan catatan servis kendaraan.
- Menampilkan riwayat servis dari yang terbaru.
- Menampilkan jumlah catatan dan tanggal servis terakhir.
- Menghapus catatan yang tidak diperlukan.
- Data contoh tersedia di `database.sql`.

## Teknologi
- PHP 8.0+
- MySQL / MariaDB
- HTML dan CSS
- PDO untuk koneksi database

## Cara menjalankan dengan XAMPP
1. Salin folder `servisnote` ke dalam folder `htdocs`.
2. Jalankan Apache dan MySQL melalui XAMPP.
3. Buka `http://localhost/phpmyadmin`.
4. Import file `database.sql`.
5. Jika username atau password MySQL berbeda, ubah pengaturan di `config.php`.
6. Buka `http://localhost/servisnote`.

## Cara menjalankan dengan Laragon
1. Salin folder `servisnote` ke `C:\\laragon\\www`.
2. Jalankan Laragon dan aktifkan Apache serta MySQL.
3. Import `database.sql` melalui phpMyAdmin atau HeidiSQL.
4. Sesuaikan `config.php` bila konfigurasi database berbeda.
5. Buka `http://servisnote.test` atau `http://localhost/servisnote`.

## Struktur file
- `index.php` — halaman utama, formulir tambah catatan, dan daftar riwayat.
- `config.php` — konfigurasi koneksi MySQL menggunakan PDO.
- `style.css` — tampilan responsif.
- `database.sql` — struktur tabel dan data contoh.

## Catatan
- Aplikasi tidak menggunakan login agar dosen dapat langsung mencoba fitur utama.
- Data contoh hanya untuk demonstrasi dan dapat dihapus.
- Aplikasi ini merupakan prototipe pencatatan riwayat servis, bukan alat diagnosis kondisi kendaraan.

## Repositori
Setelah proyek diunggah ke GitHub, ganti alamat berikut dengan URL repositori yang sebenarnya:

`<URL-REPOSITORI-ANDA>`
