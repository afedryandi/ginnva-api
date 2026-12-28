<?php

namespace Tests\Unit;

use App\Support\WindowFilmCut;
use PHPUnit\Framework\TestCase;

/** Hitungan sisa potongan roll kaca film (lebar 152 cm): strip samping selebar sisanya, plus sisa di belakang potongan yang lebih pendek. */
class WindowFilmCutTest extends TestCase
{
    /** @param array<int, array{0: int, 1: int}> $pieces */
    private function plan(array $pieces, ?int $length = null, int $width = 152): array
    {
        return WindowFilmCut::plan(array_map(fn (array $p) => ['length_cm' => $p[0], 'width_cm' => $p[1]], $pieces), $length, $width);
    }

    private function leftovers(array $plan): array
    {
        return array_map(fn (array $r) => [$r['length_cm'], $r['width_cm']], $plan['leftovers']);
    }

    public function test_one_piece_leaves_the_side_strip(): void
    {
        $plan = $this->plan([[150, 50]]);

        $this->assertSame(150, $plan['length_cm']);
        $this->assertSame(152, $plan['width_cm']);
        $this->assertSame([[150, 102]], $this->leftovers($plan));
        $this->assertSame(['x' => 0, 'y' => 50, 'length_cm' => 150, 'width_cm' => 102], $plan['leftovers'][0]);
    }

    public function test_side_by_side_pieces_share_one_pull(): void
    {
        $this->assertSame([[150, 52]], $this->leftovers($this->plan([[150, 50], [150, 50]])));
        $this->assertSame([[150, 52], [50, 50]], $this->leftovers($this->plan([[100, 50], [150, 50]])));
        $this->assertSame([[150, 2], [50, 100]], $this->leftovers($this->plan([[150, 50], [100, 50], [100, 50]])));
        $this->assertSame([], $this->leftovers($this->plan([[150, 152]])));
    }

    public function test_cutting_a_leftover_works_the_same_way(): void
    {
        $plan = $this->plan([[150, 50]], 200, 102);

        $this->assertSame(200, $plan['length_cm']);
        $this->assertSame([[200, 52], [50, 50]], $this->leftovers($plan));
        $this->assertSame(['x' => 150, 'y' => 0, 'length_cm' => 50, 'width_cm' => 50], $plan['leftovers'][1]);
    }

    public function test_impossible_pieces_are_rejected(): void
    {
        foreach ([
            [[], null, 152, 'ukuran potongan'],
            [[[0, 50]], null, 152, 'lebih dari 0'],
            [[[150, 100], [150, 53]], null, 152, '152'],
            [[[120, 40]], 100, 50, '100'],
        ] as [$pieces, $length, $width, $expected]) {
            try {
                $this->plan($pieces, $length, $width);
                $this->fail('Seharusnya ditolak: ' . json_encode($pieces));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($expected, $e->getMessage());
            }
        }
    }
}
