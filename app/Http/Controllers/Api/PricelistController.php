<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FilmProduct;
use App\Services\PriceCalculator;
use App\Services\PricelistDataService;
use App\Services\PricelistTokenService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * API untuk kalkulator "Price List Kaca Film" (dipakai tim sales internal
 * & dealer lewat halaman kalkulator terpisah di ginnva-web). TIDAK
 * berhubungan dengan sistem auth staff Ginnva (User/Sanctum) — login
 * pakai 1 akun BERSAMA (username+password di .env, lihat PRICELIST_USERNAME/
 * PRICELIST_PASSWORD), bukan identitas per-orang. Kalau ada staff resign,
 * admin ganti password ini di .env supaya akses lama otomatis tidak
 * berlaku lagi (sesi lama tetap jalan sampai token-nya kedaluwarsa 8 jam,
 * TIDAK langsung dicabut -- lihat PricelistTokenService, stateless jadi
 * tidak ada mekanisme revoke paksa per-token). Data harga/ukuran tetap
 * dibaca live dari Google Sheet yang dikelola owner.
 */
class PricelistController extends Controller
{
    public function __construct(
        private PricelistTokenService $tokens,
        private PricelistDataService $data,
    ) {
    }

    /**
     * POST /api/pricelist/login
     * Body: { username: string, password: string }
     */
    public function login(Request $request)
    {
        $request->validate([
            'username' => 'required|string',
            'password' => 'required|string',
        ]);

        $validUsername = (string) config('services.google_pricelist.username');
        $validPassword = (string) config('services.google_pricelist.password');

        // hash_equals() dua kali (username & password terpisah) supaya
        // waktu perbandingan tidak bocorin informasi lewat timing attack
        // -- meski threat model fitur ini rendah (1 akun bersama internal/
        // dealer), tetap murah utk dilakukan benar sejak awal.
        $usernameMatches = $validUsername !== '' && hash_equals($validUsername, (string) $request->input('username'));
        $passwordMatches = $validPassword !== '' && hash_equals($validPassword, (string) $request->input('password'));

        if (! $usernameMatches || ! $passwordMatches) {
            return response()->json([
                'success' => false,
                'message' => 'Username atau password salah.',
            ], 401);
        }

        return response()->json([
            'success' => true,
            'token' => $this->tokens->issue(),
        ]);
    }

    /**
     * GET /api/pricelist/brands
     */
    public function brands()
    {
        return $this->withSheetsErrorHandling(fn () => response()->json([
            'success' => true,
            'data' => $this->data->getBrands(),
        ]));
    }

    /**
     * GET /api/pricelist/models?brand=...
     */
    public function models(Request $request)
    {
        $request->validate([
            'brand' => 'required|string',
        ]);

        return $this->withSheetsErrorHandling(fn () => response()->json([
            'success' => true,
            'data' => $this->data->getModels($request->query('brand')),
        ]));
    }

