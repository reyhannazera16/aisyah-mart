<?php

namespace App\Domain\Finance;

use App\Domain\Accounting\CashVoucherService;
use App\Domain\Accounting\JournalService;
use App\Domain\Audit\AuditLogger;
use App\Domain\Inventory\InventoryException;
use App\Domain\Support\Dec;
use App\Domain\Support\Tagging;
use App\Models\RecurringRun;
use App\Models\RecurringTransaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Transaksi berulang: template voucher kas / jurnal umum yang dibuat otomatis tiap periode.
 * Jadwal dihitung dari tanggal mulai (tidak bergeser), jadi tagihan tanggal 31 tetap jatuh di akhir bulan.
 * Bila gagal (mis. saldo kas kurang) jadwal tidak maju dan dicoba lagi pada eksekusi berikutnya.
 */
class RecurringService
{
    /** Maksimal susulan per eksekusi agar jadwal lama yang tertinggal tidak membanjiri buku. */
    public const MAX_CATCH_UP = 12;

    public function __construct(private CashVoucherService $vouchers, private JournalService $journal) {}

    public function save(array $data, ?RecurringTransaction $rec = null): RecurringTransaction
    {
        $template = $this->template($data['kind'], $data['template']);
        $rec ??= new RecurringTransaction;
        $rec->fill([
            'name' => $data['name'], 'kind' => $data['kind'], 'template' => $template, 'frequency' => $data['frequency'],
            'interval' => (int) ($data['interval'] ?? 1), 'start_date' => $data['start_date'], 'end_date' => $data['end_date'] ?? null,
            'max_runs' => $data['max_runs'] ?? null, 'is_active' => (bool) ($data['is_active'] ?? true),
        ]);
        $rec->run_count ??= 0;
        $rec->next_run = $this->occurrence($rec, (int) $rec->run_count); // jadwal selalu dihitung ulang dari tanggal mulai
        $rec->save();
        AuditLogger::log($rec->wasRecentlyCreated ? 'created' : 'updated', $rec, "Transaksi berulang \"{$rec->name}\" disimpan");

        return $rec;
    }

    /**
     * Jalankan semua jadwal yang jatuh tempo sampai $today untuk bisnis aktif.
     *
     * @return array{success: int, failed: int}
     */
    public function runDue(?string $today = null): array
    {
        $today ??= now()->toDateString();
        $stats = ['success' => 0, 'failed' => 0];
        foreach (RecurringTransaction::where('is_active', true)->whereDate('next_run', '<=', $today)->orderBy('next_run')->get() as $rec) {
            for ($i = 0; $i < self::MAX_CATCH_UP && $rec->is_active && $rec->next_run->toDateString() <= $today; $i++) {
                $ok = $this->runOnce($rec, $rec->next_run->toDateString());
                $stats[$ok ? 'success' : 'failed']++;
                if (! $ok) {
                    break;
                }
                $rec->refresh();
            }
        }

        return $stats;
    }

    /** Buat satu transaksi dari template (tanggal = jadwal). "Jalankan sekarang" memakai hari ini bila jadwalnya belum tiba. */
    public function runNow(RecurringTransaction $rec): RecurringRun
    {
        if (! $rec->is_active) {
            throw new InventoryException('Transaksi berulang ini tidak aktif.');
        }
        $date = min($rec->next_run->toDateString(), now()->toDateString());
        $this->runOnce($rec, $date, throw: true);

        return $rec->runs()->first();
    }

