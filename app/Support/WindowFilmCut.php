<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Hitungan potongan roll kaca film: satu-satunya sumber ukuran sisa dan posisi gambarnya. x = sepanjang gulungan, y = selebar gulungan, satuan cm.
 *
 * Potongan disusun bersebelahan mulai dari ujung yang sama (yang terpanjang dulu). Yang tersisa: strip samping selebar sisanya sepanjang sumber, dan di
 * belakang tiap kelompok potongan yang lebih pendek dari sumber.
 */
class WindowFilmCut
{
    public const ROLL_WIDTH_CM = 152;

    public const MAX_PIECES = 10;

    /**
     * @param  array<int, array{length_cm: int|string, width_cm: int|string}>  $pieces
     * @param  int|null  $sourceLengthCm  null = dipotong dari roll (panjang tarikan = potongan terpanjang)
     * @return array{length_cm: int, width_cm: int, used: array<int, array<string, int>>, leftovers: array<int, array<string, int>>}
     *
     * @throws InvalidArgumentException
     */
    public static function plan(array $pieces, ?int $sourceLengthCm, int $sourceWidthCm): array
    {
        if ($pieces === [] || count($pieces) > self::MAX_PIECES) {
            throw new InvalidArgumentException('Isi ukuran potongan (1 sampai ' . self::MAX_PIECES . ' potongan).');
        }

        $list = [];
        foreach ($pieces as $piece) {
            $length = filter_var($piece['length_cm'] ?? null, FILTER_VALIDATE_INT);
            $width = filter_var($piece['width_cm'] ?? null, FILTER_VALIDATE_INT);
            if ($length === false || $width === false || $length <= 0 || $width <= 0) {
                throw new InvalidArgumentException('Panjang dan lebar potongan harus angka bulat lebih dari 0 (cm).');
            }
            $list[] = ['length_cm' => $length, 'width_cm' => $width];
        }

        usort($list, fn (array $a, array $b) => $b['length_cm'] <=> $a['length_cm']);

        $usedWidth = array_sum(array_column($list, 'width_cm'));
        if ($usedWidth > $sourceWidthCm) {
            throw new InvalidArgumentException("Total lebar potongan {$usedWidth} cm melebihi lebar {$sourceWidthCm} cm.");
        }

        $longest = $list[0]['length_cm'];
        $length = $sourceLengthCm ?? $longest;
        if ($longest > $length) {
            throw new InvalidArgumentException("Panjang potongan {$longest} cm melebihi panjang sisa {$length} cm.");
        }

        $used = [];
        $groups = [];
        $y = 0;
        foreach ($list as $piece) {
            $used[] = self::rect(0, $y, $piece['length_cm'], $piece['width_cm']);
            $groups[$piece['length_cm']] ??= ['y' => $y, 'width' => 0];
            $groups[$piece['length_cm']]['width'] += $piece['width_cm'];
            $y += $piece['width_cm'];
        }

        $leftovers = [];
        if ($sourceWidthCm > $usedWidth) {
            $leftovers[] = self::rect(0, $usedWidth, $length, $sourceWidthCm - $usedWidth);
        }
        foreach ($groups as $pieceLength => $group) {
            if ($pieceLength < $length) {
                $leftovers[] = self::rect($pieceLength, $group['y'], $length - $pieceLength, $group['width']);
            }
        }

        return ['length_cm' => $length, 'width_cm' => $sourceWidthCm, 'used' => $used, 'leftovers' => $leftovers];
    }

    private static function rect(int $x, int $y, int $length, int $width): array
    {
        return ['x' => $x, 'y' => $y, 'length_cm' => $length, 'width_cm' => $width];
    }
}
