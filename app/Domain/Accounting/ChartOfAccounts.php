<?php

namespace App\Domain\Accounting;

use App\Models\Account;
use App\Models\CashAccount;
use App\Models\ExpenseCategory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Bagan akun standar (gaya SAK EMKM/ETAP, disederhanakan untuk retail).
 * system_key dipakai posting otomatis sehingga kode/nama akun boleh diubah pengguna.
 */
class ChartOfAccounts
{
    /** [kode, nama, tipe, system_key|null, induk|null, postable] */
    public const DEFAULTS = [
        ['1000', 'ASET', 'asset', null, null, false],
        ['1100', 'Kas & Bank', 'asset', 'cash_group', '1000', false],
        ['1200', 'Piutang Usaha', 'asset', 'receivable', '1000', true],
        ['1210', 'Piutang Giro / Cek Diterima', 'asset', 'giro_receivable', '1000', true],
        ['1300', 'Persediaan Barang Dagang', 'asset', 'inventory', '1000', true],
        ['1400', 'PPN Masukan', 'asset', 'vat_in', '1000', true],
        ['1500', 'Uang Muka & Biaya Dibayar Dimuka', 'asset', 'prepaid', '1000', true],
        ['1310', 'Barang Terkirim Belum Ditagih', 'asset', 'goods_delivered', '1000', true],
        ['1550', 'Uang Muka Pembelian', 'asset', 'supplier_advance', '1000', true],
        ['1600', 'Aset Tetap', 'asset', 'fixed_asset', '1000', true],
        ['1610', 'Akumulasi Penyusutan Aset Tetap', 'asset', 'accum_depreciation', '1000', true],
        ['2000', 'KEWAJIBAN', 'liability', null, null, false],
        ['2100', 'Hutang Usaha', 'liability', 'payable', '2000', true],
        ['2110', 'Hutang Giro / Cek Diberikan', 'liability', 'giro_payable', '2000', true],
        ['2200', 'PPN Keluaran', 'liability', 'vat_out', '2000', true],
        ['2300', 'Hutang Lain-lain', 'liability', 'other_payable', '2000', true],
        ['2400', 'Uang Muka Pelanggan', 'liability', 'customer_deposit', '2000', true],
        ['2500', 'Hutang Konsinyasi (Barang Titipan)', 'liability', 'consignment_liability', '2000', true],
        ['3000', 'EKUITAS', 'equity', null, null, false],
        ['3100', 'Modal Pemilik', 'equity', 'capital', '3000', true],
        ['3200', 'Ekuitas Saldo Awal', 'equity', 'opening_equity', '3000', true],
        ['3300', 'Laba Ditahan', 'equity', 'retained_earnings', '3000', true],
        ['3400', 'Prive / Penarikan Pemilik', 'equity', 'drawing', '3000', true],
        ['4000', 'PENDAPATAN', 'revenue', null, null, false],
        ['4100', 'Penjualan', 'revenue', 'sales', '4000', true],
        ['4200', 'Diskon Penjualan', 'contra_revenue', 'sales_discount', '4000', true],
        ['4300', 'Retur Penjualan', 'contra_revenue', 'sales_return', '4000', true],
        ['5000', 'HARGA POKOK PENJUALAN', 'cogs', null, null, false],
        ['5100', 'Harga Pokok Penjualan', 'cogs', 'cogs', '5000', true],
        ['5200', 'Selisih & Penyesuaian Persediaan', 'cogs', 'inventory_adjustment', '5000', true],
        ['5300', 'Kerugian Barang Rusak/Hilang', 'cogs', 'inventory_loss', '5000', true],
        ['5400', 'Biaya Produksi Dibebankan ke Produk', 'cogs', 'production_applied', '5000', true],
        ['6000', 'BEBAN OPERASIONAL', 'expense', null, null, false],
        ['6100', 'Beban Gaji Karyawan', 'expense', 'exp_salary', '6000', true],
        ['6200', 'Beban Listrik', 'expense', 'exp_electricity', '6000', true],
        ['6300', 'Beban Internet & Telepon', 'expense', 'exp_internet', '6000', true],
        ['6400', 'Beban Sewa Tempat', 'expense', 'exp_rent', '6000', true],
        ['6500', 'Beban Transportasi', 'expense', 'exp_transport', '6000', true],
        ['6600', 'Beban Pengiriman', 'expense', 'exp_shipping', '6000', true],
        ['6700', 'Beban Marketing', 'expense', 'exp_marketing', '6000', true],
        ['6800', 'Beban Perawatan', 'expense', 'exp_maintenance', '6000', true],
        ['6900', 'Beban Pemakaian Barang', 'expense', 'exp_internal_use', '6000', true],
        ['6950', 'Beban Operasional Lainnya', 'expense', 'exp_other', '6000', true],
        ['7000', 'BEBAN ADMINISTRASI', 'expense', null, null, false],
        ['7100', 'Beban Administrasi Bank', 'expense', 'exp_bank', '7000', true],
        ['7200', 'Beban Administrasi & Umum', 'expense', 'exp_admin', '7000', true],
        ['7300', 'Beban Penyusutan Aset Tetap', 'expense', 'exp_depreciation', '7000', true],
        ['8000', 'PENDAPATAN & BEBAN NON-OPERASIONAL', 'other_income', null, null, false],
        ['8100', 'Pendapatan Lain-lain', 'other_income', 'other_income', '8000', true],
        ['8200', 'Selisih Kas & Pembulatan (+)', 'other_income', 'cash_over', '8000', true],
        ['8300', 'Laba Pelepasan Aset Tetap', 'other_income', 'asset_gain', '8000', true],
        ['8400', 'Potongan Pembelian (Nota Debit Supplier)', 'other_income', 'purchase_discount', '8000', true],
        ['8500', 'Beban Lain-lain', 'other_expense', 'other_expense', '8000', true],
        ['8600', 'Selisih Kas & Pembulatan (−)', 'other_expense', 'cash_short', '8000', true],
        ['8700', 'Rugi Pelepasan Aset Tetap', 'other_expense', 'asset_loss', '8000', true],
    ];

