<?php

namespace App\Domain\Accounting;

use App\Domain\Inventory\InventoryException;
use App\Domain\Settings\NumberSequence;
use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Dec;
use App\Models\Account;
use App\Models\AdjustmentNote;
use App\Models\Business;
use App\Models\DownPaymentApplication;
use App\Models\Giro;
use App\Models\JournalEntry;
use App\Models\SalesReturn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Jurnal double-entry. Setiap entri wajib seimbang (Σ debit = Σ credit), tidak boleh di periode yang sudah ditutup,
 * dan tidak dapat diubah/dihapus — koreksi memakai reverse().
 */
class JournalService
{
    private array $accountCache = [];

    /**
     * @param  list<array{0:int|string, 1:string, 2:string, 3?:string}>  $lines  [akun (id atau system_key), debit, kredit, memo]
     */
    public function post(string $date, string $description, string $source, array $lines, ?Model $reference = null, ?string $referenceNumber = null, ?int $reversalOf = null, ?array $tagging = null): ?JournalEntry
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('JournalService harus dipanggil di dalam DB::transaction().');
        }
        $businessId = CurrentBusiness::id();
        ChartOfAccounts::ensure($businessId);

        // gabungkan baris akun yang sama & buang nol
        $merged = [];
        foreach ($lines as $l) {
            $accountId = $this->resolve($l[0]);
            $debit = Dec::round($l[1] ?? 0, 2);
            $credit = Dec::round($l[2] ?? 0, 2);
            if (Dec::isNegative($debit)) {
                [$debit, $credit] = ['0.00', Dec::add($credit, Dec::neg($debit), 2)];
            }
            if (Dec::isNegative($credit)) {
                [$debit, $credit] = [Dec::add($debit, Dec::neg($credit), 2), '0.00'];
            }
            $key = $accountId.'|'.($l[3] ?? '');
            $merged[$key] ??= ['account_id' => $accountId, 'debit' => '0', 'credit' => '0', 'memo' => $l[3] ?? null];
            $merged[$key]['debit'] = Dec::add($merged[$key]['debit'], $debit, 2);
            $merged[$key]['credit'] = Dec::add($merged[$key]['credit'], $credit, 2);
        }
        $rows = [];
        foreach ($merged as $m) {
            $net = Dec::sub($m['debit'], $m['credit'], 2);
            if (Dec::isZero($net)) {
                continue;
            }
            $rows[] = ['account_id' => $m['account_id'], 'debit' => Dec::isPositive($net) ? $net : '0', 'credit' => Dec::isNegative($net) ? Dec::neg($net, 2) : '0', 'memo' => $m['memo']];
        }
        if ($rows === []) {
            return null;
        }
        $totalDebit = Dec::sum(array_column($rows, 'debit'));
        $totalCredit = Dec::sum(array_column($rows, 'credit'));
        if (Dec::cmp($totalDebit, $totalCredit) !== 0) {
            throw new \LogicException("Jurnal tidak seimbang ({$description}): debit {$totalDebit} ≠ kredit {$totalCredit}");
        }

        $locked = Business::find($businessId)?->locked_until;
        if ($locked && $date <= $locked->toDateString() && ! $reversalOf) {
            throw new InventoryException('Periode sampai '.$locked->format('d/m/Y').' sudah ditutup. Transaksi tidak dapat dicatat pada tanggal tersebut.');
        }

        $entry = JournalEntry::create([
            'business_id' => $businessId, 'number' => NumberSequence::next('journal'), 'date' => $date, 'description' => mb_substr($description, 0, 255),
            'source' => $source, 'reference_type' => $reference?->getMorphClass(), 'reference_id' => $reference?->getKey(), 'reference_number' => $referenceNumber,
            'total' => $totalDebit, 'reversal_of_id' => $reversalOf, 'created_by' => Auth::id(),
        ] + ($tagging ?? self::taggingOf($reference)));
        foreach ($rows as $r) {
            $entry->lines()->create($r + ['business_id' => $businessId, 'date' => $date]);
        }

        return $entry;
    }

    /** Balik semua jurnal aktif milik dokumen (untuk void/batal). */
    public function reverseFor(Model $reference, string $reason, ?string $date = null): void
    {
        $entries = JournalEntry::where('reference_type', $reference->getMorphClass())->where('reference_id', $reference->getKey())
            ->whereNull('reversal_of_id')->where('is_reversed', false)->with('lines')->lockForUpdate()->get();
        foreach ($entries as $e) {
            $this->reverse($e, $reason, $date);
        }
    }

    public function reverse(JournalEntry $entry, string $reason, ?string $date = null): JournalEntry
    {
        if ($entry->is_reversed || $entry->reversal_of_id) {
            throw new InventoryException('Jurnal ini sudah dibalik.');
        }
        $date ??= $this->openDate($entry->date->toDateString());
        $lines = $entry->lines->map(fn ($l) => [$l->account_id, (string) $l->credit, (string) $l->debit, $l->memo])->all();
        $rev = $this->post($date, "Pembalik {$entry->number}: {$reason}", 'reversal', $lines, $entry->reference_type ? $entry->reference : null, $entry->reference_number, $entry->id,
            ['project_id' => $entry->project_id, 'department_id' => $entry->department_id, 'tags' => $entry->tags ?: null]);
        $entry->forceFill(['is_reversed' => true])->saveQuietly();

        return $rev;
    }

    /**
     * Proyek/departemen/tag dari dokumen sumber, supaya laba rugi bisa dipecah per proyek & departemen.
     * Dokumen turunan (retur, nota potong, pemakaian uang muka) mewarisi penanda faktur asalnya.
     *
     * @return array{project_id?: ?int, department_id?: ?int, tags?: ?array}
     */
    public static function taggingOf(?Model $reference): array
    {
        if (! $reference) {
            return [];
        }
        $source = match (true) {
            array_key_exists('project_id', $reference->getAttributes()) => $reference,
            $reference instanceof SalesReturn => $reference->sale,
            $reference instanceof AdjustmentNote, $reference instanceof Giro => $reference->invoice,
            $reference instanceof DownPaymentApplication => $reference->applicable,
            default => null,
        };
        if (! $source || ! array_key_exists('project_id', $source->getAttributes())) {
            return [];
        }

        return ['project_id' => $source->project_id, 'department_id' => $source->department_id, 'tags' => $source->tags ?: null];
    }

    public function accountId(string $systemKey): int
    {
        return $this->resolve($systemKey);
    }

    /** Pembalik tidak boleh jatuh di periode terkunci: pakai tanggal asli bila terbuka, selain itu hari ini. */
    private function openDate(string $date): string
    {
        $locked = CurrentBusiness::get()?->locked_until;

        return $locked && $date <= $locked->toDateString() ? now()->toDateString() : $date;
    }

    private function resolve(int|string $account): int
    {
        if (is_int($account) || ctype_digit((string) $account)) {
            return (int) $account;
        }
        $bid = CurrentBusiness::id();

        return $this->accountCache[$bid.$account] ??= (int) (Account::where('system_key', $account)->value('id') ?? throw new \LogicException("Akun sistem '{$account}' tidak ditemukan."));
    }
}
