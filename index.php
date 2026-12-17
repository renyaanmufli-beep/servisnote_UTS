<?php
declare(strict_types=1);

/* =====================================================================
   ServisNote – Sistem Pencatatan Riwayat Servis Kendaraan
   Satu berkas PHP, tanpa framework, tanpa Composer, tanpa database.
   Data disimpan di PHP session (per pengunjung).
   ===================================================================== */

date_default_timezone_set('Asia/Jakarta');

/* ---------------------------------------------------------------------
   KONFIGURASI ATURAN JATUH TEMPO
   km    : interval kilometer (null = tidak dihitung dari kilometer)
   bulan : interval waktu dalam bulan
   Ubah angka di sini jika aturan bengkel berubah.
   --------------------------------------------------------------------- */
const SERVICE_TYPES = [
    'Ganti oli mesin' => ['km' => 2500,  'bulan' => 3],
    'Servis berkala'  => ['km' => 6000,  'bulan' => 6],
    'Filter udara'    => ['km' => 8000,  'bulan' => 12],
    'Kampas rem'      => ['km' => 10000, 'bulan' => 12],
    'Aki'             => ['km' => null,  'bulan' => 24],
    'Ban'             => ['km' => 20000, 'bulan' => 36],
];

/* Ambang "Segera": belum terlambat, tetapi sisa hari <= 14 ATAU sisa km <= 500 */
const AMBANG_HARI = 14;
const AMBANG_KM = 500;

const VEHICLE_NAME = 'Honda Beat 2020';
const ODOMETER_CONTOH = 27300;

/* ---------------------------------------------------------------------
   ATURAN BATAS BIAYA (diuji dengan Analisis Nilai Batas / BVA)
   Biaya per catatan servis MAKSIMAL Rp 50.000.000.
   - Biaya = 50.000.000 diterima.
   - Biaya = 50.000.001 ditolak dengan pesan galat.
   Nilai dibaca dari angka bulat setelah biaya dibersihkan menjadi digit saja.
   --------------------------------------------------------------------- */
const BIAYA_MAKS = 50000000;
const PESAN_BIAYA_MAKS = 'Biaya maksimal Rp 50.000.000 per catatan servis.';

/* Urutan tampil status pada panel perhatian */
const URUTAN_STATUS = ['terlambat' => 0, 'segera' => 1, 'belum' => 2, 'aman' => 3];

/* ---------------------------------------------------------------------
   FUNGSI BANTU
   --------------------------------------------------------------------- */

/** Escape semua output HTML (wajib untuk setiap data dari pengguna). */
function e(?string $teks): string
{
    return htmlspecialchars((string) $teks, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Format angka rupiah: 185000 -> "Rp 185.000". */
function rupiah(int $angka): string
{
    return 'Rp ' . number_format($angka, 0, ',', '.');
}

/** Format tanggal Y-m-d menjadi "26 Agustus 2026" tanpa mbstring. */
function tanggal_id(string $ymd): string
{
    static $namaBulan = [
        1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
        'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
    ];
    $ts = strtotime($ymd);
    if ($ts === false) {
        return $ymd;
    }
    return (int) date('j', $ts) . ' ' . $namaBulan[(int) date('n', $ts)] . ' ' . date('Y', $ts);
}

/** Ambil nilai POST sebagai string yang sudah di-trim. */
function input(string $key): string
{
    $nilai = $_POST[$key] ?? '';
    return is_string($nilai) ? trim($nilai) : '';
}

/** Redirect ke halaman ini sendiri (pola Post/Redirect/Get). */
function redirect_self(): void
{
    header('Location: ' . basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'index.php')));
    exit;
}

/** Isi session dengan data contoh yang tanggalnya relatif terhadap hari ini. */
function seed_example_data(): void
{
    $hariIni = new DateTimeImmutable('today');
    $tanggal  = static function (int $mundurHari) use ($hariIni): string {
        return $hariIni->modify('-' . $mundurHari . ' days')->format('Y-m-d');
    };

    /*
     * Angka pertama = berapa hari yang lalu (positif), supaya demo selalu
     * punya variasi status: Terlambat, Segera, Aman, dan Belum ada data.
     * Urut dari yang paling lama. Kilometer naik seiring waktu.
     */
    $baris = [
        [420, 'Servis berkala', 16200, 295000, 'AHASS Setia Budi', 'Servis 6 bulanan: oli, busi, setel karburator.'],
        [400, 'Aki',            18500, 350000, 'Toko Aki Sejahtera', 'Ganti aki kering 5Ah.'],
        [260, 'Ganti oli mesin', 22600, 175000, 'Bengkel Jaya Motor', 'Oli mesin 10W-30.'],
        [200, 'Kampas rem',     24300, 120000, 'Bengkel Sumber Rejeki', 'Kampas rem depan diganti.'],
        [170, 'Servis berkala', 24800, 320000, 'AHASS Setia Budi', 'Servis lengkap + tune up.'],
        [120, 'Ganti oli mesin', 25000, 185000, 'Bengkel Jaya Motor', 'Oli mesin 10W-30, cek rantai.'],
        [100, 'Filter udara',   25500,  95000, 'Bengkel Jaya Motor', 'Filter udara diganti.'],
    ];

    $records = [];
    $id = 1;
    foreach ($baris as [$mundur, $jenis, $km, $biaya, $bengkel, $catatan]) {
        $records[] = [
            'id'       => $id++,
            'tanggal'  => $tanggal($mundur),
            'jenis'    => $jenis,
            'km'       => $km,
            'biaya'    => $biaya,
            'bengkel'  => $bengkel,
            'catatan'  => $catatan,
        ];
    }

    $_SESSION['records']  = $records;
    $_SESSION['odometer'] = ODOMETER_CONTOH;
    $_SESSION['next_id']  = $id;
    $_SESSION['siap']     = true;
}

