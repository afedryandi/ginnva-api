<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Laporan bulanan satu file, tiga sheet dengan kunci No Booking (Fase 5 rombakan alur): Pekerjaan, Bahan, Pembayaran.
 * Data disiapkan MonthlyJobReportService; kolom kosong tampil sebagai sel kosong.
 */
class MonthlyJobReportExport implements WithMultipleSheets
{
    public const HEADINGS = [
        'Pekerjaan' => [
            'No Booking', 'Toko', 'Sumber', 'Status', 'Pelanggan', 'Telepon', 'Plat', 'Merek', 'Model', 'Varian', 'Tahun', 'Warna', 'Ukuran', 'Jenis',
            'Layanan', 'Produk', 'Installer', 'Tanggal Booking', 'Tanggal Masuk', 'Tanggal Selesai', 'Durasi Rencana (hari)', 'Durasi Aktual (jam)',
            'No SPK', 'Jenis Bodi', 'KM Masuk', 'BBM / Battery', 'No Memo', 'Status Memo', 'Jumlah Item Bahan', 'Alokasi Bahan Bersama', 'Nilai Bahan',
            'No Invoice', 'Harga Akhir', 'Diskon', 'Uang Muka', 'Pelunasan', 'Sisa Tagihan', 'Metode', 'Keterangan',
        ],
        'Bahan' => ['No Booking', 'No Memo', 'Jenis', 'Nama', 'Bagian', 'Diambil', 'Dikembalikan', 'Terpakai', 'Meter', 'Satuan', 'Harga Satuan', 'Nilai', 'Keterangan'],
        'Pembayaran' => ['No Booking', 'No Invoice', 'Jenis', 'Metode', 'Nominal', 'Tanggal'],
        'Bahan Bersama' => ['Toko', 'Bahan', 'No Memo', 'Dibuka', 'Ditutup', 'Jumlah Kemasan (satuan dasar)', 'Satuan', 'Biaya Kemasan', 'Jumlah Booking Dilayani', 'Biaya per Booking', 'Status', 'Keterangan'],
    ];

    /** @param array{pekerjaan: list<array<string, mixed>>, bahan: list<array<string, mixed>>, pembayaran: list<array<string, mixed>>} $data */
    public function __construct(private readonly array $data)
    {
    }

    public function sheets(): array
    {
        return [
            new MonthlyJobReportSheet('Pekerjaan', self::HEADINGS['Pekerjaan'], $this->data['pekerjaan']),
            new MonthlyJobReportSheet('Bahan', self::HEADINGS['Bahan'], $this->data['bahan']),
            new MonthlyJobReportSheet('Pembayaran', self::HEADINGS['Pembayaran'], $this->data['pembayaran']),
            new MonthlyJobReportSheet('Bahan Bersama', self::HEADINGS['Bahan Bersama'], $this->data['bahan_bersama'] ?? []),
        ];
    }
}
