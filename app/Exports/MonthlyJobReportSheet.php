<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** Satu sheet laporan bulanan: judul, judul kolom, dan baris (kolom kosong tampil sebagai sel kosong). */
class MonthlyJobReportSheet implements FromArray, WithHeadings, WithTitle, ShouldAutoSize, WithStyles
{
    /** @param list<string> $headings @param list<array<string, mixed>> $rows */
    public function __construct(private readonly string $title, private readonly array $headings, private readonly array $rows)
    {
    }

    public function array(): array
    {
        return array_map(fn (array $row) => array_map(fn (string $heading) => $row[$heading] ?? null, $this->headings), $this->rows);
    }

    public function headings(): array
    {
        return $this->headings;
    }

    public function title(): string
    {
        return $this->title;
    }

    public function styles(Worksheet $sheet): array
    {
        return [1 => ['font' => ['bold' => true]]];
    }
}
