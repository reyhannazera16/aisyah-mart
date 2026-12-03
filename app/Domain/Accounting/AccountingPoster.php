<?php

namespace App\Domain\Accounting;

use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Dec;
use App\Models\CashAccount;
use App\Models\CashTransaction;
use App\Models\Delivery;
use App\Models\GoodsReceipt;
use App\Models\PosSession;
use App\Models\Production;
use App\Models\PurchaseReturn;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\SalesReturn;
use App\Models\StockDocument;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\StockTransfer;
use App\Models\SupplierPayment;

/**
 * Menerjemahkan transaksi operasional menjadi jurnal double-entry.
 *
 * Penjualan     : Dr Kas/Bank, Dr Piutang, Dr Diskon Penjualan | Cr Penjualan (kotor, DPP), Cr PPN Keluaran, ± Pembulatan
 *                 Dr HPP | Cr Persediaan
 * Retur jual    : Dr Retur Penjualan, Dr PPN Keluaran | Cr Kas / Piutang ; Dr Persediaan | Cr HPP (barang layak jual)
 * Penerimaan    : Dr Persediaan (termasuk biaya tambahan), Dr PPN Masukan | Cr Hutang Usaha
 * Retur beli    : Dr Hutang / Kas | Cr Persediaan, Cr PPN Masukan
 * Stok manual   : lawan akun sesuai alasan (saldo awal → Ekuitas Saldo Awal, rusak/hilang → Kerugian, opname → Selisih, dll.)
 */
class AccountingPoster
{
    public function __construct(private JournalService $journal) {}

    public function sale(Sale $sale): void
    {
        $sale->loadMissing(['items', 'payments']);
        $lines = [];
        foreach ($sale->payments->where('kind', 'sale')->where('is_void', false) as $p) {
            $lines[] = [$this->cashGl($p->cash_account_id), $p->amount, 0, 'Diterima'];
        }
        if (Dec::isPositive($sale->balance_due)) {
            $lines[] = ['receivable', $sale->balance_due, 0, 'Piutang'];
        }
        $grossDpp = '0';
        $discDpp = '0';
        foreach ($sale->items as $i) {
            $lineGross = Dec::mul($i->qty, $i->unit_price, 2);
            $disc = $sale->price_includes_tax && Dec::isPositive($i->tax_rate)
                ? Dec::div(Dec::mul(Dec::sub($lineGross, Dec::add($i->net_amount, $i->tax_amount, 2), 2), 100, 6), Dec::add(100, $i->tax_rate, 6), 2)
                : Dec::sub($lineGross, $i->net_amount, 2);
            $discDpp = Dec::add($discDpp, $disc, 2);
            $grossDpp = Dec::add($grossDpp, Dec::add($i->net_amount, $disc, 2), 2);
        }
        $lines[] = ['sales_discount', $discDpp, 0];
        $lines[] = ['sales', 0, $grossDpp];
        $lines[] = ['vat_out', 0, $sale->tax_amount];
        $lines = $this->balanceWithRounding($lines);
        $lines[] = ['cogs', $sale->cogs_amount, 0];
        // faktur dari pengiriman (DO): persediaan sudah dipindah ke "barang terkirim belum ditagih" saat DO
        $lines[] = [$sale->delivery_id ? 'goods_delivered' : 'inventory', 0, $sale->cogs_amount];

        $this->journal->post($sale->date->toDateString(), "Penjualan {$sale->number}".($sale->customer_id ? ' — '.$sale->customer?->name : ''), 'sale', $lines, $sale, $sale->number);
    }

    public function receivablePayment(Sale $sale, SalePayment $payment): void
    {
        $this->journal->post($payment->date->toDateString(), "Pelunasan piutang {$sale->number}", 'sale_payment',
            [[$this->cashGl($payment->cash_account_id), $payment->amount, 0], ['receivable', 0, $payment->amount]], $sale, $sale->number);
    }

    public function salesReturn(SalesReturn $ret): void
    {
        $ret->loadMissing(['items', 'sale']);
        $total = $ret->total;
        $lines = [['sales_return', $ret->net_amount, 0], ['vat_out', $ret->tax_amount, 0]];
        $lines[] = $ret->settlement === 'refund' ? [$this->cashGl($ret->cash_account_id), 0, $total] : ['receivable', 0, $total];
        $restockCogs = Dec::sum($ret->items->where('condition', 'good')->pluck('cogs'));
        $lines[] = ['inventory', $restockCogs, 0];
        $lines[] = ['cogs', 0, $restockCogs];
        $this->journal->post($ret->date->toDateString(), "Retur penjualan {$ret->number} ({$ret->sale->number})", 'sales_return', $lines, $ret, $ret->number);
    }

    public function goodsReceipt(GoodsReceipt $gr): void
    {
        $gr->loadMissing(['items', 'invoice', 'supplier']);
        $inv = $gr->invoice;
        $this->journal->post($gr->date->toDateString(), "Pembelian {$gr->number} — {$gr->supplier->name}", 'goods_receipt', [
            ['inventory', Dec::sum($gr->items->pluck('total_cost')), 0],
            ['vat_in', $inv->tax_amount, 0],
            ['payable', 0, $inv->total],
        ], $gr, $gr->number);
    }

    public function supplierPayment(SupplierPayment $p): void
    {
        $p->loadMissing('invoice');
        $this->journal->post($p->date->toDateString(), "Bayar hutang {$p->invoice->number}", 'supplier_payment',
            [['payable', $p->amount, 0], [$this->cashGl($p->cash_account_id), 0, $p->amount]], $p, $p->number);
    }