    public function runOnce(RecurringTransaction $rec, string $date, bool $throw = false): bool
    {
        $actor = $rec->creator ?? User::orderBy('id')->first(); // jadwal dijalankan atas nama pembuatnya
        $previous = Auth::user();
        if ($actor && ! $previous) {
            Auth::setUser($actor);
        }
        try {
            $doc = DB::transaction(function () use ($rec, $date) {
                $rec = RecurringTransaction::whereKey($rec->id)->lockForUpdate()->firstOrFail();
                $t = $rec->template;
                $label = "{$rec->name} (otomatis)";
                if ($rec->kind === 'voucher') {
                    $doc = $this->vouchers->create($t + ['date' => $date, 'description' => trim(($t['description'] ?? '') ?: $label)]);
                } else {
                    $doc = $this->journal->post($date, ($t['description'] ?? '') ?: $label, 'manual',
                        array_map(fn ($l) => [(int) $l['account_id'], $l['debit'] ?? 0, $l['credit'] ?? 0, $l['memo'] ?? null], $t['lines']),
                        tagging: Tagging::extract($t));
                }
                $count = $rec->run_count + 1;
                $next = $this->occurrence($rec, $count);
                $finished = ($rec->max_runs && $count >= $rec->max_runs) || ($rec->end_date && $next > $rec->end_date->toDateString());
                $rec->forceFill(['run_count' => $count, 'next_run' => $next, 'last_error' => null, 'is_active' => ! $finished])->saveQuietly();
                RecurringRun::where('recurring_transaction_id', $rec->id)->where('scheduled_for', $date)->where('status', 'failed')->delete();
                RecurringRun::create(['recurring_transaction_id' => $rec->id, 'scheduled_for' => $date, 'status' => 'success',
                    'document_type' => $doc->getMorphClass(), 'document_id' => $doc->getKey(), 'document_number' => $doc->number,
                    'message' => $rec->kind === 'voucher' && $doc->status === 'pending' ? 'Menunggu persetujuan biaya' : null]);
                AuditLogger::log('posted', $rec, "Transaksi berulang \"{$rec->name}\" membuat {$doc->number} tanggal {$date}");

                return $doc;
            });

            return (bool) $doc;
        } catch (\Throwable $e) {
            $msg = $e instanceof InventoryException ? $e->getMessage() : 'Gagal: '.mb_substr($e->getMessage(), 0, 200);
            $rec->forceFill(['last_error' => mb_substr($msg, 0, 255)])->saveQuietly();
            RecurringRun::updateOrCreate(['recurring_transaction_id' => $rec->id, 'scheduled_for' => $date, 'status' => 'failed'], ['message' => mb_substr($msg, 0, 255)]);
            if ($throw) {
                throw $e instanceof InventoryException ? $e : new InventoryException($msg);
            }
            report($e);

            return false;
        } finally {
            if ($actor && ! $previous) {
                Auth::forgetUser();
            }
        }
    }

    /** Tanggal kejadian ke-n (0 = tanggal mulai). */
    public function occurrence(RecurringTransaction $rec, int $n): string
    {
        $start = CarbonImmutable::parse($rec->start_date);
        $step = $n * max(1, (int) $rec->interval);

        return (match ($rec->frequency) {
            'daily' => $start->addDays($step),
            'weekly' => $start->addWeeks($step),
            'yearly' => $start->addYearsNoOverflow($step),
            default => $start->addMonthsNoOverflow($step),
        })->toDateString();
    }

    /** Daftar tanggal berikutnya untuk pratinjau di layar. */
    public function preview(RecurringTransaction $rec, int $count = 3): array
    {
        $out = [];
        for ($n = $rec->run_count; count($out) < $count && $n < $rec->run_count + 50; $n++) {
            $d = $this->occurrence($rec, $n);
            if (($rec->end_date && $d > $rec->end_date->toDateString()) || ($rec->max_runs && $n >= $rec->max_runs)) {
                break;
            }
            $out[] = $d;
        }

        return $out;
    }

    private function template(string $kind, array $t): array
    {
        $tag = Tagging::extract($t);
        if ($kind === 'journal') {
            $lines = array_values(array_filter($t['lines'] ?? [], fn ($l) => ! empty($l['account_id'])));
            $debit = Dec::sum(array_map(fn ($l) => $l['debit'] ?? 0, $lines), 2);
            $credit = Dec::sum(array_map(fn ($l) => $l['credit'] ?? 0, $lines), 2);
            if (count($lines) < 2 || Dec::cmp($debit, $credit) !== 0 || ! Dec::isPositive($debit)) {
                throw new InventoryException("Jurnal harus seimbang: debit Rp{$debit} ≠ kredit Rp{$credit}.");
            }

            return ['description' => $t['description'] ?? null, 'lines' => array_map(fn ($l) => ['account_id' => (int) $l['account_id'],
                'debit' => Dec::round($l['debit'] ?? 0, 2), 'credit' => Dec::round($l['credit'] ?? 0, 2), 'memo' => $l['memo'] ?? null], $lines)] + $tag;
        }

        return array_filter([
            'type' => $t['type'], 'cash_account_id' => (int) $t['cash_account_id'], 'to_cash_account_id' => $t['to_cash_account_id'] ?? null,
            'expense_category_id' => $t['expense_category_id'] ?? null, 'account_id' => $t['account_id'] ?? null, 'supplier_id' => $t['supplier_id'] ?? null,
            'amount' => Dec::round($t['amount'], 2), 'description' => $t['description'], 'reference' => $t['reference'] ?? null,
        ], fn ($v) => $v !== null) + $tag;
    }
}
