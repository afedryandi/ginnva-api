<?php

namespace App\Support;

use Closure;

/**
 * Teks dan tampilan seragam untuk modal konfirmasi di panel admin: judul menyebut objeknya (nomor/nama), isi menjelaskan akibat yang
 * nyata (bukan "Apakah Anda yakin?"), dan tombol memakai kata kerja yang sama dengan aksinya.
 */
class ConfirmModal
{
    /**
     * Aksi Hapus: judul memuat nomor/nama record, deskripsi menyebut apa yang ikut terhapus dan apakah bisa dikembalikan.
     *
     * @param  object  $action  DeleteAction (header halaman atau tabel)
     * @param  string  $noun  mis. "SPK"
     * @param  Closure  $name  fn ($record) => nomor atau nama record
     * @param  string  $consequence  akibat khusus jenis data ini
     * @param  bool  $permanent  true bila data hilang permanen (tanpa soft delete)
     */
    public static function delete(object $action, string $noun, Closure $name, string $consequence, bool $permanent = true): object
    {
        return $action
            ->modalHeading(fn ($record) => "Hapus {$noun} " . $name($record) . '?')
            ->modalDescription($consequence . ($permanent ? ' Tindakan ini tidak bisa dibatalkan.' : ''))
            ->modalSubmitActionLabel("Ya, hapus {$noun}")
            ->modalWidth('md');
    }
}
