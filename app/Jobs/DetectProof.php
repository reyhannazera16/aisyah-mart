<?php

namespace App\Jobs;

use App\Domain\Proofs\ProofService;
use App\Domain\Support\CurrentBusiness;
use App\Models\TransactionProof;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Baca bukti transaksi di latar belakang (dicoba ulang bila layanan sibuk). */
class DetectProof implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;

    public int $timeout = 300;

    public function __construct(public int $proofId, public int $businessId) {}

    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function handle(ProofService $service): void
    {
        CurrentBusiness::runAs($this->businessId, function () use ($service) {
            $proof = TransactionProof::find($this->proofId);
            if ($proof && in_array($proof->status, ['pending', 'processing'], true)) {
                $service->detect($proof);
            }
        });
    }

    public function failed(\Throwable $e): void
    {
        CurrentBusiness::runAs($this->businessId, fn () => TransactionProof::whereKey($this->proofId)->whereIn('status', ['pending', 'processing'])
            ->update(['status' => 'failed', 'error' => 'Gagal dibaca setelah beberapa percobaan: '.mb_substr($e->getMessage(), 0, 300)]));
    }
}