    /**
     * GET /api/pricelist/car?brand=...&tipe=...
     */
    public function car(Request $request)
    {
        $request->validate([
            'brand' => 'required|string',
            'tipe' => 'required|string',
        ]);

        return $this->withSheetsErrorHandling(function () use ($request) {
            $sqm = $this->data->getCarSqm($request->query('brand'), $request->query('tipe'));

            if ($sqm === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Data ukuran untuk mobil ini tidak ditemukan.',
                ], 404);
            }

            return response()->json([
                'success' => true,
                'data' => $sqm,
            ]);
        });
    }

    /**
     * GET /api/pricelist/prices
     */
    public function prices()
    {
        return $this->withSheetsErrorHandling(fn () => response()->json([
            'success' => true,
            'data' => $this->data->getHargaMap(),
        ]));
    }

    /**
     * POST /api/pricelist/invoice
     * Body: { brand, tipe, produk: {depan, samping, belakang, sunroof}, diskon }
     *
     * Membuat invoice DRAF di panel dari isian kalkulator (2026-12-01). Yang dikirim hanya pilihan: luas dan harga dihitung ulang di sini dari
     * sumber yang sama dengan kalkulator, jadi angka tidak bisa diubah dari browser. Satu baris per posisi kaca (jumlah 1, harga = luas x harga per
     * m2 seperti di layar). Masuk ke toko quotation (Ginnva House) dengan nama pelanggan sementara; staf melengkapinya, menerbitkan, dan mencetak
     * dari menu Invoice.
     */
    public function createInvoice(Request $request)
    {
        $request->validate([
            'brand' => 'required|string|max:120',
            'tipe' => 'required|string|max:160',
            'produk' => 'required|array',
            'produk.depan' => 'nullable|string|max:20',
            'produk.samping' => 'nullable|string|max:20',
            'produk.belakang' => 'nullable|string|max:20',
            'produk.sunroof' => 'nullable|string|max:20',
            'diskon' => 'nullable|numeric|min:0|max:100',
            'booking_number' => 'nullable|string|max:40',
        ]);

        return $this->withSheetsErrorHandling(function () use ($request) {
            $brand = trim((string) $request->input('brand'));
            $tipe = trim((string) $request->input('tipe'));
            $sqm = $this->data->getCarSqm($brand, $tipe);

            if ($sqm === null) {
                return response()->json(['success' => false, 'message' => 'Data ukuran untuk mobil ini tidak ditemukan.'], 404);
            }

            $harga = $this->data->getHargaMap();
            $positions = ['depan' => ['Depan', 'sqmDepan'], 'samping' => ['Samping', 'sqmSamping'], 'belakang' => ['Belakang', 'sqmBelakang'], 'sunroof' => ['Sun Roof', 'sqmSunroof']];
            $items = [];

            foreach ($positions as $key => [$label, $sqmKey]) {
                $product = trim((string) $request->input("produk.{$key}", ''));
                // Kaca depan bisa punya ukuran sendiri per produk (lihat PricelistDataService::getCarSqm).
                $area = (float) (($key === 'depan' ? ($sqm['depanVarian'][$product]['sqmDepan'] ?? null) : null) ?? $sqm[$sqmKey] ?? 0);

                if ($product === '' || $area <= 0) {
                    continue;
                }

                if (! isset($harga[$product])) {
                    return response()->json(['success' => false, 'message' => "Produk {$product} tidak ada di daftar harga."], 422);
                }

                $perSqm = (float) $harga[$product];

                $items[] = [
                    'film_product_id' => null,
                    'service_type' => 'kaca_film',
                    'name' => "Kaca Film {$label} — {$product}",
                    'quantity' => 1,
                    'unit' => 'Unit',
                    'price' => round($area * $perSqm),
                    'discount_percent' => 0,
                    'note' => rtrim(rtrim(number_format($area, 3, ',', '.'), '0'), ',') . ' m² × Rp' . number_format($perSqm, 0, ',', '.') . '/m²',
                ];
            }

            if ($items === []) {
                return response()->json(['success' => false, 'message' => 'Pilih produk dulu sampai harga muncul.'], 422);
            }

            $discount = (float) $request->input('diskon', 0);
            $vehicleName = \App\Support\VehicleFormat::name($brand, $tipe);
            $bookingNumber = trim((string) $request->input('booking_number', ''));

            if ($bookingNumber !== '') {
                return $this->attachToBooking($bookingNumber, $items, $discount, $vehicleName, 'kaca_film');
            }

            return $this->createDraft($items, $discount, $vehicleName);
        });
    }

    /** Invoice draf tanpa booking: toko quotation, nama pelanggan sementara. */
    private function createDraft(array $items, float $discount, ?string $vehicleName, array $extra = [])
    {
        $store = \App\Models\Store::forQuotations();

        if (! $store) {
            return response()->json(['success' => false, 'message' => 'Toko untuk invoice belum diatur. Hubungi admin Ginnva.'], 500);
        }

        $invoice = app(\App\Services\InvoiceService::class)->create(array_merge([
            'store_id' => $store->id,
            'customer_name' => 'Pelanggan Price List',
            // Mobil dari kalkulator; plat nomor diisi staf di panel.
            'vehicle_name' => $vehicleName,
            'issue_date' => now()->toDateString(),
            'transaction_discount_type' => $discount > 0 ? 'percent' : null,
            'transaction_discount_value' => $discount,
        ], $extra), $items, null, 'draft');

        return response()->json([
            'success' => true,
            'data' => ['invoice_number' => $invoice->invoice_number, 'total' => (float) $invoice->total],
        ], 201);
    }

    /**
     * GET /api/pricelist/ppf
     * Produk PPF aktif beserta harga per ukuran mobil (menu Produk di panel). Produk tanpa harga sama sekali tidak ditampilkan.
     */
    public function ppf()
    {
        $products = FilmProduct::query()->where('product_type', 'ppf')->where('is_active', true)->with(['prices', 'groupPrices'])->orderBy('name')->get()
            ->map(function (FilmProduct $product) {
                $prices = [];

                foreach (PriceCalculator::VEHICLE_SIZES as $size) {
                    $prices[$size] = PriceCalculator::priceFor($product, $size);
                }

                return ['id' => $product->id, 'name' => $product->name, 'prices' => $prices];
            })
            ->filter(fn (array $p) => array_filter($p['prices']) !== [])
            ->values();

        $sizes = collect(PriceCalculator::VEHICLE_SIZE_LABELS)->map(fn (string $label, string $key) => ['key' => $key, 'label' => $label])->values();

        return response()->json(['success' => true, 'data' => [
            'sizes' => $sizes,
            'products' => $products,
            'parts' => config('ppf.parts'),
            'part_multiplier' => config('ppf.part_multiplier'),
        ]]);
    }

    /**
     * POST /api/pricelist/invoice-ppf
     * Body: { film_product_id, vehicle_size, parts?, diskon?, booking_number?, brand?, tipe? }. Harga dihitung di sini dari Produk, bukan dari browser.
     * parts kosong = Full Body; diisi = satu baris per part (config/ppf.php).
     */
    public function createPpfInvoice(Request $request)
    {
        $data = $request->validate([
            'film_product_id' => 'required|integer',
            'vehicle_size' => 'required|in:' . implode(',', PriceCalculator::VEHICLE_SIZES),
            'brand' => 'nullable|string|max:120',
            'tipe' => 'nullable|string|max:160',
            'diskon' => 'nullable|numeric|min:0|max:100',
            'booking_number' => 'nullable|string|max:40',
            'parts' => 'nullable|array',
            'parts.*' => ['string', 'distinct', 'in:' . implode(',', array_column(config('ppf.parts'), 'key'))],
        ]);

        $product = FilmProduct::query()->where('product_type', 'ppf')->where('is_active', true)->with(['prices', 'groupPrices'])->find($data['film_product_id']);
        $price = $product ? PriceCalculator::priceFor($product, $data['vehicle_size']) : null;

        if (! $price) {
            return response()->json(['success' => false, 'message' => 'Harga PPF untuk produk dan ukuran ini belum diisi.'], 422);
        }

        $line = fn (string $name, float $price) => [
            'film_product_id' => $product->id,
            'service_type' => 'ppf',
            'name' => $name,
            'quantity' => 1,
            'unit' => 'Unit',
            'price' => $price,
            'discount_percent' => 0,
            'note' => "Ukuran mobil {$data['vehicle_size']}",
        ];

        $chosen = $data['parts'] ?? [];

        $items = $chosen === []
            ? [$line("PPF — {$product->name}", $price)]
            : collect(config('ppf.parts'))
                ->filter(fn (array $part) => in_array($part['key'], $chosen, true))
                ->map(fn (array $part) => $line("PPF — {$product->name} — {$part['name']}", round($price * config('ppf.part_multiplier') * $part['percent'] / 100)))
                ->values()->all();

        $discount = (float) ($data['diskon'] ?? 0);
        $vehicleName = filled($data['brand'] ?? null) ? \App\Support\VehicleFormat::name($data['brand'], (string) ($data['tipe'] ?? '')) : null;
        $bookingNumber = trim((string) ($data['booking_number'] ?? ''));

        if ($bookingNumber !== '') {
            return $this->attachToBooking($bookingNumber, $items, $discount, $vehicleName, 'ppf');
        }

        return $this->createDraft($items, $discount, $vehicleName, ['vehicle_size' => $data['vehicle_size']]);
    }

    /**
     * Harga dari price list ditempelkan ke invoice DRAF milik sebuah booking (2026-12-02). Hanya baris layanan yang dikirim ($serviceType: kaca film
     * atau PPF) yang diganti; baris layanan lain dan data pelanggan di invoice tetap. Belum ada invoice aktif = dibuat dari isian booking. Invoice yang sudah
     * terbit tidak disentuh dari sini (kalkulator dipakai bersama tim sales); ubahnya lewat admin panel.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function attachToBooking(string $bookingNumber, array $items, float $discount, ?string $vehicleName, string $serviceType)
    {
        $booking = \App\Models\Booking::withoutGlobalScopes()->where('booking_number', $bookingNumber)->first();

        if (! $booking) {
            return response()->json(['success' => false, 'message' => "Booking {$bookingNumber} tidak ditemukan. Periksa nomor bookingnya."], 404);
        }

        if (in_array($booking->status, ['cancelled', 'completed'], true)) {
            return response()->json(['success' => false, 'message' => "Booking {$bookingNumber} sudah " . ($booking->status === 'cancelled' ? 'dibatalkan' : 'selesai') . ', invoicenya tidak bisa diubah dari sini.'], 422);
        }

        $service = app(\App\Services\InvoiceService::class);

        $invoice = DB::transaction(function () use ($booking, $items, $discount, $vehicleName, $service, $serviceType) {
            // Kunci booking supaya dua pengiriman bersamaan tidak membuat dua invoice aktif.
            \App\Models\Booking::withoutGlobalScopes()->whereKey($booking->id)->lockForUpdate()->first();

            $active = \App\Models\Invoice::withoutGlobalScopes()->where('booking_id', $booking->id)->where('status', '!=', 'void')->lockForUpdate()->first();

            $discountData = $discount > 0 ? ['transaction_discount_type' => 'percent', 'transaction_discount_value' => $discount] : [];

            if (! $active) {
                $data = \App\Services\InvoiceBookingPrefill::dataFor($booking);
                $kept = array_values(array_filter($data['items'], fn (array $i) => ($i['service_type'] ?? null) !== $serviceType));
                unset($data['items']);

                $others = array_map(fn (array $item) => array_merge($item, ['price' => $item['price'] ?? 0, 'quantity' => $item['quantity'] ?? 1, 'unit' => $item['unit'] ?? 'Unit', 'discount_percent' => $item['discount_percent'] ?? 0]), $kept);

                return $service->create(array_merge($data, ['vehicle_name' => $data['vehicle_name'] ?? $vehicleName], $discountData), array_merge($items, $others), null, 'draft');
            }

            if ($active->status !== 'draft') {
                return null;
            }

            $keep = $active->items()->orderBy('id')->get()
                ->reject(fn ($i) => $i->service_type === $serviceType)
                ->map(fn ($i) => $i->only(['film_product_id', 'service_type', 'name', 'quantity', 'unit', 'price', 'discount_type', 'discount_percent', 'discount_amount', 'note']))
                ->all();

            return $service->update($active, array_merge(['vehicle_name' => $active->vehicle_name ?: $vehicleName], $discountData), array_merge($items, $keep));
        });

        if (! $invoice) {
            return response()->json(['success' => false, 'message' => "Invoice booking {$bookingNumber} sudah terbit. Ubah harganya lewat admin panel, menu Invoice."], 422);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'invoice_number' => $invoice->invoice_number,
                'total' => (float) $invoice->total,
                'booking_number' => $booking->booking_number,
                'customer_name' => $booking->customer_name,
            ],
        ], 201);
    }

    /**
     * GoogleSheetsService/PricelistDataService melempar RuntimeException
     * mentah (pesan HTTP Google Sheets API, mis. "HTTP 403") kalau gagal
     * baca sheet -- itu detail teknis yang TIDAK boleh ditampilkan ke
     * sales (bukan salah mereka, dan tidak membantu mereka), tapi WAJIB
     * dicatat ke log supaya admin bisa diagnosa (mis. Sheet belum
     * di-share ke service account, atau Sheets API belum aktif).
     */
    private function withSheetsErrorHandling(\Closure $callback)
    {
        try {
            return $callback();
        } catch (RuntimeException $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Server sedang bermasalah mengambil data. Coba beberapa saat lagi, atau hubungi admin Ginnva.',
            ], 502);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan tak terduga. Coba beberapa saat lagi, atau hubungi admin Ginnva.',
            ], 500);
        }
    }
}