/**
 * Hitung status satu jenis servis berdasarkan catatan TERBARU jenis itu.
 *
 * Aturan (dijelaskan juga di README):
 * - Jatuh tempo waktu  = tanggal servis terakhir + interval bulan.
 * - Jatuh tempo km     = kilometer servis terakhir + interval km.
 * - Yang lebih dulu tercapai dipakai; sisa bernilai negatif berarti lewat.
 * - Terlambat : sisa hari < 0 ATAU sisa km <= 0.
 * - Segera    : belum terlambat, tetapi sisa hari <= 14 ATAU sisa km <= 500.
 * - Aman      : selain itu.
 * - Belum ada data : jenis belum pernah dicatat.
 */
function hitung_status(string $jenis, ?array $terakhir, int $odometer, DateTimeImmutable $hariIni): array
{
    $interval = SERVICE_TYPES[$jenis];

    if ($terakhir === null) {
        return [
            'kode'         => 'belum',
            'label'        => 'Belum ada data',
            'sisa_hari'    => null,
            'sisa_km'      => null,
            'jatuh_tempo'  => null,
        ];
    }

    $tanggalTerakhir = new DateTimeImmutable($terakhir['tanggal']);
    $jatuhTempo      = $tanggalTerakhir->modify('+' . $interval['bulan'] . ' months');

    // %r%a -> jumlah hari bertanda: negatif jika jatuh tempo sudah lewat.
    $sisaHari = (int) $hariIni->diff($jatuhTempo)->format('%r%a');

    // Aki tidak punya interval kilometer, jadi sisa km tidak dihitung (null).
    $sisaKm = $interval['km'] === null
        ? null
        : ($terakhir['km'] + $interval['km']) - $odometer;

    if ($sisaHari < 0 || ($sisaKm !== null && $sisaKm <= 0)) {
        $kode = 'terlambat';
    } elseif ($sisaHari <= AMBANG_HARI || ($sisaKm !== null && $sisaKm <= AMBANG_KM)) {
        $kode = 'segera';
    } else {
        $kode = 'aman';
    }

    $label = ['terlambat' => 'Terlambat', 'segera' => 'Segera', 'aman' => 'Aman'][$kode];

    return [
        'kode'        => $kode,
        'label'       => $label,
        'sisa_hari'   => $sisaHari,
        'sisa_km'     => $sisaKm,
        'jatuh_tempo' => $jatuhTempo->format('Y-m-d'),
    ];
}

/** Teks sisa waktu yang ramah dibaca. */
function teks_hari(?int $sisa): string
{
    if ($sisa === null) {
        return '—';
    }
    if ($sisa < 0) {
        return 'terlambat ' . abs($sisa) . ' hari';
    }
    if ($sisa === 0) {
        return 'jatuh tempo hari ini';
    }
    return $sisa . ' hari lagi';
}

/** Teks sisa kilometer yang ramah dibaca. */
function teks_km(?int $sisa): string
{
    if ($sisa === null) {
        return 'tanpa batas kilometer';
    }
    if ($sisa < 0) {
        return number_format(abs($sisa), 0, ',', '.') . ' km sudah lewat';
    }
    if ($sisa === 0) {
        return 'batas kilometer tercapai';
    }
    return number_format($sisa, 0, ',', '.') . ' km lagi';
}

/* ---------------------------------------------------------------------
   SESSION & DATA AWAL
   --------------------------------------------------------------------- */

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'path'     => '/',
    ]);
    session_start();
}

// Pertama kali dibuka (atau session baru): isi data contoh.
if (empty($_SESSION['siap'])) {
    seed_example_data();
}

// Token CSRF per session.
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

