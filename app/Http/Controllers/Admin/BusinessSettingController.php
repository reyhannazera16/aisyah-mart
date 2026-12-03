<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Audit\AuditLogger;
use App\Domain\Support\CurrentBusiness;
use App\Http\Controllers\Controller;
use App\Http\Controllers\QrisController;
use App\Models\BusinessSetting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class BusinessSettingController extends Controller
{
    public function edit(Request $request): Response
    {
        Gate::authorize('settings.view');
        $business = CurrentBusiness::get();
        $stored = BusinessSetting::where('business_id', $business->id)->pluck('value', 'key');
        $values = collect(config('business_defaults'))->map(fn ($d, $k) => $stored->has($k) ? $stored[$k] : $d);

        return Inertia::render('admin/settings', [
            'business' => array_merge($business->only(['name', 'legal_name', 'address', 'city', 'phone', 'email', 'tax_number', 'costing_method', 'locked_until']), [
                'logo_url' => $business->logo_path ? Storage::url($business->logo_path) : null,
                'costing_locked' => $this->costingLocked(),
            ]),
            'settings' => $values,
            'qris' => QrisController::info(),
            'can' => ['manage' => $request->user()->can('settings.manage'), 'costing' => $request->user()->can('settings.costing'), 'negative_stock' => $request->user()->can('inventory.allow_negative')],
        ]);
    }

    public function updateBusiness(Request $request): RedirectResponse
    {
        Gate::authorize('settings.manage');
        $business = CurrentBusiness::get();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'legal_name' => ['nullable', 'string', 'max:150'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:150'],
            'tax_number' => ['nullable', 'string', 'max:40'],
            'logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:1024'],
        ], ['logo.max' => 'Ukuran logo maksimal 1 MB.', 'logo.mimes' => 'Logo harus PNG, JPG, atau WEBP.']);

        unset($data['logo']);
        $business->fill($data);
        if ($request->hasFile('logo')) {
            $path = $request->file('logo')->storeAs('logos', Str::uuid().'.'.$request->file('logo')->extension(), 'public');
            if ($business->logo_path) {
                Storage::disk('public')->delete($business->logo_path);
            }
            $business->logo_path = $path;
        }
        $business->save();

        return back()->with('success', 'Profil bisnis berhasil disimpan.');
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        Gate::authorize('settings.manage');
        $defaults = config('business_defaults');
        $rules = [];
        foreach ($defaults as $key => $default) {
            $rules["settings.$key"] = match (true) {
                is_bool($default) => ['sometimes', 'boolean'],
                is_int($default) || is_float($default) => ['sometimes', 'numeric', 'min:0', 'max:1000000000'],
                is_array($default) => ['sometimes', 'array', 'max:6'],
                default => ['sometimes', 'nullable', 'string', 'max:500'],
            };
        }
        $rules['settings.receipt_paper'] = ['sometimes', Rule::in(['58mm', '80mm', 'A4'])];
        $rules['settings.supplier_default_term_type'] = ['sometimes', Rule::in(['cash', 'credit'])];
        $rules['settings.customer_default_term_type'] = ['sometimes', Rule::in(['cash', 'credit'])];
        $input = $request->validate($rules)['settings'] ?? [];

        if (array_key_exists('allow_negative_stock', $input) && $input['allow_negative_stock'] && ! $request->user()->can('inventory.allow_negative')) {
            abort(403, 'Hanya administrator yang dapat mengizinkan stok negatif.');
        }

        $bid = CurrentBusiness::id();
        DB::transaction(function () use ($input, $defaults, $bid) {
            $old = BusinessSetting::where('business_id', $bid)->pluck('value', 'key');
            $changedOld = [];
            $changedNew = [];
            foreach ($input as $key => $value) {
                $value = is_bool($defaults[$key]) ? (bool) $value : (is_int($defaults[$key]) ? (int) $value : $value);
                $prev = $old->has($key) ? $old[$key] : $defaults[$key];
                if ($prev === $value) {
                    continue;
                }
                BusinessSetting::updateOrCreate(['business_id' => $bid, 'key' => $key], ['value' => $value]);
                $changedOld[$key] = $prev;
                $changedNew[$key] = $value;
            }
            if ($changedNew) {
                AuditLogger::log('settings_changed', CurrentBusiness::get(), 'Pengaturan bisnis diubah', $changedOld, $changedNew);
            }
        });

        return back()->with('success', 'Pengaturan berhasil disimpan.');
    }

    /**
     * Metode HPP hanya boleh diubah sebelum ada pergerakan stok, oleh pemegang izin settings.costing, wajib alasan.
     */
    public function updateCosting(Request $request): RedirectResponse
    {
        Gate::authorize('settings.costing');
        $data = $request->validate([
            'costing_method' => ['required', Rule::in(['moving_average', 'fifo'])],
            'reason' => ['required', 'string', 'min:10', 'max:255'],
            'password' => ['required', 'current_password'],
        ], ['reason.required' => 'Alasan perubahan wajib diisi.', 'reason.min' => 'Alasan minimal 10 karakter.', 'password.current_password' => 'Password salah.']);

        if ($this->costingLocked()) {
            return back()->with('error', 'Metode HPP tidak dapat diubah karena sudah ada transaksi stok. Perubahan di tengah periode akan membuat HPP tidak konsisten.');
        }

        $business = CurrentBusiness::get();
        $old = $business->costing_method;
        $business->forceFill(['costing_method' => $data['costing_method']])->saveQuietly();
        AuditLogger::log('settings_changed', $business, 'Metode HPP diubah', ['costing_method' => $old], ['costing_method' => $data['costing_method']], $data['reason']);

        return back()->with('success', 'Metode HPP berhasil diubah.');
    }

    private function costingLocked(): bool
    {
        return Schema::hasTable('stock_movements') && DB::table('stock_movements')->where('business_id', CurrentBusiness::id())->exists();
    }
}
