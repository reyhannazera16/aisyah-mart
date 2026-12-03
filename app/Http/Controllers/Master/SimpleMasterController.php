<?php

namespace App\Http\Controllers\Master;

use App\Domain\Catalog\MasterRegistry;
use App\Domain\Support\CurrentBusiness;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CashAccount;
use App\Models\Customer;
use App\Models\ProductCategory;
use App\Models\Project;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class SimpleMasterController extends Controller
{
    public function index(Request $request, string $entity): Response
    {
        $def = MasterRegistry::get($entity);
        Gate::authorize($def['view']);

        $q = trim((string) $request->query('q', ''));
        $query = $def['model']::query()->where($def['where'] ?? [])->latest('id');
        if ($q !== '') {
            $query->where(function ($w) use ($def, $q) {
                foreach ($def['search'] as $col) {
                    $w->orWhere($col, 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%');
                }
            });
        }

        $fields = collect($def['fields'])->map(fn ($f) => collect($f)->except(['rules', 'unique', 'single_true'])->all())->all();

        return Inertia::render('master/simple', [
            'entity' => $entity,
            'meta' => collect($def)->only(['title', 'singular', 'description', 'group'])->all(),
            'fields' => $fields,
            'rows' => $query->paginate(20)->withQueryString(),
            'filters' => ['q' => $q],
            'options' => $this->options($def),
            'can' => ['manage' => $request->user()->can($def['manage'])],
        ]);
    }

    public function store(Request $request, string $entity): RedirectResponse
    {
        $def = MasterRegistry::get($entity);
        Gate::authorize($def['manage']);

        $data = $this->validated($request, $def);
        DB::transaction(function () use ($def, $data) {
            $this->clearSingleTrue($def, $data);
            $def['model']::create($data);
        });

        return back()->with('success', ucfirst($def['singular']).' berhasil ditambahkan.');
    }

    public function update(Request $request, string $entity, int $id): RedirectResponse
    {
        $def = MasterRegistry::get($entity);
        Gate::authorize($def['manage']);

        /** @var Model $model */
        $model = $def['model']::where($def['where'] ?? [])->findOrFail($id); // global scope bisnis mencegah akses data bisnis lain
        $data = $this->validated($request, $def, $model);

        if (($data['parent_id'] ?? null) === $model->getKey()) {
            return back()->withErrors(['parent_id' => 'Kategori tidak boleh menjadi induk dirinya sendiri.']);
        }

        DB::transaction(function () use ($def, $data, $model) {
            $this->clearSingleTrue($def, $data, $model->getKey());
            $model->update($data);
        });

        return back()->with('success', ucfirst($def['singular']).' berhasil diperbarui.');
    }

    public function destroy(string $entity, int $id): RedirectResponse
    {
        $def = MasterRegistry::get($entity);
        Gate::authorize($def['manage']);

        $model = $def['model']::where($def['where'] ?? [])->findOrFail($id);

        foreach ($def['guard_delete'] as [$table, $column]) {
            if (Schema::hasTable($table) && DB::table($table)->where($column, $model->getKey())->exists()) {
                return back()->with('error', ucfirst($def['singular']).' tidak dapat dihapus karena sudah dipakai. Nonaktifkan saja bila tidak digunakan lagi.');
            }
        }

        $model->delete();

        return back()->with('success', ucfirst($def['singular']).' berhasil dihapus.');
    }

    private function validated(Request $request, array $def, ?Model $model = null): array
    {
        $rules = [];
        $table = (new $def['model'])->getTable();
        foreach ($def['fields'] as $f) {
            if (! empty($f['uppercase']) && $request->filled($f['name'])) {
                $request->merge([$f['name'] => strtoupper(trim((string) $request->input($f['name'])))]);
            }
            $r = $f['rules'];
            if (! empty($f['unique'])) {
                $unique = Rule::unique($table, $f['name'])->where('business_id', CurrentBusiness::id());
                if (in_array('deleted_at', Schema::getColumnListing($table), true)) {
                    $unique->whereNull('deleted_at');
                }
                $r[] = $model ? $unique->ignore($model->getKey()) : $unique;
            }
            $refTables = ['warehouses' => 'warehouses', 'customers' => 'customers', 'categories' => 'product_categories', 'branches' => 'branches', 'cash_accounts' => 'cash_accounts', 'expense_accounts' => 'accounts'];
            if ($f['type'] === 'select' && isset($refTables[$f['options']])) {
                $r[] = Rule::exists($refTables[$f['options']], 'id')->where('business_id', CurrentBusiness::id());
            }
            $rules[$f['name']] = $r;
        }

        $messages = [
            'required' => ':attribute wajib diisi.',
            'unique' => ':attribute sudah dipakai, gunakan yang lain.',
            'max' => ':attribute maksimal :max karakter.',
            'alpha_dash' => ':attribute hanya boleh huruf, angka, strip, dan garis bawah (tanpa spasi).',
            'exists' => ':attribute tidak ditemukan.',
        ];
        $attributes = collect($def['fields'])->pluck('label', 'name')->all();

        $data = $request->validate($rules, $messages, $attributes);
        foreach ($def['fields'] as $f) {
            if ($f['type'] === 'boolean') {
                $data[$f['name']] = $request->boolean($f['name']);
            }
        }

        return $data;
    }

    private function clearSingleTrue(array $def, array $data, ?int $exceptId = null): void
    {
        foreach ($def['fields'] as $f) {
            if (! empty($f['single_true']) && ! empty($data[$f['name']])) {
                $def['model']::query()->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))->where($def['where'] ?? [])->update([$f['name'] => false]);
            }
        }
    }

    private function options(array $def): array
    {
        $opts = [];
        foreach ($def['fields'] as $f) {
            if ($f['type'] !== 'select') {
                continue;
            }
            $opts[$f['options']] = match ($f['options']) {
                'categories' => ProductCategory::orderBy('name')->get(['id', 'name'])->map(fn ($c) => ['value' => (string) $c->id, 'label' => $c->name]),
                'branches' => Branch::orderBy('name')->get(['id', 'name'])->map(fn ($c) => ['value' => (string) $c->id, 'label' => $c->name]),
                'cash_accounts' => CashAccount::where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($c) => ['value' => (string) $c->id, 'label' => $c->name]),
                'expense_accounts' => Account::where('is_postable', true)->whereIn('type', ['expense', 'other_expense', 'cogs'])->orderBy('code')->get(['id', 'code', 'name'])->map(fn ($a) => ['value' => (string) $a->id, 'label' => "{$a->code} · {$a->name}"]),
                'warehouses' => Warehouse::where('is_transit', false)->orderBy('name')->get(['id', 'name'])->map(fn ($c) => ['value' => (string) $c->id, 'label' => $c->name]),
                'customers' => Customer::orderBy('name')->limit(2000)->get(['id', 'name'])->map(fn ($c) => ['value' => (string) $c->id, 'label' => $c->name]),
                'project_statuses' => collect(Project::STATUSES)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
                'label_types' => collect(['barcode' => 'Label barcode', 'shelf' => 'Label rak (harga)'])->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
                'cash_types' => collect(['cash' => 'Kas tunai', 'bank' => 'Rekening bank', 'ewallet' => 'E-wallet'])->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
                'payment_types' => collect(['cash' => 'Tunai', 'bank_transfer' => 'Transfer Bank', 'qris' => 'QRIS', 'card' => 'Kartu Debit/Kredit', 'ewallet' => 'E-Wallet', 'credit' => 'Tempo/Piutang', 'other' => 'Lainnya'])
                    ->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
                default => [],
            };
        }

        return $opts;
    }
}
