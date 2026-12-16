<?php

namespace App\Filament\Resources\BookingResource\Pages;

use App\Filament\Resources\BookingResource;
use App\Filament\Resources\BookingResource\Pages\Concerns\HasRescheduleRequestActions;
use App\Filament\Resources\SpkResource;
use App\Models\Booking;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class EditBooking extends EditRecord
{
    use HasRescheduleRequestActions;

    protected static string $resource = BookingResource::class;

    // Tombol Simpan dan Batal menempel di bawah layar saat form panjang digulir, sama dengan halaman Buat.
    public static bool $formActionsAreSticky = true;

    // Judul = nomor booking dan subjudul = siapa, plat, toko (sama dengan halaman Lihat), bukan "Ubah Booking" yang mengulang breadcrumb.
    public function getTitle(): string
    {
        return $this->record->booking_number ?: parent::getTitle();
    }

    public function getSubheading(): ?string
    {
        return collect([$this->record->display_customer_name, $this->record->vehicle_plate, $this->record->store?->name])
            ->filter()
            ->implode(' · ') ?: null;
    }

    /**
     * Sama tombol dengan ViewBooking -- lihat catatan di sana. Booking
     * bisa dibuka langsung ke halaman Edit (bukan cuma lewat View
     * dulu), jadi tombolnya perlu ada di kedua halaman.
     */
    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('lihatSpk')
                ->label('Lihat SPK')
                ->icon('heroicon-o-clipboard-document-check')
                ->color('gray')
                ->visible(fn () => $this->record->spk !== null)
                ->url(fn () => $this->record->spk ? SpkResource::getUrl('edit', ['record' => $this->record->spk]) : null),
            Actions\Action::make('saranInstaller')
                ->label('Saran Installer')
                ->icon('heroicon-o-light-bulb')
                ->color('gray')
                ->visible(fn () => ! in_array($this->record->status, ['completed', 'cancelled'], true))
                ->modalHeading('Saran installer')
                ->modalDescription('Hanya saran dari keterampilan, kehadiran, dan beban kerja di tanggal booking. Penugasan tetap dipilih di kolom Installer Bertugas.')
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Tutup')
                ->modalContent(function () {
                    $labels = \App\Models\TechnicianServiceRate::SERVICE_TYPE_LABELS;
                    $rows = app(\App\Services\InstallerSkillService::class)->suggestFor($this->record);

                    if ($rows->isEmpty()) {
                        return new \Illuminate\Support\HtmlString('<p>Tidak ada installer yang masuk kerja pada tanggal ini.</p>');
                    }

                    $html = $rows->map(function (array $row) use ($labels) {
                        $detail = ! $row['assessed']
                            ? 'Keterampilan belum dinilai'
                            : ($row['full'] ? 'Mandiri di semua layanan booking' : 'Mandiri: ' . (collect($row['covered'])->map(fn ($k) => $labels[$k])->implode(', ') ?: 'belum ada') . '; belum: ' . collect($row['missing'])->map(fn ($k) => $labels[$k])->implode(', '));
                        $jobs = $row['jobs'] > 0 ? " &middot; {$row['jobs']} job lain pada tanggal itu" : '';

                        return '<li style="margin-bottom:.5rem"><strong>' . e($row['user']->name) . '</strong><br><span style="font-size:.85em;opacity:.8">' . e($detail) . $jobs . '</span></li>';
                    })->implode('');

                    return new \Illuminate\Support\HtmlString('<ol style="list-style:decimal;padding-left:1.25rem">' . $html . '</ol>');
                }),
            ...$this->bookingInvoiceActions(),
            ...$this->rescheduleRequestActions(),
            ...$this->cancellationRequestActions(),
        ];
    }

    /**
     * Form sudah ->disabled() total di BookingResource::form() begitu
     * status booking 'completed'/'cancelled', tapi tombol Simpan sendiri
     * tidak otomatis ikut hilang — sembunyikan juga di sini supaya tidak
     * ada tombol aktif yang percuma (submit form yang semua fieldnya
     * disabled tetap kirim data lama, jadi secara teknis tidak merusak,
     * tapi membingungkan kalau tombolnya masih terlihat bisa diklik).
     * Ditemukan & diperbaiki 2026-08-29.
     */
    protected function getFormActions(): array
    {
        if (in_array($this->record->status, ['completed', 'cancelled'], true)) {
            return [];
        }

        return parent::getFormActions();
    }

    // Watcher (direksi) SEBELUM disimpan — ditangkap di
    // mutateFormDataBeforeSave() (dipanggil SEBELUM Filament sinkron
    // relasi many-to-many) supaya afterSave() bisa diff "siapa yang
    // BARU ditambahkan" vs yang sudah lama, cuma watcher baru yang perlu
    // dikirimi email pemberitahuan.
    private array $existingWatcherIds = [];

    /**
     * Validasi kapasitas DIJALANKAN DI SINI (bukan di beforeSave()) supaya
     * kerja langsung dari parameter $data yang dijamin akurat (nilai yang
     * BARU DISUBMIT staff) — SEBELUMNYA pakai $this->data di beforeSave(),
     * yang ternyata TIDAK bisa diandalkan mencerminkan submit terbaru
     * (bug: validasi selalu ke-skip diam-diam, booking 'confirmed' yang
     * bentrok kapasitas tetap lolos tersimpan tanpa pernah ditolak).
     * Record yang sedang diedit dikecualikan dari hitungan kapasitas
     * (bukan "nambah 1 booking baru", cuma mengevaluasi ulang dirinya
     * sendiri).
     *
     * Redesain 2026-09-25 — TIDAK ADA LAGI 'capacities' yang ditangkap/
     * dibuang di sini: kapasitas sekarang dibaca otomatis dari
     * Booking::capacityForDate(), bukan lagi diisi manual staff tiap
     * submit (yang sebelumnya rawan salah/tidak konsisten antar staff).
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        // Field store_id di form ->disabled() untuk non-super-admin —
        // TIDAK ikut ter-submit kecuali eksplisit dehydrated(true), jadi
        // $data['store_id'] tidak ada sama sekali saat Store Manager
        // menyimpan (crash "Undefined array key store_id" begitu status
        // confirmed, baris di bawah butuh nilainya). Kembalikan dari
        // $this->record (toko booking ini sendiri, bukan bisa diubah
        // Store Manager) — sama pola dengan CreateBooking::
        // mutateFormDataBeforeCreate(). Ditemukan lewat testing manual
        // live 2026-08-31.
        $user = auth()->user();
        if ($user && ! $user->isFullAccess()) {
            $data['store_id'] = $this->record->store_id;
        }

        // Booking terkonfirmasi: data inti terkunci. Form sudah menonaktifkan kolomnya; ini penjaga sisi server terhadap kiriman
        // yang diubah. Akses penuh boleh membuka kunci dengan alasan wajib yang dicatat di Histori Aktivitas.
        if ($this->record->status === 'confirmed') {
            $unlocked = (bool) ($this->data['core_unlocked'] ?? false) && $user?->isFullAccess();

            if ($unlocked) {
                activity('booking')
                    ->performedOn($this->record)
                    ->causedBy($user)
                    ->withProperties(['alasan' => (string) ($this->data['unlock_reason'] ?? '')])
                    ->log('Kunci data booking dibuka: ' . (string) ($this->data['unlock_reason'] ?? ''));
            } else {
                foreach (BookingResource::CORE_LOCKED_FIELDS as $field) {
                    $value = $this->record->{$field};
                    $data[$field] = $value instanceof \Carbon\CarbonInterface ? $value->format('Y-m-d') : $value;
                }
            }
        }

        $this->existingWatcherIds = $this->record->watchers()->pluck('users.id')->all();

        // Pengajuan jadwal ulang pelanggan harus diputuskan dulu sebelum booking dikonfirmasi (konfirmasi mengunci tanggal di kalender toko).
        if (($data['status'] ?? null) === 'confirmed' && $this->record->status === 'pending'
            && $this->record->rescheduleRequests()->where('status', 'pending')->exists()) {
            Notification::make()->title('Ada pengajuan jadwal ulang')->body(Booking::PENDING_RESCHEDULE_BLOCKS_CONFIRM)->danger()->persistent()->send();

            throw new Halt();
        }

        // Layanan ringan (Fase 2): cek slot jam, bukan kapasitas harian berat. Penanda produk diambil dari data form
        // dilengkapi atribut tersimpan (form bisa tidak memuat semuanya).
        $flagSource = array_merge($this->record->only(array_values(\App\Models\BookingServiceType::FLAGS)), $data);

        if (($data['status'] ?? null) === 'confirmed' && Booking::flagsAreLightOnly($flagSource)
            && ($problem = Booking::lightSlotProblem((int) $data['store_id'], Carbon::parse($data['preferred_date']), $data['preferred_time'] ?? null, $this->record->id, false, false))) {
            Notification::make()->title('Jam layanan ringan penuh')->body($problem)->danger()->persistent()->send();

            throw new Halt();
        }

        if (($data['status'] ?? null) === 'confirmed' && ! Booking::flagsAreLightOnly($flagSource)) {
            $durationDays = max(1, (int) ($data['duration_days'] ?? 1));

            $fullDates = Booking::fullDatesInRange(
                (int) $data['store_id'],
                Carbon::parse($data['preferred_date']),
                $durationDays,
                excludeBookingId: $this->record->id,
            );

            if (! empty($fullDates)) {
                Notification::make()
                    ->title('Kapasitas instalasi penuh')
                    ->body('Tanggal berikut sudah mencapai kapasitas maksimal toko: ' . implode(', ', $fullDates) . '. Pilih tanggal lain, sesuaikan kapasitas lewat Kalender Kapasitas, atau ubah status booking lain yang bentrok dulu.')
                    ->danger()
                    ->persistent()
                    ->send();

                throw new Halt();
            }
        }

        return $data;
    }

    /**
     * Cek kapasitas ULANG di dalam transaction + lock toko (diperbaiki
     * 2026-10-02) -- pengecekan di mutateFormDataBeforeSave() di atas
     * berjalan terpisah dari penyimpanan tanpa lock, jadi dua staff yang
     * menyimpan booking confirmed berbeda bersamaan bisa sama-sama lolos.
     * Cek di atas dipertahankan untuk umpan balik cepat; ini penjaga
     * yang sebenarnya.
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        // Kategori booking tidak ditulis langsung: BookingCategoryService menegakkan peran, pembayaran, dan status selesai.
        $category = $data['booking_category'] ?? null;
        unset($data['booking_category']);

        if ($category !== null && $category !== $record->booking_category) {
            try {
                app(\App\Services\BookingCategoryService::class)->change($record, $category, auth()->user());
                $record->refresh();
            } catch (\RuntimeException $e) {
                Notification::make()->title('Kategori tidak bisa diubah')->body($e->getMessage())->danger()->persistent()->send();

                throw new Halt();
            }
        }

        try {
            return $this->updateInTransaction($record, $data);
        } catch (\DomainException $e) {
            // Status booking sudah berubah dari jalur lain (mis. mobile) sejak
            // form ini dibuka -- tampilkan pesan, bukan halaman error 500.
            Notification::make()
                ->title('Booking tidak bisa disimpan')
                ->body($e->getMessage() . ' Muat ulang halaman untuk melihat status terbaru.')
                ->danger()
                ->persistent()
                ->send();

            throw new Halt();
        }
    }

    private function updateInTransaction(Model $record, array $data): Model
    {
        // Bukan kolom booking -- diambil dulu supaya tidak ikut ter-update.
        $rescheduleReason = $data['reschedule_reason'] ?? null;
        $formVersion = $data['form_version'] ?? null;
        unset($data['reschedule_reason'], $data['form_version']);

        return DB::transaction(function () use ($record, $data, $rescheduleReason, $formVersion) {
            // Kunci baris booking DULU, baru toko -- urutan sama dengan jalur
            // mobile (confirm/reschedule) supaya tidak deadlock. Hasil lock
            // DIPAKAI (2026-10-03): kalau status/tanggal sudah diubah jalur
            // lain sejak form dibuka, simpan ditolak supaya tidak menimpa.
            $fresh = Booking::whereKey($record->id)->lockForUpdate()->first();

            // Token versi (updated_at saat form DIBUKA) -- membandingkan dengan
            // $record tidak berguna karena Livewire memuat ulang $record tiap
            // request (2026-10-03).
            $stale = $formVersion !== null && (int) $formVersion !== (int) $fresh->updated_at?->timestamp;

            if ($stale
                || $fresh->status !== $record->status
                || $fresh->preferred_date?->toDateString() !== $record->preferred_date?->toDateString()) {
                Notification::make()
                    ->title('Booking sudah berubah')
                    ->body('Status atau jadwal booking ini baru saja diubah dari tempat lain. Muat ulang halaman lalu ulangi perubahannya.')
                    ->danger()
                    ->persistent()
                    ->send();

                throw new Halt();
            }

            // Selesai hanya setelah Quality Check (sama dengan API mobile).
            if (($data['status'] ?? null) === 'completed' && $fresh->status !== 'completed' && ($blocker = $fresh->completionBlocker())) {
                Notification::make()
                    ->title('Booking belum bisa diselesaikan')
                    ->body($blocker)
                    ->danger()
                    ->persistent()
                    ->send();

                throw new Halt();
            }

            $newDate = Carbon::parse($data['preferred_date'] ?? $fresh->preferred_date)->startOfDay();
            $dateChanged = ! $newDate->equalTo($fresh->preferred_date->copy()->startOfDay());

            // Ganti tanggal lewat form memakai aturan jadwal ulang yang SAMA
            // dengan mobile (toko tutup/diblokir, pengerjaan sudah mulai,
            // tanggal lampau, kapasitas, sinkron maintenance, tutup pengajuan
            // customer, push) -- 2026-10-03.
            // Booking selesai/batal: tanggal tidak boleh diubah sama sekali.
            if ($dateChanged && in_array($fresh->status, ['completed', 'cancelled'], true)) {
                Notification::make()
                    ->title('Tanggal tidak bisa diubah')
                    ->body('Booking yang sudah selesai atau dibatalkan tidak bisa dijadwal ulang.')
                    ->danger()
                    ->persistent()
                    ->send();

                throw new Halt();
            }

            if ($dateChanged && $fresh->status === 'confirmed' && blank($rescheduleReason)) {
                Notification::make()
                    ->title('Alasan pindah jadwal wajib diisi')
                    ->body('Booking yang sudah dikonfirmasi: isi "Alasan Pindah Jadwal", akan dikirim ke pelanggan.')
                    ->danger()
                    ->persistent()
                    ->send();

                throw new Halt();
            }

            if ($dateChanged && in_array($fresh->status, ['pending', 'confirmed'], true)) {
                try {
                    app(\App\Services\BookingRescheduleService::class)->apply($fresh, $newDate, auth()->id(), null, $rescheduleReason);
                } catch (\RuntimeException $e) {
                    Notification::make()
                        ->title('Jadwal tidak bisa diubah')
                        ->body($e->getMessage())
                        ->danger()
                        ->persistent()
                        ->send();

                    throw new Halt();
                }
                $record->refresh();
            }

            $becomesConfirmed = ($data['status'] ?? null) === 'confirmed'
                && ($fresh->status !== 'confirmed' || $dateChanged);

            // Tanggal lampau tidak boleh dikonfirmasi (sama dengan jalur mobile).
            if ($becomesConfirmed && $newDate->lt(today())) {
                Notification::make()
                    ->title('Tanggal sudah lewat')
                    ->body('Booking dengan tanggal yang sudah lewat tidak bisa dikonfirmasi. Ubah tanggalnya dulu.')
                    ->danger()
                    ->persistent()
                    ->send();

                throw new Halt();
            }

            $flagSource = array_merge($record->only(array_values(\App\Models\BookingServiceType::FLAGS)), $data);

            if (($data['status'] ?? null) === 'confirmed' && Booking::flagsAreLightOnly($flagSource)
                && ($problem = Booking::lightSlotProblem((int) ($data['store_id'] ?? $record->store_id), Carbon::parse($data['preferred_date'] ?? $record->preferred_date), $data['preferred_time'] ?? $record->preferred_time, $record->id, true, false))) {
                Notification::make()->title('Jam layanan ringan penuh')->body($problem)->danger()->persistent()->send();

                throw new Halt();
            }

            if (($data['status'] ?? null) === 'confirmed' && ! Booking::flagsAreLightOnly($flagSource)) {
                $fullDates = Booking::fullDatesInRangeLocked(
                    (int) ($data['store_id'] ?? $record->store_id),
                    Carbon::parse($data['preferred_date'] ?? $record->preferred_date),
                    max(1, (int) ($data['duration_days'] ?? $record->duration_days ?? 1)),
                    excludeBookingId: $record->id,
                );

                if (! empty($fullDates)) {
                    Notification::make()
                        ->title('Kapasitas instalasi penuh')
                        ->body('Tanggal berikut sudah mencapai kapasitas maksimal toko: ' . implode(', ', $fullDates) . '.')
                        ->danger()
                        ->persistent()
                        ->send();

                    throw new Halt();
                }
            }

            return parent::handleRecordUpdate($record, $data);
        });
    }

    /**
     * Diff watcher lama (ditangkap mutateFormDataBeforeSave() sebelum
     * sinkron relasi) vs watcher setelah disimpan — cuma yang BENAR-BENAR
     * BARU yang dikirimi email, watcher yang sudah lama ada tidak perlu
     * dapat notifikasi ulang tiap kali booking-nya diedit untuk hal lain.
     */
    protected function afterSave(): void
    {
        // Produk utama (film_product_id) mengikuti produk pertama di daftar Produk per Bagian.
        BookingResource::syncMainProduct($this->record);

        // Halaman Edit tetap terbuka setelah simpan: token versi harus ikut
        // diperbarui, kalau tidak simpan berikutnya ditolak "sudah berubah".
        $this->record->refresh();
        $this->data['form_version'] = $this->record->updated_at?->timestamp;

        $newWatcherIds = $this->record->watchers()->pluck('users.id')->all();
        $addedIds = array_diff($newWatcherIds, $this->existingWatcherIds);

        BookingResource::notifyNewWatchers($this->record, $addedIds, auth()->user()?->name ?? 'Admin');

        // Peringatan ketersediaan installer (hanya informasi; booking sudah tersimpan).
        try {
            if ($warning = $this->record->installerShortageWarning()) {
                \Filament\Notifications\Notification::make()->title('Installer mungkin kurang')->body($warning)->warning()->persistent()->send();
            }

            if ($skillWarnings = $this->record->installerSkillWarnings()) {
                \Filament\Notifications\Notification::make()->title('Keterampilan installer')->body(implode(' ', $skillWarnings))->warning()->persistent()->send();
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Lebar penuh seperti halaman Buat: batas 3xl (dari era form satu kolom) menjepit tata letak 2:1 dan membuat judul serta tombol kepala halaman menumpuk. */
    public function getMaxContentWidth(): \Filament\Support\Enums\MaxWidth|string|null
    {
        return \Filament\Support\Enums\MaxWidth::SevenExtraLarge;
    }
}
