<?php

namespace App\Http\Controllers\Sales;

use App\Domain\Accounting\CashVoucherService;
use App\Domain\Inventory\InventoryException;
use App\Domain\Sales\PosSessionService;
use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Dec;
use App\Http\Controllers\Controller;
use App\Models\CashAccount;
use App\Models\CashVoucher;
use App\Models\ExpenseCategory;
use App\Models\PosHeldCart;
use App\Models\PosSession;
use App\Models\Sale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Alat kasir selama shift (setara Bee POS): transaksi ditunda/antrian, kas masuk/keluar,
 * riwayat transaksi shift untuk cetak ulang/retur.
 */
class PosToolsController extends Controller
{
    private function session(Request $request): PosSession
    {
        Gate::authorize('sale.pos');

        return PosSession::where('user_id', $request->user()->id)->where('status', 'open')->first()
            ?? throw new InventoryException('Buka kasir terlebih dahulu.');
    }

    // ── Transaksi ditunda ──

    public function held(Request $request): JsonResponse
    {
        $s = $this->session($request);

        return response()->json(PosHeldCart::where('pos_session_id', $s->id)->latest('id')->get()
            ->map(fn (PosHeldCart $c) => ['id' => $c->id, 'label' => $c->label, 'total' => $c->total, 'items' => count($c->cart['lines'] ?? []), 'cart' => $c->cart, 'at' => $c->created_at]));
    }

    public function hold(Request $request): JsonResponse
    {
        $s = $this->session($request);
        $data = $request->validate([
            'label' => ['nullable', 'string', 'max:60'],
            'total' => ['nullable', 'numeric', 'min:0'],
            'cart' => ['required', 'array'],
            'cart.lines' => ['required', 'array', 'min:1', 'max:300'],
            'cart.lines.*.product_id' => ['required', 'integer'],
            'cart.lines.*.qty' => ['required', 'numeric', 'gt:0'],
        ], ['cart.lines.required' => 'Keranjang kosong, tidak ada yang ditunda.']);
        if (PosHeldCart::where('pos_session_id', $s->id)->count() >= 30) {
            throw new InventoryException('Maksimal 30 transaksi tertunda. Selesaikan atau hapus yang lama.');
        }
        $n = PosHeldCart::where('pos_session_id', $s->id)->count() + 1;
        $cart = PosHeldCart::create(['pos_session_id' => $s->id, 'label' => trim($data['label'] ?? '') ?: "Antrian {$n}", 'cart' => $data['cart'], 'total' => $data['total'] ?? 0]);

        return response()->json(['id' => $cart->id, 'label' => $cart->label]);
    }

    public function recall(Request $request, PosHeldCart $cart): JsonResponse
    {
        $s = $this->session($request);
        abort_unless((int) $cart->pos_session_id === (int) $s->id, 404);
        $data = $cart->cart;
        $cart->delete();

        return response()->json($data);
    }

    // ── Kas masuk / keluar selama shift ──

    public function cash(Request $request): JsonResponse
    {
        $s = $this->session($request);
        Gate::authorize('sale.pos_cash');
        $bid = CurrentBusiness::id();
        $kind = $request->input('kind');
        $data = $request->validate([
            'kind' => ['required', Rule::in(['expense', 'deposit', 'topup'])],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'description' => ['required', 'string', 'max:255'],
            'expense_category_id' => [Rule::requiredIf($kind === 'expense'), 'nullable', Rule::exists('expense_categories', 'id')->where('business_id', $bid)],
            'other_account_id' => [Rule::requiredIf($kind !== 'expense'), 'nullable', 'different:'.$s->cash_account_id, Rule::exists('cash_accounts', 'id')->where('business_id', $bid)],
        ], ['expense_category_id.required' => 'Pilih jenis biaya.', 'other_account_id.required' => 'Pilih akun kas/bank lawan.', 'description.required' => 'Isi keterangan.']);
        if ((int) ($data['other_account_id'] ?? 0) === (int) $s->cash_account_id) {
            throw new InventoryException('Akun lawan harus berbeda dengan laci kasir.');
        }
        if ($kind !== 'topup') {
            $expected = app(PosSessionService::class)->expectedCash($s);
            if (Dec::cmp($data['amount'], $expected) > 0) {
                throw new InventoryException('Uang di laci (perkiraan Rp'.number_format((float) $expected, 0, ',', '.').') tidak cukup.');
            }
        }
        $voucher = app(CashVoucherService::class)->create(match ($kind) {
            'expense' => ['type' => 'expense', 'cash_account_id' => $s->cash_account_id, 'expense_category_id' => $data['expense_category_id']],
            'deposit' => ['type' => 'transfer', 'cash_account_id' => $s->cash_account_id, 'to_cash_account_id' => $data['other_account_id']],
            default => ['type' => 'transfer', 'cash_account_id' => $data['other_account_id'], 'to_cash_account_id' => $s->cash_account_id],
        } + ['date' => now()->toDateString(), 'amount' => $data['amount'], 'description' => "[Kasir {$s->number}] {$data['description']}", 'pos_session_id' => $s->id]);

        return response()->json(['number' => $voucher->number, 'status' => $voucher->status,
            'message' => $voucher->status === 'pending' ? "{$voucher->number} menunggu persetujuan; uang belum dihitung keluar dari laci." : "{$voucher->number} tercatat.",
            'expected_cash' => app(PosSessionService::class)->expectedCash($s)]);
    }

    public function cashOptions(Request $request): JsonResponse
    {
        $s = $this->session($request);

        return response()->json([
            'categories' => ExpenseCategory::where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($c) => ['value' => (string) $c->id, 'label' => $c->name]),
            'accounts' => CashAccount::where('is_active', true)->whereKeyNot($s->cash_account_id)->orderBy('name')->get(['id', 'name'])->map(fn ($c) => ['value' => (string) $c->id, 'label' => $c->name]),
            'movements' => CashVoucher::where('pos_session_id', $s->id)->latest('id')->get(['id', 'number', 'type', 'amount', 'description', 'status', 'cash_account_id'])
                ->map(fn ($v) => ['number' => $v->number, 'amount' => $v->amount, 'description' => $v->description, 'status' => $v->status,
                    'direction' => $v->type === 'transfer' && (int) $v->cash_account_id !== (int) $s->cash_account_id ? 'in' : 'out']),
        ]);
    }

    // ── Riwayat transaksi shift (cetak ulang, lihat, retur) ──

    public function transactions(Request $request): JsonResponse
    {
        $s = $this->session($request);
        $paper = CurrentBusiness::get()->setting('receipt_paper', '80mm');

        return response()->json(Sale::with('customer:id,name')->where('pos_session_id', $s->id)->latest('id')->limit(200)
            ->get(['id', 'number', 'date', 'total', 'status', 'customer_id', 'payment_status', 'returned_amount', 'offline_id'])
            ->map(fn (Sale $x) => ['id' => $x->id, 'number' => $x->number, 'date' => $x->date, 'total' => $x->total, 'status' => $x->status, 'customer' => $x->customer?->name,
                'returned' => $x->returned_amount, 'offline' => (bool) $x->offline_id,
                'print_url' => route('sales.print', ['sale' => $x->id, 'paper' => $paper, 'reprint' => 1]), 'url' => route('sales.show', $x)]));
    }
}
