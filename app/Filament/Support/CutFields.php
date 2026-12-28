<?php

namespace App\Filament\Support;

use App\Support\WindowFilmCut;
use Filament\Forms;
use Filament\Tables;
use Illuminate\Support\HtmlString;

/** Isian ukuran potongan roll kaca film beserta gambarnya, dipakai Catat Pemakaian dan Pakai Potongan. */
class CutFields
{
    /**
     * @param  int|null  $sourceLength  null = dipotong dari roll
     * @return array<int, Forms\Components\Component>
     */
    public static function pieces(?int $sourceLength = null, int $sourceWidth = WindowFilmCut::ROLL_WIDTH_CM, bool $visible = true): array
    {
        return [
            Forms\Components\Repeater::make('pieces')
                ->label('Potongan yang Dipakai')
                ->helperText($sourceLength === null
                    ? "Lebar roll {$sourceWidth} cm. Potongan bersebelahan dihitung satu tarikan."
                    : "Sisa ini {$sourceLength} x {$sourceWidth} cm.")
                ->schema([
                    Forms\Components\TextInput::make('length_cm')->label('Panjang (arah gulungan)')->numeric()->integer()->required()->minValue(1)->maxValue($sourceLength ?? 3000)->suffix('cm')->live(onBlur: true),
                    Forms\Components\TextInput::make('width_cm')->label('Lebar')->numeric()->integer()->required()->minValue(1)->maxValue($sourceWidth)->suffix('cm')->live(onBlur: true),
                ])
                ->columns(2)
                ->defaultItems(1)
                ->minItems(1)
                ->maxItems(WindowFilmCut::MAX_PIECES)
                ->addActionLabel('Tambah potongan')
                ->reorderable(false)
                ->live()
                ->visible($visible),

            Forms\Components\Placeholder::make('cut_preview')
                ->label('Gambar')
                ->visible($visible)
                ->content(function (Forms\Get $get) use ($sourceLength, $sourceWidth) {
                    try {
                        $layout = WindowFilmCut::plan(array_values($get('pieces') ?? []), $sourceLength, $sourceWidth);
                    } catch (\InvalidArgumentException $e) {
                        return $e->getMessage();
                    }

                    return new HtmlString(view('filament.window-film-cut', ['layout' => $layout])->render());
                }),
        ];
    }

    /** Aksi tabel "Lihat Gambar": $layout(record) mengembalikan susunan potongan atau null. */
    public static function viewAction(\Closure $layout): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('view_cut')
            ->label('Lihat Gambar')
            ->icon('heroicon-o-photo')
            ->color('gray')
            ->visible(fn ($record) => ! empty($layout($record)))
            ->modalContent(fn ($record) => view('filament.window-film-cut', ['layout' => $layout($record)]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Tutup');
    }
}
