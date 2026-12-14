<?php

namespace App\Filament\Clusters\Concerns;

/**
 * Halaman induk cluster hanya mengalihkan ke item pertama di menu sampingnya (Filament\Clusters\Cluster::mount). Bawaan Filament menganggap
 * cluster boleh dibuka kalau ADA komponen yang canAccess(), padahal komponen itu bisa tidak tampil di menu (shouldRegisterNavigation() false,
 * mis. Kode Roll di Inventaris). Akibatnya akun yang hanya punya akses ke komponen tersembunyi lolos, tidak ada tujuan alihan, dan halaman induk
 * mencoba dirender tanpa tampilan: galat 500 ("$view must not be accessed before initialization"), padahal seharusnya 403.
 *
 * Di sini cluster dianggap bisa diakses hanya bila ada komponen yang boleh diakses DAN tampil di menu, sama dengan yang dipakai untuk alihan.
 */
trait ChecksVisibleClusterItems
{
    public static function canAccessClusteredComponents(): bool
    {
        foreach (static::getClusteredComponents() as $component) {
            if ($component::shouldRegisterNavigation() && $component::canAccess()) {
                return true;
            }
        }

        return false;
    }
}
