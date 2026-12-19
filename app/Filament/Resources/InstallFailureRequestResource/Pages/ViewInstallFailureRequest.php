<?php

namespace App\Filament\Resources\InstallFailureRequestResource\Pages;

use App\Filament\Resources\InstallFailureRequestResource;
use App\Models\InstallFailureRequest;
use App\Support\SensitiveFiles;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Resources\Pages\ViewRecord;

class ViewInstallFailureRequest extends ViewRecord
{
    protected static string $resource = InstallFailureRequestResource::class;

    public function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            TextEntry::make('part')->label('Bagian yang Gagal'),
            TextEntry::make('cause')->label('Penyebab')->formatStateUsing(fn (string $state) => InstallFailureRequest::CAUSES[$state] ?? $state),
            TextEntry::make('cause_note')->label('Keterangan')->placeholder('—')->columnSpanFull(),
            TextEntry::make('spk.spk_number')->label('SPK')->placeholder('—'),
            TextEntry::make('booking.booking_number')->label('Booking')->placeholder('—'),
            TextEntry::make('requester.name')->label('Pengaju'),
            TextEntry::make('responsible.name')->label('Penanggung Jawab')->placeholder('—'),
            TextEntry::make('status')->label('Status'),
            TextEntry::make('photo')->label('Foto Bukti')->placeholder('—')
                ->formatStateUsing(fn ($state) => filled($state) ? 'Buka foto' : '—')
                ->url(fn (InstallFailureRequest $record) => SensitiveFiles::url($record->photo), shouldOpenInNewTab: true),
            TextEntry::make('verified_at')->label('Diverifikasi')->dateTime('d M Y, H:i')->placeholder('—'),
            TextEntry::make('approved_at')->label('Disetujui')->dateTime('d M Y, H:i')->placeholder('—'),
            TextEntry::make('reject_reason')->label('Alasan Penolakan')->placeholder('—')->columnSpanFull(),
        ]);
    }
}
