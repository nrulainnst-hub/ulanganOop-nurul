<?php

namespace App\Controllers;

use mysqli;
use Throwable;

class LaporanController
{
    private mysqli $conn;

    public function __construct(mysqli $conn)
    {
        $this->conn = $conn;
    }

    private function validateLogin(): void
    {
        requireLogin();
    }

    private function normalizeDate(string $rawDate): string
    {
        $dt = \DateTimeImmutable::createFromFormat('Y-m-d', trim($rawDate));
        if ($dt !== false && $dt->format('Y-m-d') === trim($rawDate)) {
            return $dt->format('Y-m-d');
        }
        return date('Y-m-d');
    }

    private function normalizeMonth(string $rawMonth): string
    {
        $clean = trim($rawMonth);
        if (preg_match('/^(0[1-9]|1[0-2])$/', $clean) === 1) {
            return $clean;
        }
        if (is_numeric($clean)) {
            $num = (int) $clean;
            if ($num >= 1 && $num <= 12) {
                return sprintf('%02d', $num);
            }
        }
        return date('m');
    }

    private function normalizeYear(string $rawYear): string
    {
        $clean = trim($rawYear);
        if (preg_match('/^(19\d\d|20\d\d|21\d\d)$/', $clean) === 1) {
            return $clean;
        }
        return date('Y');
    }

    private function getNamaBulan(string $bulan): string
    {
        $daftarBulan = [
            '01' => 'Januari',
            '02' => 'Februari',
            '03' => 'Maret',
            '04' => 'April',
            '05' => 'Mei',
            '06' => 'Juni',
            '07' => 'Juli',
            '08' => 'Agustus',
            '09' => 'September',
            '10' => 'Oktober',
            '11' => 'November',
            '12' => 'Desember',
        ];
        return $daftarBulan[$bulan] ?? $bulan;
    }

    private function queryLaporanKunjungan(string $whereSql, string $types, array $params): array
    {
        $sql = 'SELECT
                    k.idkunjungan,
                    k.tanggalkunjungan,
                    k.keluhan,
                    k.diagnosis,
                    k.totalkunjungan,
                    k.jumlahbayar,
                    k.kembalian,
                    k.statuspembayaran,
                    k.statuskunjungan,
                    p.namapasien,
                    p.nohp AS nohp_pasien,
                    d.namadokter,
                    d.spesialis,
                    j.haripraktik,
                    j.jam_mulai,
                    j.jam_selesai,
                    u.namauser,
                    COALESCE(SUM(dk.jumlah), 0) AS total_item_obat,
                    COALESCE(SUM(dk.subtotal), 0) AS total_subtotal_obat
                FROM kunjungan k
                INNER JOIN pasien p ON k.idpasien = p.idpasien
                INNER JOIN dokter d ON k.iddokter = d.iddokter
                INNER JOIN jadwaldokter j ON k.idjadwal = j.idjadwal
                INNER JOIN user u ON k.iduser = u.iduser
                LEFT JOIN detilkunjungan dk ON k.idkunjungan = dk.idkunjungan
                WHERE ' . $whereSql . '
                GROUP BY
                    k.idkunjungan,
                    k.tanggalkunjungan,
                    k.keluhan,
                    k.diagnosis,
                    k.totalkunjungan,
                    k.jumlahbayar,
                    k.kembalian,
                    k.statuspembayaran,
                    k.statuskunjungan,
                    p.namapasien,
                    p.nohp,
                    d.namadokter,
                    d.spesialis,
                    j.haripraktik,
                    j.jam_mulai,
                    j.jam_selesai,
                    u.namauser
                ORDER BY k.tanggalkunjungan ASC, k.idkunjungan ASC';

        $stmt = $this->conn->prepare($sql);
        if (!$stmt) {
            throw new \RuntimeException('Gagal menyiapkan query laporan kunjungan.');
        }

        if ($types !== '' && !empty($params)) {
            $stmt->bind_param($types, ...$params);
        }

        $stmt->execute();
        $result = $stmt->get_result();
        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
        $stmt->close();

        return $rows;
    }