/* ---------------------------------------------------------------------
   PROSES AKSI POST (selalu diakhiri redirect = Post/Redirect/Get)
   --------------------------------------------------------------------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = input('csrf');

    if ($token === '' || !hash_equals((string) $_SESSION['csrf'], $token)) {
        $_SESSION['errors'] = ['Sesi formulir tidak valid atau sudah kedaluwarsa. Silakan coba lagi.'];
        redirect_self();
    }

    $aksi = input('action');
    $hariIni = new DateTimeImmutable('today');

    /* ---------------- Simpan catatan servis baru ---------------- */
    if ($aksi === 'add') {
        $aturan = [
            'tanggal' => input('tanggal'),
            'jenis'   => input('jenis'),
            'km'      => input('km'),
            'biaya'   => input('biaya'),
            'bengkel' => input('bengkel'),
            'catatan' => input('catatan'),
        ];
        $errors = [];

        // Tanggal: harus format Y-m-d yang benar dan tidak boleh di masa depan.
        $tanggal = DateTimeImmutable::createFromFormat('!Y-m-d', $aturan['tanggal']);
        if ($aturan['tanggal'] === '' || $tanggal === false || $tanggal->format('Y-m-d') !== $aturan['tanggal']) {
            $errors[] = 'Tanggal servis tidak valid. Pilih tanggal yang benar (contoh: 2026-08-26).';
        } elseif ($tanggal > $hariIni) {
            $errors[] = 'Tanggal servis tidak boleh di masa depan.';
        }

        // Jenis harus salah satu dari daftar.
        if (!isset(SERVICE_TYPES[$aturan['jenis']])) {
            $errors[] = 'Jenis servis tidak dikenali. Pilih dari daftar yang tersedia.';
        }

        // Kilometer harus angka bulat.
        if (!preg_match('/^[0-9]+$/', $aturan['km'])) {
            $errors[] = 'Kilometer harus berupa angka bulat tanpa titik, koma, atau spasi (contoh: 27300).';
            $km = 0;
        } else {
            $km = (int) $aturan['km'];
        }

        // Bengkel wajib diisi, catatan opsional.
        if ($aturan['bengkel'] === '') {
            $errors[] = 'Nama bengkel wajib diisi.';
        } elseif (strlen($aturan['bengkel']) > 100) {
            $errors[] = 'Nama bengkel terlalu panjang (maksimal 100 karakter).';
        }
        if (strlen($aturan['catatan']) > 500) {
            $errors[] = 'Catatan terlalu panjang (maksimal 500 karakter).';
        }

        // Aturan batas biaya: hanya digit yang dihitung; kosong dianggap 0.
        $digitBiaya = preg_replace('/\D+/', '', $aturan['biaya']);
        $digitBiaya = ltrim((string) $digitBiaya, '0');
        $digitMaks  = (string) BIAYA_MAKS;
        // Cek panjang digit dulu supaya angka sangat besar tidak overflow saat diubah ke int.
        if (strlen($digitBiaya) > strlen($digitMaks)) {
            $errors[] = PESAN_BIAYA_MAKS;
            $biaya = 0;
        } else {
            $biaya = $digitBiaya === '' ? 0 : (int) $digitBiaya;
            if ($biaya > BIAYA_MAKS) {
                $errors[] = PESAN_BIAYA_MAKS;
            }
        }

        if ($errors) {
            $_SESSION['errors'] = $errors;
            $_SESSION['old']    = $aturan; // kembalikan isian agar pengguna tidak mengetik ulang
            redirect_self();
        }

        $id = (int) $_SESSION['next_id'];
        $_SESSION['next_id'] = $id + 1;
        $_SESSION['records'][] = [
            'id'      => $id,
            'tanggal' => $aturan['tanggal'],
            'jenis'   => $aturan['jenis'],
            'km'      => $km,
            'biaya'   => $biaya,
            'bengkel' => $aturan['bengkel'],
            'catatan' => $aturan['catatan'],
        ];

        // Kilometer sekarang otomatis naik bila catatan baru lebih tinggi.
        if ($km > (int) $_SESSION['odometer']) {
            $_SESSION['odometer'] = $km;
        }

        $_SESSION['flash'] = [
            'tipe'  => 'sukses',
            'pesan' => 'Catatan "Servis ' . $aturan['jenis'] . '" berhasil disimpan.',
        ];
        redirect_self();
    }

    /* ---------------- Hapus satu catatan ---------------- */
    if ($aksi === 'delete') {
        $id = (int) input('id');
        $ditemukan = false;
        foreach ($_SESSION['records'] as $indeks => $rec) {
            if ((int) $rec['id'] === $id) {
                unset($_SESSION['records'][$indeks]);
                $ditemukan = true;
                break;
            }
        }

        if ($ditemukan) {
            $_SESSION['records'] = array_values($_SESSION['records']);
            $_SESSION['flash'] = ['tipe' => 'sukses', 'pesan' => 'Catatan servis berhasil dihapus.'];
        } else {
            $_SESSION['errors'] = ['Catatan servis tidak ditemukan.'];
        }
        redirect_self();
    }

    /* ---------------- Perbarui kilometer sekarang ---------------- */
    if ($aksi === 'odometer') {
        $raw = input('odometer');
        $kmTerakhir = 0;
        foreach ($_SESSION['records'] as $rec) {
            $kmTerakhir = max($kmTerakhir, (int) $rec['km']);
        }

        if (!preg_match('/^[0-9]+$/', $raw)) {
            $_SESSION['errors'] = ['Kilometer sekarang harus berupa angka bulat tanpa titik, koma, atau spasi.'];
        } elseif ((int) $raw < $kmTerakhir) {
            $_SESSION['errors'] = [
                'Kilometer sekarang tidak boleh lebih kecil dari kilometer catatan servis terakhir ('
                . number_format($kmTerakhir, 0, ',', '.') . ' km).',
            ];
        } else {
            $_SESSION['odometer'] = (int) $raw;
            $_SESSION['flash'] = ['tipe' => 'sukses', 'pesan' => 'Kilometer sekarang berhasil diperbarui.'];
        }
        redirect_self();
    }

    /* ---------------- Kembalikan ke data contoh ---------------- */
    if ($aksi === 'reset') {
        seed_example_data();
        $_SESSION['flash'] = ['tipe' => 'sukses', 'pesan' => 'Data berhasil dikembalikan ke data contoh.'];
        redirect_self();
    }

    $_SESSION['errors'] = ['Aksi tidak dikenali.'];
    redirect_self();
}

/* ---------------------------------------------------------------------
   AMBIL PESAN & HITUNG DATA TAMPILAN
   --------------------------------------------------------------------- */

$flash  = $_SESSION['flash']  ?? null;
$errors = $_SESSION['errors'] ?? [];
$old    = $_SESSION['old']    ?? [];
unset($_SESSION['flash'], $_SESSION['errors'], $_SESSION['old']);

$records  = $_SESSION['records'];
$odometer = (int) $_SESSION['odometer'];
$hariIni  = new DateTimeImmutable('today');
$csrf     = (string) $_SESSION['csrf'];

// Status tiap jenis servis, dihitung dari catatan terbaru jenis tersebut.
$statusList = [];
foreach (SERVICE_TYPES as $jenis => $interval) {
    $terakhir = null;
    foreach ($records as $rec) {
        if ($rec['jenis'] !== $jenis) {
            continue;
        }
        // Tanggal lebih baru menang; jika sama, id yang lebih besar menang.
        if (
            $terakhir === null
            || $rec['tanggal'] > $terakhir['tanggal']
            || ($rec['tanggal'] === $terakhir['tanggal'] && (int) $rec['id'] > (int) $terakhir['id'])
        ) {
            $terakhir = $rec;
        }
    }
    $statusList[] = [
        'jenis'    => $jenis,
        'interval' => $interval,
        'terakhir' => $terakhir,
    ] + hitung_status($jenis, $terakhir, $odometer, $hariIni);
}

