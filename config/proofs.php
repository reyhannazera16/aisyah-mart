<?php

return [
    /*
     * Deteksi otomatis bukti transaksi memakai AI vision: Groq (GROQ_API_KEY) atau Claude (ANTHROPIC_API_KEY).
     * Tanpa kunci, upload tetap jalan dan data bukti diisi manual (status "Isi manual").
     */
    // Penyedia AI: auto (Groq bila GROQ_API_KEY ada, lalu Claude), groq, atau anthropic.
    'provider' => env('PROOF_AI_PROVIDER', 'auto'),

    'model' => env('PROOF_AI_MODEL', 'claude-opus-5-5'),

    // Groq: model vision membaca gambar; model teks mengekstrak data dari transkripsi (pembacaan kedua yang independen).
    'groq' => [
        'base_url' => env('GROQ_BASE_URL', 'https://api.groq.com/openai/v1'),
        'vision_model' => env('GROQ_VISION_MODEL', 'qwen/qwen3.8-27b'),
        'text_model' => env('GROQ_TEXT_MODEL', 'openai/gpt-oss-120b'),
        'timeout' => (int) env('GROQ_TIMEOUT', 90),
    ],
    'effort' => env('PROOF_AI_EFFORT', 'high'),

    // Baca dua kali secara independen lalu bandingkan angka kunci (total, tanggal, nomor). Beda → wajib dicek manusia.
    'double_read' => (bool) env('PROOF_DOUBLE_READ', true),

    // Di bawah nilai ini (0–100) hasil deteksi wajib dicek manusia.
    'min_confidence' => (int) env('PROOF_MIN_CONFIDENCE', 90),

    // Toleransi selisih hitungan (subtotal − diskon + pajak = total), dalam rupiah.
    'tolerance' => 100,

    // Ukuran gambar yang dikirim ke AI (sisi terpanjang, piksel). Gambar asli tetap disimpan utuh.
    'max_edge' => 2000,
    'max_upload_kb' => 25600, // 25 MB per file

    // Ekstensi yang diterima. HEIC/HEIF/TIFF dikonversi di browser; server mengonversi bila Imagick tersedia.
    'extensions' => ['jpg', 'jpeg', 'jfif', 'png', 'webp', 'gif', 'bmp', 'avif', 'heic', 'heif', 'tif', 'tiff'],

    // Jenis transaksi yang wajib punya bukti (dapat diubah per bisnis di pengaturan).
    'required_for' => ['cash_voucher', 'goods_receipt', 'supplier_payment', 'stock_document', 'receivable_payment', 'down_payment', 'giro', 'adjustment_note', 'payment_batch'],
];
