<?php

namespace App\Filament\Clusters;

use Filament\Clusters\Cluster;

/**
 * Cluster "Laporan" — WADAH SEMUA LAPORAN di bawah tab "Penjualan".
 *
 * SEJARAH: kelas ini awalnya jadi tab top-nav "Penjualan" sendiri
 * (2026-09-08). Diubah 2026-09-10 (permintaan susulan): struktur mesti
 * sama persis Majoo — Penjualan > Laporan > Laporan Penjualan >
 * Ringkasan Penjualan (4 tingkat). Filament v3 mentok di 1 tingkat
 * navigationGroup, JADI:
 *   - "Penjualan" turun pangkat: dari Cluster jadi navigationGroup biasa
 *     (label dropdown top-nav). Isinya: SalesDashboard + cluster ini.
 *   - Cluster ini yang jadi "Laporan" ($navigationGroup = 'Penjualan',
 *     $navigationLabel = 'Laporan'). Klik "Laporan" -> masuk sidebar
 *     sub-nav cluster yang berisi grup kategori (Laporan Penjualan,
 *     Laporan Produk, dst) -> item laporannya.
 *
 * Nama kelas SENGAJA tidak diubah jadi LaporanCluster — ~24 file lain
 * refer `$cluster = PenjualanCluster::class`, tidak perlu disentuh.
 * Yang penting label & grup di bawah ini.
 *
 * Band top-nav grup "Penjualan": SalesDashboard 14, Laporan 15, Analisa
 * Laporan 16, Produk 17, Inventori 18, Pelanggan 19, Promosi 20
 * (diurutkan ulang 2026-09-11 — Laporan didahulukan dari Produk). Sort
 * terkecil grup = 14 (dari SalesDashboard), jadi posisi "Penjualan" di
 * top-nav tetap seperti dulu.
 */
class PenjualanCluster extends Cluster
{
    use \App\Filament\Clusters\Concerns\ChecksVisibleClusterItems;

    protected static ?string $navigationIcon = 'heroicon-o-document-chart-bar';

    protected static ?string $navigationLabel = 'Laporan';

    protected static ?string $navigationGroup = null;

    protected static ?string $clusterBreadcrumb = 'Laporan';

    protected static ?int $navigationSort = 40;

    /**
     * Halaman induk menu hanya bisa dibuka kalau ada isi yang boleh diakses role ini. Tanpa ini, role yang tidak punya
     * satu pun menu di dalamnya (mis. store_manager di Sistem) yang mengetik alamatnya langsung mendapat error 500
     * (tidak ada tujuan alihan), bukan 403.
     */
    public static function canAccess(): bool
    {
        return static::canAccessClusteredComponents();
    }
}