// Urutkan: Terlambat, Segera, Belum ada data, Aman (usort stabil di PHP 8).
usort($statusList, static function (array $a, array $b): int {
    return URUTAN_STATUS[$a['kode']] <=> URUTAN_STATUS[$b['kode']];
});

// Riwayat: terbaru di atas.
$riwayat = $records;
usort($riwayat, static function (array $a, array $b): int {
    $banding = strcmp($b['tanggal'], $a['tanggal']);
    return $banding !== 0 ? $banding : ((int) $b['id'] <=> (int) $a['id']);
});

$totalCatatan = count($riwayat);
$totalBiaya   = array_sum(array_map(static fn(array $r): int => (int) $r['biaya'], $riwayat));

/* ---------------------------------------------------------------------
   FITUR 2: CARI & FILTER RIWAYAT (hanya memengaruhi tabel riwayat)
   Sumber data filter adalah $riwayat (semua catatan). Panel status
   jatuh tempo dihitung dari $records dan tidak terpengaruh filter.
   --------------------------------------------------------------------- */
$filter = [
    'q'      => isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '',
    'jenis'  => isset($_GET['jenis']) && is_string($_GET['jenis']) ? trim($_GET['jenis']) : '',
    'dari'   => isset($_GET['dari']) && is_string($_GET['dari']) ? trim($_GET['dari']) : '',
    'sampai' => isset($_GET['sampai']) && is_string($_GET['sampai']) ? trim($_GET['sampai']) : '',
];
$filterGalat = [];

// Validasi tanggal filter: harus format Y-m-d yang valid.
$cekTanggalFilter = static function (string $nilai): bool {
    if ($nilai === '') {
        return true; // kosong = tidak dipakai
    }
    $t = DateTimeImmutable::createFromFormat('!Y-m-d', $nilai);
    return $t !== false && $t->format('Y-m-d') === $nilai;
};
if (!$cekTanggalFilter($filter['dari'])) {
    $filterGalat[] = 'Tanggal "dari" tidak valid. Gunakan format tanggal yang benar (contoh: 2026-08-26).';
}
if (!$cekTanggalFilter($filter['sampai'])) {
    $filterGalat[] = 'Tanggal "sampai" tidak valid. Gunakan format tanggal yang benar (contoh: 2026-08-26).';
}
if (!$filterGalat && $filter['dari'] !== '' && $filter['sampai'] !== '' && $filter['dari'] > $filter['sampai']) {
    $filterGalat[] = 'Rentang tanggal tidak valid: tanggal "dari" tidak boleh lebih besar dari tanggal "sampai". Filter tidak diterapkan.';
}
if ($filter['jenis'] !== '' && !isset(SERVICE_TYPES[$filter['jenis']])) {
    $filterGalat[] = 'Jenis servis pada filter tidak dikenali.';
}

$riwayatTampil = $riwayat;
$filterAktif = $filter['q'] !== '' || $filter['jenis'] !== '' || $filter['dari'] !== '' || $filter['sampai'] !== '';
if (!$filterGalat && $filterAktif) {
    $riwayatTampil = array_values(array_filter($riwayat, static function (array $rec) use ($filter): bool {
        // Kata kunci: cari di bengkel dan catatan, tidak peka huruf besar/kecil.
        if ($filter['q'] !== '') {
            $cocokBengkel = stripos((string) $rec['bengkel'], $filter['q']) !== false;
            $cocokCatatan = stripos((string) $rec['catatan'], $filter['q']) !== false;
            if (!$cocokBengkel && !$cocokCatatan) {
                return false;
            }
        }
        if ($filter['jenis'] !== '' && $rec['jenis'] !== $filter['jenis']) {
            return false;
        }
        // Tanggal berformat Y-m-d sehingga bisa dibandingkan langsung sebagai teks.
        if ($filter['dari'] !== '' && $rec['tanggal'] < $filter['dari']) {
            return false;
        }
        if ($filter['sampai'] !== '' && $rec['tanggal'] > $filter['sampai']) {
            return false;
        }
        return true;
    }));
}
// Jika ada galat validasi filter, filter tidak diterapkan (tampil penuh).
if ($filterGalat) {
    $riwayatTampil = $riwayat;
}
$jumlahTampil = count($riwayatTampil);

/* ---------------------------------------------------------------------
   FITUR 3: RINGKASAN BIAYA
   Selalu membaca SEMUA catatan ($records), bukan hasil filter.
   - total keseluruhan
   - total & jumlah catatan per jenis servis
   - total per bulan: ambil 6 bulan terakhir yang punya catatan
   --------------------------------------------------------------------- */
$ringkasanKosong = count($records) === 0;
$ringkasanPerJenis = [];
foreach (SERVICE_TYPES as $namaJenis => $info) {
    $ringkasanPerJenis[$namaJenis] = ['total' => 0, 'jumlah' => 0];
}
$ringkasanPerBulan = [];
$totalBiayaSemua = 0;
foreach ($records as $rec) {
    $b = (int) $rec['biaya'];
    $totalBiayaSemua += $b;
    // Jenis yang tidak dikenal (jika ada) tetap dihitung ke total keseluruhan.
    if (!isset($ringkasanPerJenis[$rec['jenis']])) {
        $ringkasanPerJenis[$rec['jenis']] = ['total' => 0, 'jumlah' => 0];
    }
    $ringkasanPerJenis[$rec['jenis']]['total'] += $b;
    $ringkasanPerJenis[$rec['jenis']]['jumlah']++;

    // Kunci bulan Y-m (contoh 2026-08) agar mudah diurutkan.
    $bulan = substr((string) $rec['tanggal'], 0, 7);
    if (!isset($ringkasanPerBulan[$bulan])) {
        $ringkasanPerBulan[$bulan] = 0;
    }
    $ringkasanPerBulan[$bulan] += $b;
}
// Urutkan bulan terbaru di atas, lalu ambil 6 bulan terakhir yang punya catatan.
krsort($ringkasanPerBulan);
$ringkasanPerBulan = array_slice($ringkasanPerBulan, 0, 6, true);
$namaBulanId = [
    1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
    'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
];

