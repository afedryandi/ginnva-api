<?php

namespace App\Services;

use App\Models\CustomerGroup;
use App\Models\FilmProduct;

/**
 * Harga jual Produk Film — INTERNAL Ginnva saja (tidak ditampilkan ke
 * publik/customer, per keputusan user 2026-09-10).
 *
 * Model harga: MATRIKS. Ekspor daftar harga Majoo (2026-09-10)
 * membuktikan `base_price × koefisien tunggal` tidak bisa mereproduksi
 * harga riil — rasio antar-ukuran beda tiap lini. Jadi:
 *   - `FilmProduct.base_price` = harga flat / dasar (produk yg harganya
 *     sama semua ukuran, mis. Panoramic)
 *   - `film_product_prices` (FilmProduct::prices) = harga spesifik per
 *     ukuran kendaraan (Platinum / Signature / PPF)
 *
 * priceFor(): kalau $customerGroupId diisi DAN produk ini punya harga
 * khusus utk grup itu (FilmProduct::groupPrices, audit Majoo f40) →
 * pakai itu, MENANG atas matriks ukuran & base_price (harga khusus SENGAJA
 * flat, bukan per-ukuran). Kalau tidak ada override: harga normal (baris
 * ukuran → fallback ke base_price), dikurangi diskon persen grup
 * (CustomerGroup::discount_percent) bila ada; null kalau semuanya kosong
 * (UI tampilkan "Belum diisi", bukan Rp 0 palsu).
 *
 * Tabel `price_rules` / menu "Koefisien Harga" DITINGGALKAN (di-hide
 * lagi) — digantikan matriks ini.
 */
class PriceCalculator
{
    public const VEHICLE_SIZES = ['S', 'M', 'L', 'XL', 'XXL'];

    /** Label tampilan tiap ukuran (sama dengan form Harga Jual per Ukuran Kendaraan di Produk). */
    public const VEHICLE_SIZE_LABELS = [
        'S' => 'S — City Car (Agya, Brio)',
        'M' => 'M — Sedan / Hatchback',
        'L' => 'L — SUV / MPV (Fortuner, Innova)',
        'XL' => 'XL — Large SUV / Van (Alphard)',
        'XXL' => 'XXL — Bus / Truck',
    ];

    public static function priceFor(FilmProduct $product, ?string $vehicleSize, ?int $customerGroupId = null): ?float
    {
        // Harga kaca film tidak disimpan di produk: ditentukan dari luas kaca tiap mobil lewat kalkulator Price List (keputusan pemilik 2026-12-02).
        if ($product->product_type === 'window_film') {
            return null;
        }

        if ($customerGroupId !== null) {
            $groupPrice = $product->groupPrices->firstWhere('customer_group_id', $customerGroupId);

            if ($groupPrice !== null) {
                return (float) $groupPrice->price;
            }
        }

        $normal = self::normalPrice($product, $vehicleSize);

        // Tanpa harga khusus produk: diskon persen grup (bila ada) dipotong dari harga normal menurut ukuran kendaraan.
        if ($customerGroupId !== null && $normal !== null) {
            $discount = (float) (CustomerGroup::query()->whereKey($customerGroupId)->value('discount_percent') ?? 0);

            if ($discount > 0) {
                return (float) round($normal * (1 - $discount / 100));
            }
        }

        return $normal;
    }

    /** Harga normal (tanpa grup): baris ukuran bila ada, selain itu harga dasar; null bila keduanya kosong. */
    private static function normalPrice(FilmProduct $product, ?string $vehicleSize): ?float
    {
        if ($vehicleSize !== null) {
            $row = $product->prices->firstWhere('vehicle_size', $vehicleSize);

            if ($row !== null) {
                return (float) $row->price;
            }
        }

        $base = (float) $product->base_price;

        return $base > 0 ? $base : null;
    }

    /**
     * Harga untuk kelima ukuran + harga flat.
     *
     * @return array{S: float|null, M: float|null, L: float|null, XL: float|null, XXL: float|null, flat: float|null}
     */
    public static function matrix(FilmProduct $product): array
    {
        $out = [];

        foreach (self::VEHICLE_SIZES as $size) {
            $row = $product->prices->firstWhere('vehicle_size', $size);
            $out[$size] = $row !== null ? (float) $row->price : null;
        }

        $base = (float) $product->base_price;
        $out['flat'] = $base > 0 ? $base : null;

        return $out;
    }

    /**
     * Apakah produk ini sudah punya harga (flat atau per ukuran)?
     */
    public static function isPriced(FilmProduct $product): bool
    {
        // Produk kaca film memang tanpa harga di sini (lihat priceFor), jadi tidak dihitung "belum berharga".
        if ($product->product_type === 'window_film') {
            return true;
        }

        return (float) $product->base_price > 0 || $product->prices->isNotEmpty();
    }
}
