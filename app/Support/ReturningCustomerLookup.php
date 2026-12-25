<?php

namespace App\Support;

use App\Models\Booking;
use App\Models\CustomerVehicle;
use App\Models\Spk;
use Illuminate\Database\Eloquent\Builder;

/**
 * Cari pelanggan lama dari riwayat booking, SPK, dan "Kendaraan Saya" di aplikasi, satu baris per mobil. Tidak ada data induk baru:
 * isian terbaru menang, dan yang kosong dilengkapi dari yang lebih lama. Akun yang sudah dihapus tidak ikut.
 */
class ReturningCustomerLookup
{
    private const FIELDS = ['customer_name', 'phone_number', 'vehicle_plate', 'vehicle_brand', 'vehicle_model', 'vehicle_variant', 'vehicle_color', 'vehicle_year', 'vehicle_size', 'vehicle_power'];

    private const PER_SOURCE = 100;

    private const LIMIT = 30;

    /**
     * @param  ?int  $storeId  Batasi riwayat booking dan SPK ke satu toko (null = semua toko).
     * @return list<array<string, mixed>> isian form booking ditambah `key` dan `last_at`
     */
    public static function search(string $term, ?int $storeId): array
    {
        $term = trim($term);

        if (mb_strlen($term) < 3) {
            return [];
        }

        $bookings = Booking::withoutGlobalScopes()
            ->when($storeId, fn (Builder $q) => $q->where('store_id', $storeId))
            ->where(fn (Builder $q) => $q->whereNull('customer_id')->orWhereHas('customer'))
            ->where(fn (Builder $q) => self::match($q, $term, 'customer_name', 'phone_number', 'vehicle_plate'))
            ->latest('created_at')->limit(self::PER_SOURCE)->get()
            ->map(fn (Booking $b) => ['last_at' => $b->created_at] + $b->only(self::FIELDS));

        $spks = Spk::withoutGlobalScopes()
            ->when($storeId, fn (Builder $q) => $q->where('store_id', $storeId))
            ->whereDoesntHave('booking.customer', fn (Builder $q) => $q->onlyTrashed())
            ->where(fn (Builder $q) => self::match($q, $term, 'customer_name', 'phone_number', 'vehicle_plate'))
            ->latest('created_at')->limit(self::PER_SOURCE)->get()
            ->map(fn (Spk $s) => ['last_at' => $s->created_at, 'vehicle_power' => null, 'vehicle_color' => null, 'vehicle_size' => null] + $s->only(self::FIELDS));

        $saved = CustomerVehicle::query()->whereHas('customer')->with('customer')
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $p) => self::match($p, $term, null, null, 'plate'))
                ->orWhereHas('customer', fn (Builder $c) => self::match($c, $term, 'name', 'phone_number', null)))
            ->latest('updated_at')->limit(self::PER_SOURCE)->get()
            ->map(fn (CustomerVehicle $v) => [
                'last_at' => $v->updated_at, 'customer_name' => $v->customer->name, 'phone_number' => $v->customer->phone_number,
                'vehicle_plate' => $v->plate, 'vehicle_brand' => $v->brand, 'vehicle_model' => $v->model, 'vehicle_variant' => $v->variant,
                'vehicle_color' => $v->color, 'vehicle_year' => $v->year, 'vehicle_size' => $v->size_category, 'vehicle_power' => $v->vehicle_power,
            ]);

        $rows = [];

        foreach (collect($bookings->all())->merge($spks->all())->merge($saved->all())->sortByDesc('last_at') as $entry) {
            $owner = PhoneNumber::digits($entry['phone_number'] ?? null) ?? mb_strtolower(trim((string) ($entry['customer_name'] ?? '')));
            $car = CustomerVehicle::normalizePlate((string) ($entry['vehicle_plate'] ?? ''))
                ?: mb_strtolower(trim(($entry['vehicle_brand'] ?? '') . ' ' . ($entry['vehicle_model'] ?? '')));
            $key = md5($owner . '|' . $car);

            if (! isset($rows[$key])) {
                $rows[$key] = $entry + ['key' => $key];

                continue;
            }

            foreach (self::FIELDS as $field) {
                if (blank($rows[$key][$field] ?? null)) {
                    $rows[$key][$field] = $entry[$field] ?? null;
                }
            }
        }

        $rows = array_slice(array_values($rows), 0, self::LIMIT);

        // Disimpan sebentar supaya baris yang dipilih bisa dibaca lagi (lihat find()).
        foreach ($rows as $row) {
            cache()->put(self::cacheKey($row['key']), $row, now()->addHour());
        }

        return $rows;
    }

    /** Baris hasil pencarian pengguna ini yang dipilih, atau null kalau sudah kedaluwarsa. */
    public static function find(?string $key): ?array
    {
        return $key ? cache()->get(self::cacheKey($key)) : null;
    }

    private static function cacheKey(string $key): string
    {
        return 'returning-customer:' . auth()->id() . ':' . $key;
    }

    /** "Budi — 081234567890 · B 1234 ABC Toyota Fortuner (terakhir 12 Nov 2026)" */
    public static function label(array $row): string
    {
        $who = implode(' — ', array_filter([$row['customer_name'] ?? null, $row['phone_number'] ?? null]));
        $car = trim(($row['vehicle_plate'] ?? '') . ' ' . VehicleFormat::name($row['vehicle_brand'] ?? null, $row['vehicle_model'] ?? null, $row['vehicle_variant'] ?? null));

        return $who . ' · ' . ($car ?: 'mobil belum diisi') . ' (terakhir ' . $row['last_at']->translatedFormat('d M Y') . ')';
    }

    /** Cocokkan nama, No. HP (0812, 62812, dan spasi/tanda hubung dianggap sama), atau plat (spasi diabaikan). */
    private static function match(Builder $query, string $term, ?string $name, ?string $phone, ?string $plate): void
    {
        $text = '%' . addcslashes($term, '%_\\') . '%';
        $digits = preg_replace('/\D/', '', $term);
        $compact = CustomerVehicle::normalizePlate($term);

        $query->whereRaw('1 = 0');

        if ($name) {
            $query->orWhere($name, 'like', $text);
        }

        if ($phone && strlen($digits) >= 4 && ! preg_match('/[A-Za-z]/', $term)) {
            $tail = preg_replace('/^(62|0)/', '', $digits);
            $query->orWhereRaw("REPLACE(REPLACE({$phone}, ' ', ''), '-', '') like ?", ['%' . $tail . '%']);
        }

        if ($plate && $compact !== '') {
            $query->orWhereRaw("REPLACE({$plate}, ' ', '') like ?", ['%' . $compact . '%']);
        }
    }
}
