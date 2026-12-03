<?php

namespace App\Http\Controllers\Master;

use App\Domain\Settings\NumberSequence;
use App\Domain\Support\CurrentBusiness;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\PriceLevel;
use App\Models\Supplier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Supplier & Pelanggan (Mitra Bisnis).
 */
class PartnerController extends Controller
{
    private const TYPES = [
        'suppliers' => ['model' => Supplier::class, 'perm' => 'supplier', 'seq' => 'supplier', 'title' => 'Supplier', 'singular' => 'supplier',
            'guard' => [['purchase_orders', 'supplier_id'], ['purchase_invoices', 'supplier_id']]],
        'customers' => ['model' => Customer::class, 'perm' => 'customer', 'seq' => 'customer', 'title' => 'Pelanggan', 'singular' => 'pelanggan',
            'guard' => [['sales', 'customer_id']]],
    ];

    private function type(Request $request): array
    {
        $key = $request->route('type');

        return self::TYPES[$key] + ['key' => $key];
    }

    public function index(Request $request): Response
    {
        $t = $this->type($request);
        Gate::authorize($t['perm'].'.view');

        $q = trim((string) $request->query('q', ''));
        $status = $request->query('status', 'active');
        $rows = $t['model']::query()
            ->when($t['key'] === 'customers', fn ($w) => $w->with('priceLevel:id,name'))
            ->when($q !== '', fn ($w) => $w->where(fn ($s) => $s
                ->where('name', 'like', "%{$q}%")->orWhere('code', 'like', "%{$q}%")
                ->orWhere('phone', 'like', "%{$q}%")->orWhere('city', 'like', "%{$q}%")))
            ->when($status !== 'all', fn ($w) => $w->where('is_active', $status === 'active'))
            ->orderBy('name')
            ->paginate(20)->withQueryString();

        return Inertia::render('master/partners', [
            'type' => $t['key'],
            'meta' => ['title' => $t['title'], 'singular' => $t['singular']],
            'rows' => $rows,
            'filters' => ['q' => $q, 'status' => $status],
            'options' => [
                'price_levels' => PriceLevel::orderBy('name')->get(['id', 'name'])->map(fn ($p) => ['value' => (string) $p->id, 'label' => $p->name]),
                'salesmen' => Employee::where('is_salesman', true)->where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($p) => ['value' => (string) $p->id, 'label' => $p->name]),
            ],
            'defaults' => [
                'term_type' => CurrentBusiness::get()?->setting($t['key'] === 'suppliers' ? 'supplier_default_term_type' : 'customer_default_term_type'),
                'term_days' => CurrentBusiness::get()?->setting($t['key'] === 'suppliers' ? 'supplier_default_term_days' : 'customer_default_term_days'),
            ],
            'can' => ['manage' => $request->user()->can($t['perm'].'.manage')],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $t = $this->type($request);
        Gate::authorize($t['perm'].'.manage');

        $data = $this->validated($request, $t);
        $data['code'] = ($data['code'] ?? null) ?: NumberSequence::next($t['seq'], periodic: false);
        $t['model']::create($data);

        return back()->with('success', ucfirst($t['singular']).' berhasil ditambahkan.');
    }

    public function update(Request $request): RedirectResponse
    {
        $t = $this->type($request);
        Gate::authorize($t['perm'].'.manage');

        $model = $t['model']::findOrFail($request->route('id'));
        $data = $this->validated($request, $t, $model->id);
        $data['code'] = ($data['code'] ?? null) ?: $model->code;
        $model->update($data);

        return back()->with('success', ucfirst($t['singular']).' berhasil diperbarui.');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $t = $this->type($request);
        Gate::authorize($t['perm'].'.manage');

        $model = $t['model']::findOrFail($request->route('id'));
        foreach ($t['guard'] as [$table, $col]) {
            if (Schema::hasTable($table) && DB::table($table)->where($col, $model->id)->exists()) {
                $model->update(['is_active' => false]);

                return back()->with('success', ucfirst($t['singular']).' sudah memiliki transaksi, sehingga dinonaktifkan (tidak dihapus) agar histori tetap utuh.');
            }
        }
        $model->delete();

        return back()->with('success', ucfirst($t['singular']).' berhasil dihapus.');
    }

    private function validated(Request $request, array $t, ?int $ignoreId = null): array
    {
        $table = $t['key'];
        $bid = CurrentBusiness::id();
        $rules = [
            'code' => ['nullable', 'string', 'max:30', 'alpha_dash', Rule::unique($table, 'code')->where('business_id', $bid)->whereNull('deleted_at')->ignore($ignoreId)],
            'name' => ['required', 'string', 'max:150'],
            'contact_person' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+\-\s()]+$/'],
            'email' => ['nullable', 'email', 'max:150'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'tax_number' => ['nullable', 'string', 'max:40'],
            'term_type' => ['required', Rule::in(['cash', 'credit'])],
            'term_days' => ['required_if:term_type,credit', 'nullable', 'integer', 'min:0', 'max:365'],
            'credit_limit' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'is_taxable' => ['boolean'],
            'price_includes_tax' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['boolean'],
        ];
        if ($table === 'customers') {
            $rules['price_level_id'] = ['nullable', Rule::exists('price_levels', 'id')->where('business_id', $bid)];
            $rules['salesman_id'] = ['nullable', Rule::exists('employees', 'id')->where('business_id', $bid)];
        } else {
            $rules['bank_name'] = ['nullable', 'string', 'max:100'];
            $rules['bank_account_number'] = ['nullable', 'string', 'max:40'];
            $rules['bank_account_name'] = ['nullable', 'string', 'max:100'];
        }

        if ($request->filled('code')) {
            $request->merge(['code' => strtoupper(trim($request->input('code')))]);
        }

        $data = $request->validate($rules, [
            'name.required' => 'Nama wajib diisi.',
            'code.unique' => 'Kode sudah dipakai.',
            'code.alpha_dash' => 'Kode hanya boleh huruf, angka, strip (tanpa spasi).',
            'phone.regex' => 'Nomor telepon hanya boleh angka, +, -, spasi. Contoh: 0812-3456-7890',
            'email.email' => 'Format email tidak valid. Contoh: nama@email.com',
            'term_days.required_if' => 'Lama termin wajib diisi untuk pembayaran tempo.',
        ]);

        $data['term_days'] = $data['term_type'] === 'credit' ? (int) ($data['term_days'] ?? 0) : 0;
        $data['credit_limit'] = $data['credit_limit'] ?? 0;
        foreach (['is_taxable', 'price_includes_tax', 'is_active'] as $b) {
            $data[$b] = $request->boolean($b, $b === 'is_active');
        }

        return $data;
    }
}
