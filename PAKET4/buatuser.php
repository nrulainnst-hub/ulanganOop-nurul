<?php
// Koneksi ke database
$koneksi = require __DIR__ . '/koneksi.php';

// Data akun yang akan dibuat
$namauser = 'nurul User';
$username = 'nuruluser';
$password = '12345678';

// Enkripsi password
$passwordHash = password_hash($password, PASSWORD_DEFAULT);

// Buat akun baru atau perbarui akun yang sudah ada.
// ON DUPLICATE KEY UPDATE memastikan script aman dijalankan ulang
// dan password lama selalu disimpan dalam format hash.
$stmt = $koneksi->prepare(
    "INSERT INTO user
    (namauser, username, password, nohp, alamat, foto)
    VALUES (?, ?, ?, '', '', '')
    ON DUPLICATE KEY UPDATE
        namauser = VALUES(namauser),
        password = VALUES(password),
        nohp = '',
        alamat = '',
        foto = ''"
);

$stmt->bind_param(
    "sss",
    $namauser,
    $username,
    $passwordHash
);

if ($stmt->execute()) {
    echo "<h2>Berhasil!</h2>";
    echo "<p>Akun pengguna berhasil dibuat.</p>";
    echo "<p>Username: <b>nuruluser</b></p>";
    echo "<p>Password: <b>12345678</b></p>";
} else {
    echo "<h3>Gagal membuat akun!</h3>";
    echo "<p>" . htmlspecialchars($stmt->error) . "</p>";
}

$stmt->close();
$koneksi->close();
?>