$jumlahStatus = ['terlambat' => 0, 'segera' => 0, 'belum' => 0, 'aman' => 0];
foreach ($statusList as $s) {
    $jumlahStatus[$s['kode']]++;
}

// Nilai awal formulir: pakai isian lama bila ada, jika tidak pakai default.
$form = [
    'tanggal' => $old['tanggal'] ?? $hariIni->format('Y-m-d'),
    'jenis'   => $old['jenis']   ?? array_key_first(SERVICE_TYPES),
    'km'      => $old['km']      ?? (string) $odometer,
    'biaya'   => $old['biaya']   ?? '',
    'bengkel' => $old['bengkel'] ?? '',
    'catatan' => $old['catatan'] ?? '',
];
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<title>ServisNote – Sistem Pencatatan Riwayat Servis Kendaraan</title>
<style>
    :root {
        --bg: #f2f5f8;
        --card: #ffffff;
        --text: #17232e;
        --muted: #5a6b7b;
        --border: #dbe2ea;
        --accent: #0f766e;
        --accent-hover: #0b5d56;
        --accent-ink: #ffffff;
        --focus: #1d7ff0;
        --danger: #b42318;
        --danger-bg: #fdecea;
        --warn: #8a5200;
        --warn-bg: #fff5e1;
        --ok: #116b3f;
        --ok-bg: #e6f4ec;
        --idle: #4a5763;
        --idle-bg: #edf1f5;
        --radius: 12px;
        --shadow: 0 1px 2px rgba(15, 32, 45, .06), 0 6px 20px rgba(15, 32, 45, .04);
    }

    @media (prefers-color-scheme: dark) {
        :root {
            --bg: #0e141a;
            --card: #161f27;
            --text: #e7eef5;
            --muted: #9db0c0;
            --border: #26333f;
            --accent: #2dd4bf;
            --accent-hover: #5ee6d4;
            --accent-ink: #062824;
            --focus: #6cb2ff;
            --danger: #ff8f85;
            --danger-bg: #3a1d1b;
            --warn: #ffc46b;
            --warn-bg: #3a2c12;
            --ok: #6ee7a8;
            --ok-bg: #12301f;
            --idle: #b9c8d4;
            --idle-bg: #223039;
            --shadow: 0 1px 2px rgba(0, 0, 0, .4);
        }
    }

    * { box-sizing: border-box; }

    body {
        margin: 0;
        padding: 24px 16px 56px;
        background: var(--bg);
        color: var(--text);
        font-family: system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif;
        font-size: 16px;
        line-height: 1.55;
    }

    .wrap { max-width: 1040px; margin: 0 auto; }

    h1, h2, h3 { line-height: 1.25; margin: 0; }
    h1 { font-size: 1.6rem; letter-spacing: -.02em; }
    h2 { font-size: 1.15rem; margin-bottom: 4px; }
    h3 { font-size: 1rem; }
    p { margin: 0; }

    .muted { color: var(--muted); }
    .small { font-size: .875rem; }

    .topbar {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 16px;
        margin-bottom: 20px;
    }

    .brand-mark {
        display: inline-block;
        margin-right: 8px;
        padding: 2px 8px;
        border-radius: 8px;
        background: var(--accent);
        color: var(--accent-ink);
        font-size: 1rem;
        vertical-align: 3px;
    }

    .tagline { color: var(--muted); font-size: .95rem; }

    .card {
        background: var(--card);
        border: 1px solid var(--border);
        border-radius: var(--radius);
        box-shadow: var(--shadow);
        padding: 20px;
        margin-bottom: 18px;
    }

    .vehicle {
        display: flex;
        flex-wrap: wrap;
        align-items: flex-end;
        justify-content: space-between;
        gap: 20px;
    }

    .eyebrow {
        text-transform: uppercase;
        letter-spacing: .08em;
        font-size: .72rem;
        font-weight: 700;
        color: var(--muted);
        margin-bottom: 2px;
    }

    .big-number { font-size: 1.5rem; font-weight: 700; }

    .alert {
        border-radius: 10px;
        padding: 12px 16px;
        margin-bottom: 16px;
        border: 1px solid transparent;
        font-size: .95rem;
    }
    .alert-sukses { background: var(--ok-bg); color: var(--ok); border-color: currentColor; }
    .alert-galat  { background: var(--danger-bg); color: var(--danger); border-color: currentColor; }
    .alert ul { margin: 6px 0 0; padding-left: 20px; }
    .alert li + li { margin-top: 4px; }

    /* ---------- Panel status ---------- */
    .status-list { list-style: none; margin: 14px 0 0; padding: 0; }
    .status-row {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 8px 20px;
        padding: 12px 0;
        border-top: 1px solid var(--border);
    }
    .status-row:first-child { border-top: 0; }
    .status-kiri { flex: 1 1 320px; min-width: 0; }
    .status-judul { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
    .status-nama { font-weight: 600; }
    .status-kiri .muted { font-size: .85rem; }
    .status-kanan { font-size: .85rem; text-align: left; flex: 0 1 300px; }

    .badge {
        display: inline-block;
        padding: 2px 10px;
        border-radius: 999px;
        font-size: .78rem;
        font-weight: 700;
        white-space: nowrap;
    }
    .badge-terlambat { background: var(--danger-bg); color: var(--danger); }
    .badge-segera    { background: var(--warn-bg);   color: var(--warn); }
    .badge-aman      { background: var(--ok-bg);     color: var(--ok); }
    .badge-belum     { background: var(--idle-bg);   color: var(--idle); }

    .meta-line { display: flex; flex-wrap: wrap; gap: 4px 10px; }

    /* ---------- Formulir ---------- */
    .form-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(215px, 1fr));
        gap: 14px;
        margin-top: 14px;
    }
    .field { display: flex; flex-direction: column; gap: 6px; min-width: 0; }
    .field-luas { grid-column: 1 / -1; }
    label { font-weight: 600; font-size: .9rem; }

    input, select, textarea {
        font: inherit;
        color: var(--text);
        background: var(--card);
        border: 1px solid var(--border);
        border-radius: 9px;
        padding: 9px 11px;
        width: 100%;
    }
    textarea { resize: vertical; min-height: 64px; }
    input:hover, select:hover, textarea:hover { border-color: var(--muted); }

    /* Fokus keyboard harus selalu terlihat jelas. */
    :focus-visible {
        outline: 3px solid var(--focus);
        outline-offset: 2px;
    }

    .form-actions {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 12px;
        margin-top: 16px;
    }

    .btn {
        font: inherit;
        font-weight: 600;
        border-radius: 9px;
        border: 1px solid transparent;
        padding: 9px 16px;
        cursor: pointer;
        background: var(--accent);
        color: var(--accent-ink);
    }
    .btn:hover { background: var(--accent-hover); }
    .btn-ghost {
        background: transparent;
        color: var(--text);
        border-color: var(--border);
    }
    .btn-ghost:hover { border-color: var(--muted); background: var(--idle-bg); }
    .btn-hapus {
        background: transparent;
        color: var(--danger);
        border-color: var(--danger);
        padding: 4px 10px;
        font-size: .82rem;
        font-weight: 600;
    }
    .btn-hapus:hover { background: var(--danger-bg); }
    .btn-kecil { padding: 7px 14px; }

    .inline-form {
        display: flex;
        flex-wrap: wrap;
        align-items: flex-end;
        gap: 10px;
    }
    .inline-form .field { flex: 0 1 190px; }

    /* ---------- Tabel ---------- */
    .table-wrap {
        overflow-x: auto;
        margin-top: 14px;
        border: 1px solid var(--border);
        border-radius: 10px;
    }
    table { width: 100%; border-collapse: collapse; min-width: 760px; font-size: .92rem; }
    th, td { padding: 10px 12px; text-align: left; vertical-align: top; }
    thead th {
        background: var(--idle-bg);
        color: var(--idle);
        font-size: .78rem;
        text-transform: uppercase;
        letter-spacing: .05em;
        white-space: nowrap;
    }
    tbody tr + tr { border-top: 1px solid var(--border); }
    td.num { white-space: nowrap; font-variant-numeric: tabular-nums; }
    .catatan { min-width: 180px; color: var(--muted); }

    .ringkasan {
        display: flex;
        flex-wrap: wrap;
        gap: 10px 24px;
        margin-top: 14px;
        font-size: .92rem;
    }

    .kosong { text-align: center; color: var(--muted); padding: 28px 12px; }

    /* ---------- Filter & ringkasan biaya ---------- */
    .filter-form { margin-top: 6px; }
    a.btn { text-decoration: none; display: inline-block; }
    .ringkasan-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
        gap: 16px;
        margin-top: 14px;
    }
    .ringkasan-box {
        border: 1px solid var(--border);
        border-radius: 10px;
        padding: 14px 16px;
    }
    .ringkasan-box h3 { margin-bottom: 8px; }
    .ringkasan-box table { min-width: 0; font-size: .88rem; }
    .ringkasan-box th, .ringkasan-box td { padding: 6px 8px; }
    .ringkasan-total { font-size: 1.35rem; font-weight: 700; margin-top: 4px; }
    tr.jumlah-row td { font-weight: 700; border-top: 2px solid var(--border); }

    .footer { text-align: center; color: var(--muted); font-size: .82rem; margin-top: 24px; }

    @media (max-width: 640px) {
        body { padding: 16px 12px 40px; }
        h1 { font-size: 1.35rem; }
        .card { padding: 16px; }
        .topbar { align-items: flex-start; }
        .status-kanan { flex-basis: 100%; }
    }
