<?php

namespace App\Domain\Settings;

use App\Domain\Support\CurrentBusiness;
use Illuminate\Support\Facades\DB;

/**
 * Penomoran dokumen unik & berurutan, aman untuk request bersamaan (row lock).
 * Format: PREFIX/YYMM/00001 — mis. PJ/2611/00012.
 */
class NumberSequence
{
    public const PREFIXES = [
        'sale' => 'PJ',
        'sales_order' => 'SO',
        'sales_return' => 'RJ',
        'purchase_order' => 'PO',
        'goods_receipt' => 'GR',
        'purchase_invoice' => 'PB',
        'purchase_return' => 'RB',
        'stock_in' => 'BM',
        'stock_out' => 'BK',
        'stock_transfer' => 'TF',
        'stock_request' => 'PMB',
        'stock_opname' => 'OP',
        'expense' => 'BY',
        'cash_in' => 'KM',
        'cash_out' => 'KK',
        'journal' => 'JU',
        'receipt' => 'RS',
        'pos_session' => 'KSR',
        'cash_transfer' => 'TK',
        'supplier_payment' => 'BYR',
        'payment_receipt' => 'PNR',
        'payment_batch' => 'PBH',
        'transaction_proof' => 'BKT',
        'down_payment_customer' => 'UMJ',
        'down_payment_supplier' => 'UMB',
        'quotation' => 'PNW',
        'sales_order' => 'SO',
        'delivery' => 'DO',
        'purchase_request' => 'PR',
        'production' => 'PRO',
        'bom' => 'BOM',
        'fixed_asset' => 'AST',
        'consignment_receipt' => 'KTT',
        'consignment_return' => 'KRT',
        'consignment_settlement' => 'KST',
        'giro_in' => 'GRM',
        'giro_out' => 'GRK',
        'credit_note' => 'NK',
        'debit_note' => 'ND',
        'bank_reconciliation' => 'REK',
        'supplier' => 'SUP',
        'customer' => 'CUS',
        'product' => 'PRD',
    ];

    public static function next(string $type, ?int $businessId = null, bool $periodic = true): string
    {
        $businessId ??= CurrentBusiness::id();
        $prefix = self::PREFIXES[$type] ?? strtoupper($type);
        $period = $periodic ? now()->format('ym') : '';

        return DB::transaction(function () use ($businessId, $type, $prefix, $period) {
            $row = DB::table('number_sequences')
                ->where(['business_id' => $businessId, 'type' => $type, 'period' => $period])
                ->lockForUpdate()
                ->first();

            if (! $row) {
                DB::table('number_sequences')->insertOrIgnore([
                    'business_id' => $businessId, 'type' => $type, 'prefix' => $prefix,
                    'period' => $period, 'last_number' => 0, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $row = DB::table('number_sequences')
                    ->where(['business_id' => $businessId, 'type' => $type, 'period' => $period])
                    ->lockForUpdate()
                    ->first();
            }

            $number = $row->last_number + 1;
            DB::table('number_sequences')->where('id', $row->id)->update(['last_number' => $number, 'updated_at' => now()]);

            return $period === ''
                ? sprintf('%s%05d', $prefix, $number)
                : sprintf('%s/%s/%05d', $prefix, $period, $number);
        });
    }
}
