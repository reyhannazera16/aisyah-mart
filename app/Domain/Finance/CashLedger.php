<?php

namespace App\Domain\Finance;

use App\Domain\Inventory\InventoryException;
use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Dec;
use App\Models\CashAccount;
use App\Models\CashTransaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Satu-satunya jalur perubahan saldo kas/bank. Append-only; koreksi lewat reverse().
 * Penjualan kredit TIDAK masuk ke sini sampai benar-benar dibayar (arus kas ≠ laba).
 */
class CashLedger
{
    public function record(int $accountId, string $direction, string $type, string $amount, ?Model $reference = null, ?string $referenceNumber = null, ?string $description = null, ?\DateTimeInterface $date = null, ?int $reversalOf = null): CashTransaction
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('CashLedger harus dipanggil di dalam DB::transaction().');
        }
        $amount = Dec::round($amount, 2);
        if (! Dec::isPositive($amount)) {
            throw new InventoryException('Nominal kas harus lebih dari 0.');
        }
        $account = CashAccount::whereKey($accountId)->lockForUpdate()->first() ?? throw new InventoryException('Akun kas/bank tidak ditemukan.');
        $after = $direction === 'in' ? Dec::add($account->balance, $amount, 2) : Dec::sub($account->balance, $amount, 2);
        if ($direction === 'out' && Dec::isNegative($after) && ! CurrentBusiness::get()->setting('allow_negative_cash', false) && ! $reversalOf) {
            throw new InventoryException("Saldo {$account->name} tidak cukup (saldo ".number_format((float) $account->balance, 0, ',', '.').').');
        }

        DB::table('cash_accounts')->where('id', $account->id)->update(['balance' => $after, 'updated_at' => now()]);

        return CashTransaction::create([
            'business_id' => $account->business_id, 'cash_account_id' => $account->id, 'date' => $date ?? now(), 'direction' => $direction, 'type' => $type,
            'amount' => $amount, 'balance_after' => $after, 'reference_type' => $reference?->getMorphClass(), 'reference_id' => $reference?->getKey(),
            'reference_number' => $referenceNumber, 'description' => $description, 'reversal_of_id' => $reversalOf, 'created_by' => Auth::id(),
        ]);
    }

    /** Membalik semua transaksi kas milik dokumen (untuk void). */
    public function reverseFor(Model $reference, string $reason): void
    {
        $rows = CashTransaction::where('reference_type', $reference->getMorphClass())->where('reference_id', $reference->getKey())
            ->whereNull('reversal_of_id')->where('is_reversed', false)->lockForUpdate()->get();
        foreach ($rows as $row) {
            $this->record($row->cash_account_id, $row->direction === 'in' ? 'out' : 'in', 'reversal', (string) $row->amount, $reference, $row->reference_number, $reason, now(), $row->id);
            $row->forceFill(['is_reversed' => true])->saveQuietly();
        }
    }
}
