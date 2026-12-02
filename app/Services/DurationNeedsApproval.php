<?php

namespace App\Services;

use RuntimeException;

/**
 * Perpanjangan pengerjaan menabrak hari yang kapasitasnya penuh: hari itu dilewati dan butuh persetujuan store manager (BookingDurationExtensionService).
 * Turunan RuntimeException supaya pemanggil lama tetap menampilkan pesannya.
 */
class DurationNeedsApproval extends RuntimeException
{
}
