<?php

namespace App\Http\Requests\Master;

use App\Domain\Support\CurrentBusiness;
use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can($this->route('product') ? 'product.update' : 'product.create');
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'sku' => strtoupper(trim((string) $this->input('sku'))),
            'units' => is_string($this->input('units')) ? json_decode($this->input('units'), true) : $this->input('units', []),
            'prices' => is_string($this->input('prices')) ? json_decode($this->input('prices'), true) : $this->input('prices', []),
            'suppliers' => is_string($this->input('suppliers')) ? json_decode($this->input('suppliers'), true) : $this->input('suppliers', []),
            'bundle_items' => is_string($this->input('bundle_items')) ? json_decode($this->input('bundle_items'), true) : $this->input('bundle_items', []),
            'variants' => is_string($this->input('variants')) ? json_decode($this->input('variants'), true) : $this->input('variants', []),
        ]);
    }

    public function rules(): array
    {
        $bid = CurrentBusiness::id();
        $id = $this->route('product')?->id;
        $exists = fn (string $table) => Rule::exists($table, 'id')->where('business_id', $bid);

        return [
            'sku' => ['required', 'string', 'max:60', 'regex:/^[A-Z0-9\-_.\/]+$/', Rule::unique('products', 'sku')->where('business_id', $bid)->whereNull('deleted_at')->ignore($id)],
            'name' => ['required', 'string', 'max:191'],
            'type' => ['required', Rule::in(array_keys(Product::TYPES))],
            'category_id' => ['nullable', $exists('product_categories')],
            'brand_id' => ['nullable', $exists('brands')],
            'base_unit_id' => ['required', $exists('units')],
            'description' => ['nullable', 'string', 'max:2000'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'last_purchase_price' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'selling_price' => ['required', 'numeric', 'min:0', 'max:9999999999'],
            'min_stock' => ['nullable', 'numeric', 'min:0'],
            'max_stock' => ['nullable', 'numeric', 'min:0'],
            'rack_location' => ['nullable', 'string', 'max:60'],
            'track_stock' => ['boolean'],
            'container_product_id' => ['nullable', Rule::exists('products', 'id')->where('business_id', $bid)->where('track_stock', true)->whereNull('deleted_at'), Rule::notIn(array_filter([$id]))],
            'is_purchasable' => ['boolean'],
            'is_sellable' => ['boolean'],
            'show_in_pos' => ['boolean'],
            'use_serial' => ['boolean'],
            'purchase_tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'sales_tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'is_active' => ['boolean'],

            'units' => ['array', 'max:5'],
            'units.*.unit_id' => ['required', $exists('units'), 'distinct'],
            'units.*.conversion' => ['required', 'numeric', 'gt:0'],
            'units.*.barcode' => ['nullable', 'string', 'max:60', 'distinct'],
            'units.*.selling_price' => ['nullable', 'numeric', 'min:0'],
            'units.*.is_default_sale' => ['boolean'],
            'units.*.is_default_purchase' => ['boolean'],

            'prices' => ['array'],
            'prices.*.unit_id' => ['required', $exists('units')],
            'prices.*.price_level_id' => ['required', $exists('price_levels')],
            'prices.*.min_qty' => ['nullable', 'numeric', 'gt:0'],
            'prices.*.price' => ['nullable', 'numeric', 'min:0'],
            'prices.*.discount' => ['nullable', 'numeric', 'min:0'],

            'suppliers' => ['array'],
            'suppliers.*.supplier_id' => ['required', $exists('suppliers'), 'distinct'],
            'suppliers.*.supplier_sku' => ['nullable', 'string', 'max:60'],
            'suppliers.*.last_price' => ['nullable', 'numeric', 'min:0'],
            'suppliers.*.lead_time_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'suppliers.*.is_primary' => ['boolean'],

            'bundle_items' => ['array', Rule::requiredIf($this->input('type') === 'bundle'), $this->input('type') === 'bundle' ? 'min:1' : 'min:0'],
            'bundle_items.*.component_id' => ['required', $exists('products'), 'distinct'],
            'bundle_items.*.qty' => ['required', 'numeric', 'gt:0'],

            'variants' => ['array', 'max:200'],
            'variants.*.id' => ['nullable', 'integer'],
            'variants.*.variant_name' => ['required', 'string', 'max:100'],
            'variants.*.sku' => ['required', 'string', 'max:60', 'distinct'],
            'variants.*.barcode' => ['nullable', 'string', 'max:60', 'distinct'],
            'variants.*.selling_price' => ['nullable', 'numeric', 'min:0'],
            'variants.*.purchase_price' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $v) {
            $bid = CurrentBusiness::id();
            $self = $this->route('product');
            $ownIds = $self ? array_merge([$self->id], $self->variants()->pluck('id')->all()) : [];

            // barcode unik di seluruh produk bisnis ini
            $barcodes = collect($this->input('units', []))->pluck('barcode')
                ->merge(collect($this->input('variants', []))->pluck('barcode'))->filter()->values();
            if ($barcodes->isNotEmpty()) {
                $used = DB::table('product_units')->join('products', 'products.id', '=', 'product_units.product_id')
                    ->where('products.business_id', $bid)->whereNull('products.deleted_at')
                    ->whereIn('product_units.barcode', $barcodes)
                    ->when($ownIds, fn ($q) => $q->whereNotIn('products.id', $ownIds))
                    ->pluck('product_units.barcode');
                foreach ($used as $b) {
                    $v->errors()->add('units', "Barcode {$b} sudah dipakai produk lain.");
                }
            }

            // SKU varian tidak boleh bentrok
            $variantSkus = collect($this->input('variants', []))->pluck('sku')->map(fn ($s) => strtoupper((string) $s));
            if ($variantSkus->contains($this->input('sku'))) {
                $v->errors()->add('variants', 'SKU varian tidak boleh sama dengan SKU produk induk.');
            }
            if ($variantSkus->isNotEmpty()) {
                $clash = Product::whereIn('sku', $variantSkus)->when($ownIds, fn ($q) => $q->whereNotIn('id', $ownIds))->pluck('sku');
                foreach ($clash as $s) {
                    $v->errors()->add('variants', "SKU varian {$s} sudah dipakai produk lain.");
                }
            }

            if ((float) $this->input('max_stock') > 0 && (float) $this->input('max_stock') < (float) $this->input('min_stock')) {
                $v->errors()->add('max_stock', 'Stok maksimum harus lebih besar dari stok minimum.');
            }
        }];
    }

    public function messages(): array
    {
        return [
            'sku.required' => 'SKU / kode produk wajib diisi. Contoh: MNM-001',
            'sku.unique' => 'SKU ini sudah dipakai produk lain.',
            'sku.regex' => 'SKU hanya boleh huruf besar, angka, dan tanda - _ . / (tanpa spasi).',
            'name.required' => 'Nama produk wajib diisi. Contoh: Teh Botol 350ml',
            'base_unit_id.required' => 'Pilih satuan dasar (satuan terkecil), misalnya PCS.',
            'selling_price.required' => 'Harga jual wajib diisi.',
            'selling_price.min' => 'Harga jual tidak boleh minus.',
            'image.image' => 'File foto harus berupa gambar.',
            'image.mimes' => 'Foto harus berformat JPG, PNG, atau WEBP.',
            'image.max' => 'Ukuran foto maksimal 2 MB.',
            'units.*.conversion.gt' => 'Konversi satuan harus lebih dari 0.',
            'units.*.unit_id.distinct' => 'Satuan tidak boleh dobel.',
            'units.*.barcode.distinct' => 'Barcode antar satuan tidak boleh sama.',
            'bundle_items.min' => 'Produk paket wajib memiliki minimal 1 isi barang.',
            'variants.*.variant_name.required' => 'Nama varian wajib diisi. Contoh: Merah - XL',
            'variants.*.sku.required' => 'SKU varian wajib diisi.',
        ];
    }
}
