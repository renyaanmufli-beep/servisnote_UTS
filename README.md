# ServisNote – Sistem Pencatatan Riwayat Servis Kendaraan

Aplikasi web PHP untuk mencatat riwayat servis kendaraan dan menunjukkan servis mana yang
sudah atau hampir jatuh tempo. Dibuat untuk Tugas dan dilanjutkan untuk UTS (tiga fitur dan
pengujian Analisis Nilai Batas).

## Masalah
Pemilik sepeda motor atau mobil pribadi sering lupa kapan terakhir ganti oli, servis berkala,
atau ganti aki. Nota mudah hilang, sehingga servis terlambat dan kendaraan lebih cepat rusak.
ServisNote membantu mencatat riwayat servis dan mengingatkan servis yang perlu dilakukan.

## Fitur
1. **Catat riwayat servis dan status jatuh tempo.** Pengguna mencatat servis (tanggal, jenis,
   kilometer, biaya, bengkel, catatan). Status tiap jenis servis ditampilkan sebagai
   Terlambat, Segera, Aman, atau Belum ada data, berdasarkan interval kilometer dan waktu.
   Pengguna juga bisa memperbarui kilometer sekarang dan menghapus catatan.
2. **Cari dan filter riwayat.** Berdasarkan kata kunci (bengkel atau catatan), jenis servis,
   dan rentang tanggal.
3. **Ringkasan biaya.** Total biaya keseluruhan, total per jenis servis, dan total per bulan.

Tanpa login. Data disimpan di session browser (tanpa database) dan diisi data contoh saat
pertama dibuka. Tombol "Kembalikan ke data contoh" mengembalikan data awal.

## Aturan jatuh tempo
| Jenis | Interval km | Interval waktu |
|---|---|---|
| Ganti oli mesin | 2.500 | 3 bulan |
| Servis berkala | 6.000 | 6 bulan |
| Filter udara | 8.000 | 12 bulan |
| Kampas rem | 10.000 | 12 bulan |
| Aki | – | 24 bulan |
| Ban | 20.000 | 36 bulan |

Jatuh tempo mengikuti mana yang tercapai lebih dulu (kilometer atau waktu).

## Pengujian UTS: Analisis Nilai Batas (Boundary Value Analysis)
- **Fitur yang diuji:** formulir "Catat servis baru" (Fitur 1).
- **Aturan:** biaya per catatan servis maksimal **Rp 50.000.000**. Biaya di atas batas ditolak
  dengan pesan "Biaya maksimal Rp 50.000.000 per catatan servis."
- **Nilai batas:** Rp 50.000.000.

| No | Masukan biaya | Posisi terhadap batas | Hasil yang diharapkan |
|---|---|---|---|
| 1 | 49.999.999 | Tepat di bawah batas | Diterima dan masuk ke riwayat |
| 2 | 50.000.000 | Tepat pada batas | Diterima dan masuk ke riwayat |
| 3 | 50.000.001 | Tepat di atas batas | Ditolak dengan pesan galat, data tidak berubah |

Isian lain dijaga valid dan sama di ketiga uji: tanggal hari ini, jenis Ganti oli mesin,
kilometer sama dengan kilometer sekarang, bengkel dan catatan tetap.
Bukti uji ada di folder `bukti/` (`bva-1-49999999.png`, `bva-2-50000000.png`,
`bva-3-50000001.png`). Hasil aktual lengkap ada di laporan PDF UTS.

## Cara menjalankan
Syarat: PHP 8.0 atau lebih baru (tanpa ekstensi tambahan, tanpa database).
```bash
git clone https://github.com/renyaanmufli-beep/servisnote.git
cd servisnote
php -S localhost:8000
```
Buka http://localhost:8000.

## Struktur berkas
- `index.php` – seluruh aplikasi (logika dan tampilan)
- `bukti/` – tangkapan layar fitur berjalan dan bukti pengujian
- `pengujian/` – lembar pengujian Analisis Nilai Batas
- `riwayat_chat_uts.md` – sesi chat penggunaan AI untuk UTS
- `riwayat-chat.md` – sesi chat penggunaan AI untuk Tugas sebelumnya