</style>
</head>
<body>
<div class="wrap">

    <header class="topbar">
        <div>
            <h1><span class="brand-mark" aria-hidden="true">SN</span>ServisNote</h1>
            <p class="tagline">Sistem Pencatatan Riwayat Servis Kendaraan</p>
        </div>
        <form method="post" onsubmit="return confirm('Kembalikan semua data ke data contoh? Catatan yang Anda buat akan hilang.');">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="reset">
            <button type="submit" class="btn btn-ghost btn-kecil">Kembalikan ke data contoh</button>
        </form>
    </header>

    <?php if ($flash !== null): ?>
        <div class="alert alert-<?= e((string) $flash['tipe']) ?>" role="status">
            <?= e((string) $flash['pesan']) ?>
        </div>
    <?php endif; ?>

    <?php if ($errors): ?>
        <div class="alert alert-galat" role="alert">
            <strong>Data belum bisa diproses:</strong>
            <ul>
                <?php foreach ($errors as $pesan): ?>
                    <li><?= e((string) $pesan) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <!-- ============ Kendaraan & kilometer sekarang ============ -->
    <section class="card vehicle" aria-labelledby="judul-kendaraan">
        <div>
            <p class="eyebrow">Kendaraan</p>
            <h2 id="judul-kendaraan"><?= e(VEHICLE_NAME) ?></h2>
            <p class="small muted">Terakhir diperbarui dari catatan servis Anda.</p>
        </div>
        <form method="post" class="inline-form">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="odometer">
            <div class="field">
                <label for="odometer-sekarang">Kilometer sekarang (km)</label>
                <input type="number" id="odometer-sekarang" name="odometer" min="0" step="1"
                       value="<?= e((string) $odometer) ?>" inputmode="numeric" required>
            </div>
            <button type="submit" class="btn btn-ghost">Perbarui</button>
        </form>
    </section>

    <!-- ============ Panel perhatian ============ -->
    <section class="card" aria-labelledby="judul-perhatian">
        <h2 id="judul-perhatian">Servis yang perlu diperhatikan</h2>
        <p class="small muted">
            Jatuh tempo dihitung dari catatan terbaru tiap jenis servis. Status memakai yang lebih dulu
            tercapai: waktu atau kilometer.
        </p>

        <ul class="status-list">
            <?php foreach ($statusList as $s): ?>
                <?php
                $terakhir = $s['terakhir'];
                $interval = $s['interval'];
                ?>
                <li class="status-row">
                    <div class="status-kiri">
                        <div class="status-judul">
                            <span class="badge badge-<?= e($s['kode']) ?>"><?= e($s['label']) ?></span>
                            <span class="status-nama"><?= e($s['jenis']) ?></span>
                        </div>
                        <div class="meta-line muted">
                            <?php if ($terakhir === null): ?>
                                <span>Belum pernah dicatat.</span>
                                <span>Interval: <?= $interval['km'] !== null ? number_format($interval['km'], 0, ',', '.') . ' km / ' : '' ?><?= (int) $interval['bulan'] ?> bulan.</span>
                            <?php else: ?>
                                <span>Servis terakhir: <?= e(tanggal_id((string) $terakhir['tanggal'])) ?> · <?= number_format((int) $terakhir['km'], 0, ',', '.') ?> km.</span>
                                <?php if ($s['jatuh_tempo'] !== null): ?>
                                    <span>Jatuh tempo: <?= e(tanggal_id((string) $s['jatuh_tempo'])) ?>.</span>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="status-kanan">
                        <?php if ($terakhir === null): ?>
                            <span class="muted">Belum ada data untuk dihitung.</span>
                        <?php else: ?>
                            <div class="meta-line">
                                <span><strong>Waktu:</strong> <?= e(teks_hari($s['sisa_hari'])) ?></span>
                                <span>·</span>
                                <span><strong>Kilometer:</strong> <?= e(teks_km($s['sisa_km'])) ?></span>
                            </div>
                        <?php endif; ?>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>

        <p class="small muted" style="margin-top:14px;">
            Ringkasan: <?= (int) $jumlahStatus['terlambat'] ?> terlambat,
            <?= (int) $jumlahStatus['segera'] ?> segera,
            <?= (int) $jumlahStatus['belum'] ?> belum ada data,
            <?= (int) $jumlahStatus['aman'] ?> aman.
        </p>
    </section>

    <!-- ============ Formulir catat servis ============ -->
    <section class="card" aria-labelledby="judul-catat">
        <h2 id="judul-catat">Catat servis baru</h2>
        <p class="small muted">Isi data servis yang baru dilakukan. Kilometer otomatis naik bila lebih besar.</p>

        <form method="post" novalidate>
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="add">

            <div class="form-grid">
                <div class="field">
                    <label for="tanggal">Tanggal servis</label>
                    <input type="date" id="tanggal" name="tanggal" max="<?= e($hariIni->format('Y-m-d')) ?>"
                           value="<?= e((string) $form['tanggal']) ?>" required>
                </div>

                <div class="field">
                    <label for="jenis">Jenis servis</label>
                    <select id="jenis" name="jenis" required>
                        <?php foreach (SERVICE_TYPES as $namaJenis => $info): ?>
                            <option value="<?= e($namaJenis) ?>" <?= $form['jenis'] === $namaJenis ? 'selected' : '' ?>>
                                <?= e($namaJenis) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field">
                    <label for="km">Kilometer saat servis</label>
                    <input type="number" id="km" name="km" min="0" step="1" inputmode="numeric"
                           value="<?= e((string) $form['km']) ?>" required>
                </div>

                <div class="field">
                    <label for="biaya">Biaya (Rp)</label>
                    <input type="text" id="biaya" name="biaya" inputmode="numeric" placeholder="contoh: 185000"
                           value="<?= e((string) $form['biaya']) ?>">
                </div>

                <div class="field">
                    <label for="bengkel">Bengkel</label>
                    <input type="text" id="bengkel" name="bengkel" maxlength="100" placeholder="contoh: Bengkel Jaya Motor"
                           value="<?= e((string) $form['bengkel']) ?>" required>
                </div>

                <div class="field field-luas">
                    <label for="catatan">Catatan (opsional)</label>
                    <textarea id="catatan" name="catatan" maxlength="500"
                              placeholder="contoh: oli mesin 10W-30, cek rantai"><?= e((string) $form['catatan']) ?></textarea>
                </div>
            </div>

            <div class="form-actions">
                <button type="submit" class="btn">Simpan catatan servis</button>
                <span class="small muted">Hanya digit angka pada biaya yang akan disimpan.</span>
            </div>
        </form>
    </section>

    <!-- ============ Riwayat ============ -->
    <section class="card" aria-labelledby="judul-riwayat">
        <h2 id="judul-riwayat">Riwayat servis</h2>
        <p class="small muted">Catatan terbaru ditampilkan paling atas.</p>

        <form method="get" class="filter-form" aria-label="Cari dan filter riwayat servis">
            <div class="form-grid">
                <div class="field">
                    <label for="filter-q">Kata kunci (bengkel atau catatan)</label>
                    <input type="text" id="filter-q" name="q" value="<?= e($filter['q']) ?>"
                           placeholder="contoh: oli atau Jaya">
                </div>
                <div class="field">
                    <label for="filter-jenis">Jenis servis</label>
                    <select id="filter-jenis" name="jenis">
                        <option value="">Semua jenis</option>
                        <?php foreach (SERVICE_TYPES as $namaJenis => $info): ?>
                            <option value="<?= e($namaJenis) ?>" <?= $filter['jenis'] === $namaJenis ? 'selected' : '' ?>>
                                <?= e($namaJenis) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label for="filter-dari">Tanggal dari</label>
                    <input type="date" id="filter-dari" name="dari" value="<?= e($filter['dari']) ?>">
                </div>
                <div class="field">
                    <label for="filter-sampai">Tanggal sampai</label>
                    <input type="date" id="filter-sampai" name="sampai" value="<?= e($filter['sampai']) ?>">
                </div>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn">Terapkan filter</button>
                <a href="<?= e(basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'index.php'))) ?>#judul-riwayat" class="btn btn-ghost">Reset filter</a>
            </div>
        </form>

        <?php if ($filterGalat): ?>
            <div class="alert alert-galat" role="alert" style="margin-top:14px;">
                <strong>Filter tidak diterapkan:</strong>
                <ul>
                    <?php foreach ($filterGalat as $pesan): ?>
                        <li><?= e($pesan) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <p class="small muted" style="margin-top:14px;">
            Menampilkan <strong><?= $jumlahTampil ?></strong> dari <strong><?= $totalCatatan ?></strong> catatan.
            <?php if ($filterAktif && !$filterGalat): ?>
                <span>&middot; Filter aktif.</span>
            <?php endif; ?>
        </p>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Tanggal</th>
                        <th scope="col">Jenis servis</th>
                        <th scope="col">Kilometer</th>
                        <th scope="col">Biaya</th>
                        <th scope="col">Bengkel</th>
                        <th scope="col">Catatan</th>
                        <th scope="col">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$riwayatTampil): ?>
                        <tr>
                            <td colspan="7" class="kosong">
                                <?php if ($totalCatatan > 0 && $filterAktif && !$filterGalat): ?>
                                    Tidak ada catatan yang cocok dengan filter.
                                <?php else: ?>
                                    Belum ada catatan servis. Tambahkan lewat formulir di atas atau tekan
                                    &ldquo;Kembalikan ke data contoh&rdquo;.
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($riwayatTampil as $rec): ?>
                        <tr>
                            <td class="num"><?= e(tanggal_id((string) $rec['tanggal'])) ?></td>
                            <td><?= e((string) $rec['jenis']) ?></td>
                            <td class="num"><?= number_format((int) $rec['km'], 0, ',', '.') ?> km</td>
                            <td class="num"><?= e(rupiah((int) $rec['biaya'])) ?></td>
                            <td><?= e((string) $rec['bengkel']) ?></td>
                            <td class="catatan">
                                <?= $rec['catatan'] !== '' ? e((string) $rec['catatan']) : '<span class="muted">—</span>' ?>
                            </td>
                            <td>
                                <form method="post" onsubmit="return confirm('Hapus catatan servis ini?');">
                                    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= (int) $rec['id'] ?>">
                                    <button type="submit" class="btn-hapus">Hapus</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- ============ Ringkasan biaya ============ -->
    <section class="card" aria-labelledby="judul-ringkasan">
        <h2 id="judul-ringkasan">Ringkasan biaya</h2>
        <p class="small muted">Dihitung dari semua catatan servis, tidak terpengaruh filter riwayat.</p>

        <?php if ($ringkasanKosong): ?>
            <p class="kosong">
                Belum ada catatan servis, jadi belum ada biaya yang bisa diringkas.
                Tambahkan catatan lewat formulir di atas untuk melihat ringkasannya di sini.
            </p>
        <?php else: ?>
            <div class="ringkasan-box" style="margin-top:14px;">
                <p class="eyebrow">Total biaya keseluruhan</p>
                <p class="ringkasan-total"><?= e(rupiah($totalBiayaSemua)) ?></p>
                <p class="small muted">Dari <?= count($records) ?> catatan servis.</p>
            </div>

            <div class="ringkasan-grid">
                <div class="ringkasan-box">
                    <h3>Total per jenis servis</h3>
                    <div class="table-wrap" style="margin-top:8px;">
                        <table>
                            <thead>
                                <tr>
                                    <th scope="col">Jenis servis</th>
                                    <th scope="col">Jumlah catatan</th>
                                    <th scope="col">Total biaya</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($ringkasanPerJenis as $namaJenis => $baris): ?>
                                    <tr>
                                        <td><?= e((string) $namaJenis) ?></td>
                                        <td class="num"><?= (int) $baris['jumlah'] ?></td>
                                        <td class="num"><?= e(rupiah((int) $baris['total'])) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                <tr class="jumlah-row">
                                    <td>Total</td>
                                    <td class="num"><?= (int) array_sum(array_column($ringkasanPerJenis, 'jumlah')) ?></td>
                                    <td class="num"><?= e(rupiah($totalBiayaSemua)) ?></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="ringkasan-box">
                    <h3>Total biaya per bulan</h3>
                    <p class="small muted">Menampilkan maksimal 6 bulan terakhir yang punya catatan.</p>
                    <div class="table-wrap" style="margin-top:8px;">
                        <table>
                            <thead>
                                <tr>
                                    <th scope="col">Bulan</th>
                                    <th scope="col">Total biaya</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($ringkasanPerBulan as $ym => $jumlahBiaya): ?>
                                    <?php
                                    $th = (int) substr((string) $ym, 0, 4);
                                    $bl = (int) substr((string) $ym, 5, 2);
                                    $labelBulan = ($namaBulanId[$bl] ?? (string) $bl) . ' ' . $th;
                                    ?>
                                    <tr>
                                        <td><?= e($labelBulan) ?></td>
                                        <td class="num"><?= e(rupiah((int) $jumlahBiaya)) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    </section>

    <p class="footer">
        ServisNote · Data hanya tersimpan di sesi peramban Anda dan akan hilang saat sesi berakhir.
    </p>
</div>
</body>
</html>
