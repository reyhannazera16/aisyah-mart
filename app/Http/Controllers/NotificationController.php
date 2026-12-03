<?php

namespace App\Http\Controllers;

use App\Models\CashVoucher;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\Sale;
use App\Models\StockOpname;
use App\Models\StockTransfer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Notifikasi dihitung langsung dari data (selalu akurat, tanpa antrian): jatuh tempo, stok menipis, persetujuan tertunda.
 * Hanya menampilkan hal yang boleh dilihat user.
 */
class NotificationController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $u = $request->user();
        $today = now()->toDateString();
        $items = [];
        $push = function (bool $allowed, int $count, string $type, string $title, string $text, string $url, string $tone = 'warning') use (&$items) {
            if ($allowed && $count > 0) {
                $items[] = compact('type', 'title', 'text', 'url', 'tone', 'count');
            }
        };

        if ($u->can('finance.view') || $u->can('sale.view')) {
            $overdue = Sale::where('status', 'posted')->where('balance_due', '>', 0)->where('due_date', '<', $today);
            $push(true, (clone $overdue)->count(), 'receivable_overdue', 'Piutang terlambat', 'Rp'.number_format((float) (clone $overdue)->sum('balance_due'), 0, ',', '.').' melewati jatuh tempo', '/finance/aging/receivable', 'danger');
        }
        if ($u->can('purchase.view') || $u->can('finance.view')) {
            $due = PurchaseInvoice::where('status', 'posted')->where('balance_due', '>', 0)->where('due_date', '<=', now()->addDays(3)->toDateString());
            $push(true, (clone $due)->count(), 'payable_due', 'Hutang jatuh tempo', 'Rp'.number_format((float) (clone $due)->sum('balance_due'), 0, ',', '.').' jatuh tempo ≤ 3 hari / terlambat', '/purchases/invoices?overdue=1');
            $push($u->can('purchase.approve'), PurchaseOrder::where('status', 'draft')->count(), 'po_draft', 'PO menunggu persetujuan', 'Purchase Order berstatus draft', '/purchases/orders?status=draft', 'info');
        }
        if ($u->can('inventory.view')) {
            $low = Product::where('is_active', true)->where('track_stock', true)->where('has_variants', false)->where('min_stock', '>', 0)->whereColumn('stock_qty', '<=', 'min_stock')->count();
            $push(true, $low, 'low_stock', 'Stok menipis', 'Produk di bawah stok minimum', '/inventory?status=low');
            $push($u->can('inventory.transfer_approve'), StockTransfer::where('status', 'requested')->count(), 'transfer', 'Transfer menunggu persetujuan', 'Pengajuan transfer gudang', '/inventory/transfers', 'info');
            $push($u->can('inventory.opname_approve'), StockOpname::where('status', 'submitted')->count(), 'opname', 'Opname menunggu persetujuan', 'Hasil stock opname diajukan', '/inventory/opnames', 'info');
        }
        $push($u->can('finance.expense_approve'), CashVoucher::where('status', 'pending')->count(), 'expense', 'Biaya menunggu persetujuan', 'Pengajuan biaya', '/finance/vouchers?status=pending', 'info');

        return response()->json(['items' => $items, 'count' => array_sum(array_column($items, 'count'))]);
    }
}
