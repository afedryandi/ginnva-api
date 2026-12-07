<?php

namespace App\Support;

use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Group;
use Filament\Infolists\Components\Grid as InfoGrid;
use Filament\Infolists\Components\Group as InfoGroup;

/**
 * Tata letak formulir 2:1: isian utama di kolom lebar (2/3), data pendukung di kolom sempit (1/3).
 * Di bawah breakpoint lg keduanya menumpuk. $full = bagian selebar penuh di bawahnya (mis. tab hak akses). Dipakai Invoice, Pelanggan, Supplier agar formulir panjang tidak terasa satu lajur.
 *
 * @return array<int, \Filament\Forms\Components\Component>
 */
class FormLayout
{
    public static function twoOne(array $main, array $aside, array $full = []): array
    {
        return [
            Grid::make(['default' => 1, 'lg' => 3])->columnSpanFull()->schema([
                Group::make()->columnSpan(['lg' => 2])->schema($main),
                Group::make()->columnSpan(['lg' => 1])->schema($aside),
            ]),
            ...$full,
        ];
    }

    /** Padanan twoOne() untuk infolist halaman Lihat. */
    public static function twoOneInfo(array $main, array $aside): array
    {
        return [
            InfoGrid::make(['default' => 1, 'lg' => 3])->columnSpanFull()->schema([
                InfoGroup::make()->columnSpan(['lg' => 2])->schema($main),
                InfoGroup::make()->columnSpan(['lg' => 1])->schema($aside),
            ]),
        ];
    }
}