    private function hitungRingkasan(array $rows): array
    {
        $totalKunjungan = count($rows);
        $totalPendapatan = 0;
        $totalDibayar = 0;
        $totalKembalian = 0;
        $totalObatKeluar = 0;
        $kunjunganLunas = 0;
        $kunjunganSelesai = 0;

        foreach ($rows as $row) {
            $totalPendapatan += (int) ($row['totalkunjungan'] ?? 0);
            $totalDibayar += (int) ($row['jumlahbayar'] ?? 0);
            $totalKembalian += (int) ($row['kembalian'] ?? 0);
            $totalObatKeluar += (int) ($row['total_item_obat'] ?? 0);

            if (($row['statuspembayaran'] ?? '') === 'Lunas') {
                $kunjunganLunas++;
            }
            if (($row['statuskunjungan'] ?? '') === 'Selesai') {
                $kunjunganSelesai++;
            }
        }

        return [
            'total_kunjungan' => $totalKunjungan,
            'total_pendapatan' => $totalPendapatan,
            'total_dibayar' => $totalDibayar,
            'total_kembalian' => $totalKembalian,
            'total_obat_keluar' => $totalObatKeluar,
            'kunjungan_lunas' => $kunjunganLunas,
            'kunjungan_selesai' => $kunjunganSelesai,
        ];
    }

    private function siapkanDataHarian(string $rawTanggal): array
    {
        $tanggal = $this->normalizeDate($rawTanggal);
        $rows = $this->queryLaporanKunjungan('k.tanggalkunjungan = ?', 's', [$tanggal]);
        $ringkasan = $this->hitungRingkasan($rows);

        return [
            'tanggal' => $tanggal,
            'rows' => $rows,
            'ringkasan' => $ringkasan,
        ];
    }

    private function siapkanDataBulanan(string $rawBulan, string $rawTahun): array
    {
        $bulan = $this->normalizeMonth($rawBulan);
        $tahun = $this->normalizeYear($rawTahun);
        $periodeAwal = $tahun . '-' . $bulan . '-01';
        $periodeAkhir = date('Y-m-t', strtotime($periodeAwal));

        $rows = $this->queryLaporanKunjungan(
            'k.tanggalkunjungan BETWEEN ? AND ?',
            'ss',
            [$periodeAwal, $periodeAkhir]
        );
        $ringkasan = $this->hitungRingkasan($rows);

        return [
            'bulan' => $bulan,
            'tahun' => $tahun,
            'namaBulan' => $this->getNamaBulan($bulan),
            'periodeAwal' => $periodeAwal,
            'periodeAkhir' => $periodeAkhir,
            'rows' => $rows,
            'ringkasan' => $ringkasan,
        ];
    }

    private function siapkanDataTahunan(string $rawTahun): array
    {
        $tahun = $this->normalizeYear($rawTahun);
        $periodeAwal = $tahun . '-01-01';
        $periodeAkhir = $tahun . '-12-31';

        $rows = $this->queryLaporanKunjungan(
            'k.tanggalkunjungan BETWEEN ? AND ?',
            'ss',
            [$periodeAwal, $periodeAkhir]
        );
        $ringkasan = $this->hitungRingkasan($rows);

        $rekapBulanan = [];
        for ($m = 1; $m <= 12; $m++) {
            $keyBulan = sprintf('%02d', $m);
            $rekapBulanan[$keyBulan] = [
                'bulan' => $keyBulan,
                'nama_bulan' => $this->getNamaBulan($keyBulan),
                'jumlah_kunjungan' => 0,
                'total_pendapatan' => 0,
                'total_obat_keluar' => 0,
            ];
        }

        foreach ($rows as $row) {
            $tgl = (string) ($row['tanggalkunjungan'] ?? '');
            $keyBulan = strlen($tgl) >= 7 ? substr($tgl, 5, 2) : '01';
            if (!isset($rekapBulanan[$keyBulan])) {
                $keyBulan = '01';
            }
            $rekapBulanan[$keyBulan]['jumlah_kunjungan']++;
            $rekapBulanan[$keyBulan]['total_pendapatan'] += (int) ($row['totalkunjungan'] ?? 0);
            $rekapBulanan[$keyBulan]['total_obat_keluar'] += (int) ($row['total_item_obat'] ?? 0);
        }

        return [
            'tahun' => $tahun,
            'rows' => $rows,
            'rekapBulanan' => array_values($rekapBulanan),
            'ringkasan' => $ringkasan,
        ];
    }

    public function laporanharian(): void
    {
        $this->validateLogin();
        $tanggal = $this->normalizeDate((string) ($_GET['tanggal'] ?? date('Y-m-d')));
        $rows = [];
        $ringkasan = $this->hitungRingkasan([]);

        try {
            $data = $this->siapkanDataHarian($tanggal);
            $tanggal = $data['tanggal'];
            $rows = $data['rows'];
            $ringkasan = $data['ringkasan'];
        } catch (Throwable $e) {
            error_log('LaporanController::laporanharian - ' . $e->getMessage());
            setFlash('danger', 'Data laporan harian gagal dimuat.');
        }

        require VIEW_PATH . 'Laporan/laporanharian.php';
    }

