<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Pencatat barang dan penyerahan memo (2026-12-01)
    |--------------------------------------------------------------------------
    | Pengambilan pertama maupun tambahan (Minta Tambahan) memakai alur yang sama: store manager tokonya menyetujui, lalu barang dicatat dan
    | diserahkan oleh staf gudang (akun yang punya menu barangnya) ATAU jabatan di bawah ini; akses penuh (super admin, direksi) selalu boleh.
    | Nama jabatan mengikuti menu Jabatan di pengaturan pengguna (huruf kecil, spasi ditulis garis bawah). Bisa diganti lewat
    | MEMO_HANDOVER_ROLES di .env, dipisah koma, lalu `php artisan config:cache`.
    */
    'handover_roles' => array_values(array_filter(array_map('trim', explode(',', (string) env('MEMO_HANDOVER_ROLES', 'admin'))))),

];
