<?php

namespace App\Http\Controllers\Sales;

use App\Domain\Support\CurrentBusiness;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Promotion;
use App\Models\SaleItem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PromotionController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('sale.view');
        $promos = Promotion::latest('id')->paginate(25);
        $productNames = Product::whereIn('id', $promos->getCollection()->flatMap(fn ($p) => $p->product_ids ?? [])->unique())->pluck('name', 'id');

        return Inertia::render('sales/promotions', [
            'promotions' => $promos->through(fn (Promotion $p) => array_merge($p->toArray(), [
                'products' => collect($p->product_ids ?? [])->map(fn ($id) => ['value' => (string) $id, 'label' => $productNames[$id] ?? '#'.$id])->values(),
                'running' => $p->is_active && (! $p->starts_at || $p->starts_at->isPast()) && (! $p->ends_at || $p->ends_at->isFuture()),
            ])),
            'categories' => ProductCategory::orderBy('name')->get(['id', 'name'])->map(fn ($c) => ['value' => (string) $c->id, 'label' => $c->name]),
            'branches' => Branch::orderBy('name')->get(['id', 'name'])->map(fn ($c) => ['value' => (string) $c->id, 'label' => $c->name]),
            'can' => ['manage' => $request->user()->can('promo.manage')],
        ]);
    }

    public function store(Request $request, ?Promotion $promotion = null): RedirectResponse
    {
        Gate::authorize('promo.manage');
        $bid = CurrentBusiness::id();
        if ($request->filled('code')) {
            $request->merge(['code' => strtoupper(trim($request->input('code')))]);
        }
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40', 'alpha_dash', Rule::unique('promotions', 'code')->where('business_id', $bid)->ignore($promotion?->id)],
            'name' => ['required', 'string', 'max:150'],
            'type' => ['required', Rule::in(['percent', 'amount', 'buy_x_get_y'])],
            'value' => ['required_unless:type,buy_x_get_y', 'nullable', 'numeric', 'min:0', $request->input('type') === 'percent' ? 'max:100' : 'max:999999999'],
            'buy_qty' => ['required_if:type,buy_x_get_y', 'nullable', 'numeric', 'gt:0'],
            'free_qty' => ['required_if:type,buy_x_get_y', 'nullable', 'numeric', 'gt:0'],
            'min_qty' => ['nullable', 'numeric', 'gt:0'],
            'scope' => ['required', Rule::in(['products', 'categories', 'all'])],
            'product_ids' => ['required_if:scope,products', 'array'],
            'product_ids.*' => [Rule::exists('products', 'id')->where('business_id', $bid)],
            'category_ids' => ['required_if:scope,categories', 'array'],
            'category_ids.*' => [Rule::exists('product_categories', 'id')->where('business_id', $bid)],
            'branch_id' => ['nullable', Rule::exists('branches', 'id')->where('business_id', $bid)],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'priority' => ['required', 'integer', 'min:1', 'max:99'],
            'is_active' => ['boolean'],
        ], [
            'code.unique' => 'Kode promo sudah dipakai.', 'value.required_unless' => 'Isi besar potongan.', 'buy_qty.required_if' => 'Isi jumlah beli.',
            'free_qty.required_if' => 'Isi jumlah gratis.', 'product_ids.required_if' => 'Pilih minimal satu produk.', 'category_ids.required_if' => 'Pilih minimal satu kategori.',
        ]);
        $data['value'] = $data['value'] ?? 0;
        $data['min_qty'] = $data['min_qty'] ?? 1;
        $data['is_active'] = $request->boolean('is_active', true);
        $data['product_ids'] = $data['scope'] === 'products' ? array_map('intval', $data['product_ids'] ?? []) : null;
        $data['category_ids'] = $data['scope'] === 'categories' ? array_map('intval', $data['category_ids'] ?? []) : null;

        $promotion?->exists ? $promotion->update($data) : Promotion::create($data);

        return back()->with('success', 'Promo disimpan. Otomatis berlaku di kasir & invoice selama periode aktif.');
    }

    public function destroy(Promotion $promotion): RedirectResponse
    {
        Gate::authorize('promo.manage');
        if (SaleItem::where('promotion_id', $promotion->id)->exists()) {
            $promotion->update(['is_active' => false]);

            return back()->with('success', 'Promo sudah pernah dipakai, sehingga dinonaktifkan (tidak dihapus).');
        }
        $promotion->delete();

        return back()->with('success', 'Promo dihapus.');
    }
}
