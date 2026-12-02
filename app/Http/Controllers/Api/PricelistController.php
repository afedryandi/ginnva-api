<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PricelistDataService;
use App\Services\PricelistTokenService;
use Illuminate\Http\Request;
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
                $area = (float) ($sqm[$sqmKey] ?? 0);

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

            $store = \App\Models\Store::forQuotations();

            if (! $store) {
                return response()->json(['success' => false, 'message' => 'Toko untuk invoice belum diatur. Hubungi admin Ginnva.'], 500);
            }

            $discount = (float) $request->input('diskon', 0);

            $invoice = app(\App\Services\InvoiceService::class)->create([
                'store_id' => $store->id,
                'customer_name' => 'Pelanggan Price List',
                // Mobil dari kalkulator; plat nomor diisi staf di panel.
                'vehicle_name' => \App\Support\VehicleFormat::name($brand, $tipe),
                'issue_date' => now()->toDateString(),
                'transaction_discount_type' => $discount > 0 ? 'percent' : null,
                'transaction_discount_value' => $discount,
            ], $items, null, 'draft');

            return response()->json([
                'success' => true,
                'data' => ['invoice_number' => $invoice->invoice_number, 'total' => (float) $invoice->total],
            ], 201);
        });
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
