<?php

/*
 * PPF per part (keputusan pemilik 2026-12-30, angka dari "PPF per part.xlsx"): harga part = harga Full Body x multiplier x percent.
 * Total percent 100, jadi semua part = 130% Full Body; sengaja tidak dibatasi.
 */
return [
    'part_multiplier' => 1.3,

    'parts' => [
        ['key' => 'hood', 'name' => 'Kap Mesin', 'percent' => 12],
        ['key' => 'front_bumper', 'name' => 'Bumper Depan', 'percent' => 10],
        ['key' => 'rear_bumper', 'name' => 'Bumper Belakang', 'percent' => 10],
        ['key' => 'front_fender_left', 'name' => 'Fender Depan Kiri', 'percent' => 4],
        ['key' => 'front_fender_right', 'name' => 'Fender Depan Kanan', 'percent' => 4],
        ['key' => 'front_door_left', 'name' => 'Pintu Depan Kiri', 'percent' => 4.5],
        ['key' => 'front_door_right', 'name' => 'Pintu Depan Kanan', 'percent' => 4.5],
        ['key' => 'rear_door_left', 'name' => 'Pintu Belakang Kiri', 'percent' => 4.5],
        ['key' => 'rear_door_right', 'name' => 'Pintu Belakang Kanan', 'percent' => 4.5],
        ['key' => 'rear_fender_left', 'name' => 'Fender Belakang Kiri', 'percent' => 13],
        ['key' => 'rear_fender_right', 'name' => 'Fender Belakang Kanan', 'percent' => 13],
        ['key' => 'side_skirt_left', 'name' => 'Side Skirt Kiri', 'percent' => 2],
        ['key' => 'side_skirt_right', 'name' => 'Side Skirt Kanan', 'percent' => 2],
        ['key' => 'roof', 'name' => 'Atap', 'percent' => 7],
        ['key' => 'liftgate', 'name' => 'Pintu Bagasi', 'percent' => 4.4],
        ['key' => 'mirror_left', 'name' => 'Spion Kiri', 'percent' => 0.3],
        ['key' => 'mirror_right', 'name' => 'Spion Kanan', 'percent' => 0.3],
    ],
];
