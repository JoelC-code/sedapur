<?php

/*
 * Pesan untuk aturan validasi yang dipakai aplikasi ini. Pesan khusus di Form Request tetap didahulukan;
 * aturan yang tidak ada di sini memakai pesan bawaan Laravel (bahasa Inggris).
 */

return [
    'after_or_equal' => ':Attribute tidak boleh sebelum :date.',
    'array' => ':Attribute tidak valid.',
    'boolean' => ':Attribute tidak valid.',
    'confirmed' => 'Ulangi :attribute belum sama.',
    'date' => ':Attribute bukan tanggal yang valid.',
    'date_format' => ':Attribute bukan tanggal yang valid.',
    'different' => ':Attribute harus beda dari :other.',
    'email' => 'Format :attribute belum benar.',
    'gt' => [
        'numeric' => ':Attribute harus lebih dari :value.',
    ],
    'image' => ':Attribute harus berupa gambar.',
    'in' => ':Attribute yang dipilih tidak valid.',
    'integer' => ':Attribute harus angka bulat.',
    'max' => [
        'file' => ':Attribute maksimal :max KB.',
        'numeric' => ':Attribute maksimal :max.',
        'string' => ':Attribute maksimal :max karakter.',
    ],
    'mimes' => ':Attribute harus berformat :values.',
    'min' => [
        'numeric' => ':Attribute minimal :min.',
        'string' => ':Attribute minimal :min karakter.',
    ],
    'numeric' => ':Attribute harus berupa angka.',
    'regex' => 'Format :attribute tidak valid.',
    'required' => ':Attribute wajib diisi.',
    'required_if' => ':Attribute wajib diisi.',
    'string' => ':Attribute harus berupa teks.',
    'uploaded' => ':Attribute gagal diunggah. Coba foto yang lebih kecil.',

    'attributes' => [
        'amount' => 'jumlah',
        'current_password' => 'kata sandi lama',
        'email' => 'email',
        'email_reminders' => 'pilihan pengingat email',
        'fridge_id' => 'kulkas',
        'grams' => 'berat',
        'is_checked' => 'status centang',
        'is_saved' => 'status simpan',
        'items' => 'daftar bahan',
        'items.*.category' => 'kategori',
        'items.*.expires_at' => 'tanggal kedaluwarsa',
        'items.*.name' => 'nama bahan',
        'items.*.purchased_at' => 'tanggal beli',
        'items.*.quantity' => 'jumlah',
        'items.*.selected' => 'pilihan bahan',
        'items.*.unit' => 'satuan',
        'items.*.unit_price' => 'harga',
        'items.*.weight_grams' => 'berat',
        'name' => 'nama',
        'password' => 'kata sandi',
        'photo' => 'foto',
        'receipt' => 'foto struk',
        'status' => 'status',
        'token_hash' => 'link',
    ],
];