    public function cetaklaporanharian(): void
    {
        $this->validateLogin();
        $tanggal = $this->normalizeDate((string) ($_GET['tanggal'] ?? date('Y-m-d')));
        $rows = [];
        $ringkasan = $this->hitungRingkasan([]);

        try {
            $data = $this->siapkanDataHarian($tanggal);
            $tanggal = $data['tanggal'];
            $rows = $data['rows'];
            $ringkasan = $data['ringkasan'];
        } catch (Throwable $e) {
            error_log('LaporanController::cetaklaporanharian - ' . $e->getMessage());
            setFlash('danger', 'Data cetak laporan harian gagal dimuat.');
        }

        require VIEW_PATH . 'Laporan/cetaklaporanharian.php';
    }

    public function laporanbulanan(): void
    {
        $this->validateLogin();
        $bulan = $this->normalizeMonth((string) ($_GET['bulan'] ?? date('m')));
        $tahun = $this->normalizeYear((string) ($_GET['tahun'] ?? date('Y')));
        $namaBulan = $this->getNamaBulan($bulan);
        $periodeAwal = $tahun . '-' . $bulan . '-01';
        $periodeAkhir = date('Y-m-t', strtotime($periodeAwal));
        $rows = [];
        $ringkasan = $this->hitungRingkasan([]);

        try {
            $data = $this->siapkanDataBulanan($bulan, $tahun);
            $bulan = $data['bulan'];
            $tahun = $data['tahun'];
            $namaBulan = $data['namaBulan'];
            $periodeAwal = $data['periodeAwal'];
            $periodeAkhir = $data['periodeAkhir'];
            $rows = $data['rows'];
            $ringkasan = $data['ringkasan'];
        } catch (Throwable $e) {
            error_log('LaporanController::laporanbulanan - ' . $e->getMessage());
            setFlash('danger', 'Data laporan bulanan gagal dimuat.');
        }

        require VIEW_PATH . 'Laporan/laporanbulanan.php';
    }

    public function cetaklaporanbulanan(): void
    {
        $this->validateLogin();
        $bulan = $this->normalizeMonth((string) ($_GET['bulan'] ?? date('m')));
        $tahun = $this->normalizeYear((string) ($_GET['tahun'] ?? date('Y')));
        $namaBulan = $this->getNamaBulan($bulan);
        $periodeAwal = $tahun . '-' . $bulan . '-01';
        $periodeAkhir = date('Y-m-t', strtotime($periodeAwal));
        $rows = [];
        $ringkasan = $this->hitungRingkasan([]);

        try {
            $data = $this->siapkanDataBulanan($bulan, $tahun);
            $bulan = $data['bulan'];
            $tahun = $data['tahun'];
            $namaBulan = $data['namaBulan'];
            $periodeAwal = $data['periodeAwal'];
            $periodeAkhir = $data['periodeAkhir'];
            $rows = $data['rows'];
            $ringkasan = $data['ringkasan'];
        } catch (Throwable $e) {
            error_log('LaporanController::cetaklaporanbulanan - ' . $e->getMessage());
            setFlash('danger', 'Data cetak laporan bulanan gagal dimuat.');
        }

        require VIEW_PATH . 'Laporan/cetaklaporanbulanan.php';
    }

    public function laporantahunan(): void
    {
        $this->validateLogin();
        $tahun = $this->normalizeYear((string) ($_GET['tahun'] ?? date('Y')));
        $rows = [];
        $rekapBulanan = [];
        $ringkasan = $this->hitungRingkasan([]);

        try {
            $data = $this->siapkanDataTahunan($tahun);
            $tahun = $data['tahun'];
            $rows = $data['rows'];
            $rekapBulanan = $data['rekapBulanan'];
            $ringkasan = $data['ringkasan'];
        } catch (Throwable $e) {
            error_log('LaporanController::laporantahunan - ' . $e->getMessage());
            setFlash('danger', 'Data laporan tahunan gagal dimuat.');
        }

        require VIEW_PATH . 'Laporan/laporantahunan.php';
    }