    public const EXPENSE_CATEGORIES = [
        'Gaji karyawan' => 'exp_salary', 'Listrik' => 'exp_electricity', 'Internet & telepon' => 'exp_internet', 'Sewa tempat' => 'exp_rent',
        'Transportasi' => 'exp_transport', 'Pengiriman' => 'exp_shipping', 'Marketing' => 'exp_marketing', 'Perawatan' => 'exp_maintenance',
        'Biaya administrasi bank' => 'exp_bank', 'Administrasi & umum' => 'exp_admin', 'Biaya operasional lainnya' => 'exp_other',
    ];

    private const DEBIT_NORMAL = ['asset', 'contra_revenue', 'cogs', 'expense', 'other_expense'];

    /** Pastikan COA bisnis lengkap (idempoten). */
    public static function ensure(int $businessId): void
    {
        if (Account::withoutGlobalScopes()->where('business_id', $businessId)->where('system_key', 'sales')->exists()) {
            self::addMissing($businessId);
            self::linkCashAccounts($businessId);

            return;
        }
        Model::unguarded(fn () => DB::transaction(function () use ($businessId) {
            $ids = [];
            foreach (self::DEFAULTS as [$code, $name, $type, $key, $parent, $postable]) {
                $acc = Account::withoutGlobalScopes()->firstOrCreate(['business_id' => $businessId, 'code' => $code], [
                    'name' => $name, 'type' => $type, 'normal_balance' => in_array($type, self::DEBIT_NORMAL, true) ? 'debit' : 'credit',
                    'system_key' => $key, 'parent_id' => $parent ? ($ids[$parent] ?? null) : null, 'is_postable' => $postable,
                ]);
                $ids[$code] = $acc->id;
            }
            foreach (self::EXPENSE_CATEGORIES as $name => $key) {
                ExpenseCategory::withoutGlobalScopes()->firstOrCreate(['business_id' => $businessId, 'name' => $name], [
                    'account_id' => Account::withoutGlobalScopes()->where(['business_id' => $businessId, 'system_key' => $key])->value('id'),
                ]);
            }
            self::linkCashAccounts($businessId);
        }));
    }

    /** Akun sistem baru (fitur tambahan) untuk bisnis yang COA-nya sudah ada. */
    private static function addMissing(int $businessId): void
    {
        $existing = Account::withoutGlobalScopes()->where('business_id', $businessId)->whereNotNull('system_key')->pluck('id', 'system_key');
        $missing = array_filter(self::DEFAULTS, fn ($d) => $d[3] && ! isset($existing[$d[3]]));
        if ($missing) {
            Model::unguarded(function () use ($businessId, $missing) {
                foreach ($missing as [$code, $name, $type, $key, $parent, $postable]) {
                    $parentId = $parent ? Account::withoutGlobalScopes()->where(['business_id' => $businessId, 'code' => $parent])->value('id') : null;
                    while (Account::withoutGlobalScopes()->where(['business_id' => $businessId, 'code' => $code])->exists()) {
                        $code = (string) ((int) $code + 1);
                    }
                    Account::withoutGlobalScopes()->create(['business_id' => $businessId, 'code' => $code, 'name' => $name, 'type' => $type,
                        'normal_balance' => in_array($type, self::DEBIT_NORMAL, true) ? 'debit' : 'credit', 'system_key' => $key, 'parent_id' => $parentId, 'is_postable' => $postable]);
                }
            });
        }
    }

    /** Setiap akun kas/bank punya sub-akun GL di bawah "Kas & Bank". */
    public static function linkCashAccounts(int $businessId): void
    {
        $group = Account::withoutGlobalScopes()->where(['business_id' => $businessId, 'system_key' => 'cash_group'])->first();
        if (! $group) {
            return;
        }
        foreach (CashAccount::withoutGlobalScopes()->where('business_id', $businessId)->whereNull('account_id')->orderBy('id')->get() as $cash) {
            $n = Account::withoutGlobalScopes()->where('business_id', $businessId)->where('parent_id', $group->id)->count() + 1;
            $code = '11'.str_pad((string) $n, 2, '0', STR_PAD_LEFT);
            while (Account::withoutGlobalScopes()->where(['business_id' => $businessId, 'code' => $code])->exists()) {
                $code = (string) ((int) $code + 1);
            }
            $acc = Model::unguarded(fn () => Account::withoutGlobalScopes()->create(['business_id' => $businessId, 'parent_id' => $group->id, 'code' => $code, 'name' => $cash->name,
                'type' => 'asset', 'normal_balance' => 'debit', 'is_postable' => true]));
            DB::table('cash_accounts')->where('id', $cash->id)->update(['account_id' => $acc->id]);
        }
    }
}
