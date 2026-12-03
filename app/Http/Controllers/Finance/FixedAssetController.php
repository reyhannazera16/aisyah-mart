<?php

namespace App\Http\Controllers\Finance;

use App\Domain\Accounting\FixedAssetService;
use App\Domain\Support\CurrentBusiness;
use App\Domain\Support\Dec;
use App\Http\Controllers\Controller;
use App\Models\CashAccount;
use App\Models\FixedAsset;
use App\Models\FixedAssetDepreciation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Aset tetap & penyusutan. */
class FixedAssetController extends Controller
{
    public function __construct(private FixedAssetService $service) {}

    public function index(Request $request): Response
    {
        Gate::authorize('asset.view');
        $f = array_merge(['status' => 'active'], $request->only(['status']));
        $assets = FixedAsset::when($f['status'], fn ($w, $v) => $w->where('status', $v))->orderBy('code')->get();
        $lastPeriod = FixedAssetDepreciation::max('period');

        return Inertia::render('finance/assets', [
            'assets' => $assets->map(fn (FixedAsset $a) => ['id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'category' => $a->category, 'location' => $a->location,
                'acquisition_date' => $a->acquisition_date, 'cost' => $a->cost, 'residual_value' => $a->residual_value, 'useful_life_months' => $a->useful_life_months,
                'accumulated' => $a->accumulated_depreciation, 'book_value' => $a->bookValue(), 'monthly' => $a->monthly(), 'status' => $a->status,
                'acquisition' => FixedAsset::ACQUISITIONS[$a->acquisition] ?? $a->acquisition, 'disposed_at' => $a->disposed_at]),
            'totals' => ['cost' => Dec::sum($assets->pluck('cost')->all()), 'accumulated' => Dec::sum($assets->pluck('accumulated_depreciation')->all()),
                'book_value' => Dec::sum($assets->map(fn ($a) => $a->bookValue())->all())],
            'last_period' => $lastPeriod,
            'filters' => $f,
            'options' => [
                'acquisitions' => collect(FixedAsset::ACQUISITIONS)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
                'cash_accounts' => CashAccount::where('is_active', true)->orderBy('name')->get(['id', 'name', 'balance'])
                    ->map(fn ($a) => ['value' => (string) $a->id, 'label' => $a->name.' · saldo Rp'.number_format((float) $a->balance, 0, ',', '.')]),
                'categories' => FixedAsset::whereNotNull('category')->distinct()->orderBy('category')->pluck('category'),
            ],
            'can' => ['manage' => $request->user()->can('asset.manage')],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('asset.manage');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:191'], 'category' => ['nullable', 'string', 'max:60'], 'location' => ['nullable', 'string', 'max:100'],
            'acquisition' => ['required', Rule::in(array_keys(FixedAsset::ACQUISITIONS))],
            'acquisition_date' => ['required', 'date', 'before_or_equal:'.now()->addDay()->toDateString()],
            'depreciation_start' => ['nullable', 'date'],
            'cost' => ['required', 'numeric', 'gt:0', 'max:999999999999'], 'residual_value' => ['nullable', 'numeric', 'min:0'],
            'accumulated_depreciation' => ['nullable', 'numeric', 'min:0'],
            'useful_life_months' => ['required', 'integer', 'min:1', 'max:600'],
            'cash_account_id' => ['required_if:acquisition,cash', 'nullable', Rule::exists('cash_accounts', 'id')->where('business_id', CurrentBusiness::id())],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], ['cash_account_id.required_if' => 'Pilih akun kas/bank pembayaran.', 'useful_life_months.required' => 'Isi umur manfaat (bulan).']);
        $a = $this->service->create($data);

        return back()->with('success', "Aset {$a->code} {$a->name} dicatat.");
    }

    public function show(Request $request, FixedAsset $asset): Response
    {
        Gate::authorize('asset.view');
        $asset->load(['depreciations' => fn ($q) => $q->orderBy('period'), 'cashAccount:id,name']);

        return Inertia::render('finance/asset-show', [
            'asset' => array_merge($asset->toArray(), ['book_value' => $asset->bookValue(), 'monthly' => $asset->monthly(), 'acquisition_label' => FixedAsset::ACQUISITIONS[$asset->acquisition] ?? '']),
            'cash_accounts' => CashAccount::where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($a) => ['value' => (string) $a->id, 'label' => $a->name]),
            'can' => ['dispose' => $asset->status === 'active' && $request->user()->can('asset.manage')],
        ]);
    }

    public function depreciate(Request $request): RedirectResponse
    {
        Gate::authorize('asset.manage');
        $period = $request->validate(['period' => ['required', 'date_format:Y-m', 'before_or_equal:'.now()->format('Y-m')]])['period'];
        $r = $this->service->depreciate($period);

        return back()->with('success', $r['months'] ? "Penyusutan s/d {$period} dibukukan: Rp".number_format((float) $r['amount'], 0, ',', '.')." ({$r['assets']} aset, {$r['months']} bulan)." : 'Tidak ada penyusutan baru untuk periode ini.');
    }

    public function dispose(Request $request, FixedAsset $asset): RedirectResponse
    {
        Gate::authorize('asset.manage');
        $data = $request->validate(['date' => ['required', 'date'], 'proceeds' => ['nullable', 'numeric', 'min:0'],
            'cash_account_id' => ['nullable', Rule::exists('cash_accounts', 'id')->where('business_id', CurrentBusiness::id())], 'note' => ['nullable', 'string', 'max:191']]);
        $this->service->dispose($asset, $data);

        return back()->with('success', 'Aset dilepas; laba/rugi pelepasan dibukukan.');
    }
}
