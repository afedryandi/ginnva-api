<?php

namespace App\Console\Commands;

use App\Models\Spk;
use Illuminate\Console\Command;

/**
 * Koreksi Jam Masuk SPK dari aplikasi yang tersimpan mundur 7 jam (jam UTC disimpan sebagai jam Jakarta), atau kelipatannya bila SPK-nya
 * disimpan ulang dari aplikasi. Ciri yang dipakai: selisih jam dibuat dengan jam masuk tepat 7, 14, atau 21 jam (toleransi 10 menit).
 * Tanpa --apply hanya menampilkan daftar. Aman dijalankan ulang: yang sudah dikoreksi tidak lagi memenuhi ciri itu.
 */
class FixSpkCheckInTime extends Command
{
    protected $signature = 'spk:koreksi-jam-masuk {--apply : Simpan koreksinya (tanpa ini hanya menampilkan daftar)}';

    protected $description = 'Koreksi Jam Masuk SPK yang tersimpan mundur 7 jam';

    private const OFFSET_SECONDS = 7 * 3600;

    private const TOLERANCE_SECONDS = 600;

    public function handle(): int
    {
        $rows = [];

        foreach (Spk::withoutGlobalScopes()->whereNotNull('checked_in_at')->orderBy('id')->lazy() as $spk) {
            $gap = $spk->created_at->getTimestamp() - $spk->checked_in_at->getTimestamp();
            $times = (int) round($gap / self::OFFSET_SECONDS);

            if ($times < 1 || $times > 3 || abs($gap - $times * self::OFFSET_SECONDS) > self::TOLERANCE_SECONDS) {
                continue;
            }

            $fixed = $spk->checked_in_at->copy()->addSeconds($times * self::OFFSET_SECONDS);
            $rows[] = [$spk->spk_number, $spk->created_at->format('d-m-Y H:i'), $spk->checked_in_at->format('d-m-Y H:i'), $fixed->format('d-m-Y H:i')];

            if ($this->option('apply')) {
                // toBase: hanya jam masuk yang berubah, tanpa menyentuh updated_at.
                Spk::withoutGlobalScopes()->whereKey($spk->getKey())->toBase()->update(['checked_in_at' => $fixed->format('Y-m-d H:i:s')]);
                activity()->performedOn($spk)
                    ->withProperties(['sebelum' => $spk->checked_in_at->format('Y-m-d H:i:s'), 'sesudah' => $fixed->format('Y-m-d H:i:s')])
                    ->log('Jam Masuk dikoreksi (zona waktu)');
            }
        }

        $this->table(['SPK', 'Dibuat', 'Jam masuk tersimpan', 'Seharusnya'], $rows);
        $this->info(count($rows) . ($this->option('apply') ? ' SPK dikoreksi.' : ' SPK akan dikoreksi. Jalankan dengan --apply untuk menyimpan.'));

        return self::SUCCESS;
    }
}
