<?php

namespace App\Http\Controllers;

use App\Models\Attachment;
use App\Models\CashVoucher;
use App\Models\StockDocument;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

/**
 * Unduh lampiran dari disk privat — hanya untuk user di bisnis yang sama (global scope) dan berizin melihat dokumennya.
 */
class AttachmentController extends Controller
{
    private const VIEW_PERMISSION = [
        StockDocument::class => 'inventory.view',
        CashVoucher::class => 'finance.view',
    ];

    public function show(Attachment $attachment)
    {
        Gate::authorize(self::VIEW_PERMISSION[$attachment->attachable_type] ?? 'settings.manage');
        abort_unless(Storage::disk('local')->exists($attachment->path), 404);

        // nama file dibersihkan dari karakter kontrol/kutip agar header tidak bisa disisipi
        $name = preg_replace('/[\x00-\x1F"\\\\]/', '', $attachment->original_name) ?: 'lampiran';

        return Storage::disk('local')->response($attachment->path, $name, [
            'Content-Type' => $attachment->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'",
        ]);
    }
}