    public function cetaklaporantahunan(): void
    {
        $this->validateLogin();
        $tahun = $this->normalizeYear((string) ($_GET['tahun'] ?? date('Y')));
        $rows = [];
        $rekapBulanan = [];
        $ringkasan = $this->hitungRingkasan([]);

        try {
            $data = $this->siapkanDataTahunan($tahun);
            $tahun = $data['tahun'];
            $rows = $data['rows'];
            $rekapBulanan = $data['rekapBulanan'];
            $ringkasan = $data['ringkasan'];
        } catch (Throwable $e) {
            error_log('LaporanController::cetaklaporantahunan - ' . $e->getMessage());
            setFlash('danger', 'Data cetak laporan tahunan gagal dimuat.');
        }

        require VIEW_PATH . 'Laporan/cetaklaporantahunan.php';
    }
    private function siapkanDataObat(string $rawTahun): array
    {
        $tahun = $this->normalizeYear($rawTahun);
        $periodeAwal = $tahun . '-01-01';
        $periodeAkhir = ((int) $tahun + 1) . '-01-01';

        $sql = 'SELECT
                    o.idobat,
                    o.namaobat,
                    m.namamerk,
                    k.namakategori,
                    COALESCE(SUM(d.jumlah), 0) AS totaljumlah,
                    COUNT(DISTINCT kun.idkunjungan) AS totaltransaksi,
                    COALESCE(SUM(d.subtotal), 0) AS totalnilai,
                    CASE
                        WHEN COALESCE(SUM(d.jumlah), 0) > 0
                        THEN COALESCE(SUM(d.subtotal), 0) / SUM(d.jumlah)
                        ELSE 0
                    END AS hargarata
                FROM detilkunjungan d
                INNER JOIN kunjungan kun ON d.idkunjungan = kun.idkunjungan
                INNER JOIN obat o ON d.idobat = o.idobat
                LEFT JOIN merk m ON o.idmerk = m.idmerk
                LEFT JOIN kategori k ON o.idkategori = k.idkategori
                WHERE kun.tanggalkunjungan >= ?
                  AND kun.tanggalkunjungan < ?
                GROUP BY
                    o.idobat,
                    o.namaobat,
                    m.namamerk,
                    k.namakategori
                ORDER BY totaljumlah DESC, o.namaobat ASC';

        $stmt = $this->conn->prepare($sql);
        if (!$stmt) {
            throw new \RuntimeException('Gagal menyiapkan query laporan pemakaian obat.');
        }

        $stmt->bind_param('ss', $periodeAwal, $periodeAkhir);
        $stmt->execute();
        $result = $stmt->get_result();

        $rows = [];
        $totalJenisObat = 0;
        $totalPemakaian = 0;
        $totalTransaksi = 0;
        $totalNilaiObat = 0;

        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
            $totalJenisObat++;
            $totalPemakaian += (int) ($row['totaljumlah'] ?? 0);
            $totalTransaksi += (int) ($row['totaltransaksi'] ?? 0);
            $totalNilaiObat += (int) ($row['totalnilai'] ?? 0);
        }
        $stmt->close();

        return [
            'tahun' => $tahun,
            'rows' => $rows,
            'ringkasanObat' => [
                'total_jenis_obat' => $totalJenisObat,
                'total_pemakaian' => $totalPemakaian,
                'total_transaksi' => $totalTransaksi,
                'total_nilai_obat' => $totalNilaiObat,
            ],
        ];
    }

    public function laporanobat(): void
    {
        $this->validateLogin();
        $tahun = $this->normalizeYear((string) ($_GET['tahun'] ?? date('Y')));
        $rows = [];
        $ringkasanObat = [
            'total_jenis_obat' => 0,
            'total_pemakaian' => 0,
            'total_transaksi' => 0,
            'total_nilai_obat' => 0,
        ];

        try {
            $data = $this->siapkanDataObat($tahun);
            $tahun = $data['tahun'];
            $rows = $data['rows'];
            $ringkasanObat = $data['ringkasanObat'];
        } catch (Throwable $e) {
            error_log('LaporanController::laporanobat - ' . $e->getMessage());
            setFlash('danger', 'Data laporan pemakaian obat gagal dimuat.');
        }

        require VIEW_PATH . 'Laporan/laporanobat.php';
    }

    public function cetaklaporanobat(): void
    {
        $this->validateLogin();
        $tahun = $this->normalizeYear((string) ($_GET['tahun'] ?? date('Y')));
        $rows = [];
        $ringkasanObat = [
            'total_jenis_obat' => 0,
            'total_pemakaian' => 0,
            'total_transaksi' => 0,
            'total_nilai_obat' => 0,
        ];

        try {
            $data = $this->siapkanDataObat($tahun);
            $tahun = $data['tahun'];
            $rows = $data['rows'];
            $ringkasanObat = $data['ringkasanObat'];
        } catch (Throwable $e) {
            error_log('LaporanController::cetaklaporanobat - ' . $e->getMessage());
            setFlash('danger', 'Data cetak laporan pemakaian obat gagal dimuat.');
        }

        require VIEW_PATH . 'Laporan/cetaklaporanobat.php';
    }
}