    public function purchaseReturn(PurchaseReturn $r): void
    {
        $this->journal->post($r->date->toDateString(), "Retur pembelian {$r->number}", 'purchase_return', [
            $r->settlement === 'refund' ? [$this->cashGl($r->cash_account_id), $r->total, 0] : ['payable', $r->total, 0],
            ['inventory', 0, $r->subtotal],
            ['vat_in', 0, $r->tax_amount],
        ], $r, $r->number);
    }

    /** Pengiriman (DO): persediaan → barang terkirim belum ditagih (HPP diakui saat faktur). */
    public function delivery(Delivery $d): void
    {
        $this->journal->post($d->date->toDateString(), "Pengiriman {$d->number}", 'stock', [['goods_delivered', $d->cost_amount, 0], ['inventory', 0, $d->cost_amount]], $d, $d->number);
    }

    /** Produksi: bahan keluar & barang jadi masuk di akun persediaan; overhead dibebankan ke produk. */
    public function production(Production $p): void
    {
        if (! Dec::isPositive($p->overhead_cost)) {
            return; // bahan → barang jadi sama-sama persediaan: tidak ada jurnal
        }
        $this->journal->post($p->date->toDateString(), "Biaya produksi {$p->number} dibebankan ke {$p->product?->name}", 'stock',
            [['inventory', $p->overhead_cost, 0], ['production_applied', 0, $p->overhead_cost]], $p, $p->number);
    }

    /** Barang masuk/keluar manual, opname, dan selisih transfer: nilai dari ledger stok. */
    public function stockDocument(StockDocument $doc): void
    {
        $value = $this->movementValue($doc);
        $counter = match ($doc->source) {
            'opening' => 'opening_equity',
            'purchase', 'supplier_return' => 'other_payable',
            'internal_use' => 'exp_internal_use',
            'damaged', 'lost' => 'inventory_loss',
            default => 'inventory_adjustment', // customer_return manual, production, adjustment
        };
        $lines = $doc->direction === 'in' ? [['inventory', $value, 0], [$counter, 0, $value]] : [[$counter, $value, 0], ['inventory', 0, $value]];
        $this->journal->post($doc->date->toDateString(), ($doc->direction === 'in' ? 'Barang masuk ' : 'Barang keluar ').$doc->number.' — '.$doc->sourceLabel(), 'stock', $lines, $doc, $doc->number);
    }

    public function stockOpname(StockOpname $o): void
    {
        [$in, $out] = $this->movementInOut($o);
        $this->journal->post(now()->toDateString(), "Selisih stock opname {$o->number}", 'stock', [
            ['inventory', $in, $out], ['inventory_adjustment', $out, $in],
        ], $o, $o->number);
    }

    public function transferLoss(StockTransfer $t): void
    {
        [, $out] = $this->movementInOut($t, affectsCostOnly: true);
        $this->journal->post(now()->toDateString(), "Selisih transfer {$t->number} dihapusbukukan", 'stock', [['inventory_loss', $out, 0], ['inventory', 0, $out]], $t, $t->number);
    }

    public function posDifference(PosSession $s, CashTransaction $tx): void
    {
        $gl = $this->cashGl($s->cash_account_id);
        $lines = $tx->direction === 'in' ? [[$gl, $tx->amount, 0], ['cash_over', 0, $tx->amount]] : [['cash_short', $tx->amount, 0], [$gl, 0, $tx->amount]];
        $this->journal->post($tx->date->toDateString(), "Selisih kas tutup kasir {$s->number}", 'pos', $lines, $s, $s->number);
    }

    public function cashGl(?int $cashAccountId): int
    {
        $acc = CashAccount::withTrashed()->find($cashAccountId);
        if (! $acc?->account_id) {
            ChartOfAccounts::ensure(CurrentBusiness::id());
            $acc = CashAccount::withTrashed()->find($cashAccountId);
        }

        return (int) ($acc?->account_id ?? throw new \LogicException('Akun kas belum terhubung ke bagan akun.'));
    }

    private function balanceWithRounding(array $lines): array
    {
        $diff = '0';
        foreach ($lines as $l) {
            $diff = Dec::add($diff, Dec::sub($l[1], $l[2], 2), 2);
        }
        if (Dec::isPositive($diff)) {
            $lines[] = ['cash_over', 0, $diff, 'Pembulatan'];
        } elseif (Dec::isNegative($diff)) {
            $lines[] = ['cash_short', Dec::neg($diff, 2), 0, 'Pembulatan'];
        }

        return $lines;
    }

    private function movementValue($ref): string
    {
        [$in, $out] = $this->movementInOut($ref);

        return Dec::isPositive($in) ? $in : $out;
    }

    /** @return array{0:string,1:string} total nilai masuk & keluar (hanya movement yang memengaruhi HPP, bukan pembalik) */
    private function movementInOut($ref, bool $affectsCostOnly = true): array
    {
        $rows = StockMovement::where('reference_type', $ref->getMorphClass())->where('reference_id', $ref->getKey())
            ->whereNull('reversal_of_id')->when($affectsCostOnly, fn ($q) => $q->where('affects_cost', true))->get(['direction', 'total_cost', 'type']);
        if ($ref instanceof StockTransfer) {
            $rows = $rows->where('type', 'transfer_loss');
        }

        return [Dec::sum($rows->where('direction', 'in')->pluck('total_cost')), Dec::sum($rows->where('direction', 'out')->pluck('total_cost'))];
    }
}
