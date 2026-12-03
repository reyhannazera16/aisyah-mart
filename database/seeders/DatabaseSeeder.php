<?php

namespace Database\Seeders;

use App\Domain\Accounting\ChartOfAccounts;
use App\Domain\Support\CurrentBusiness;
use App\Models\Branch;
use App\Models\Business;
use App\Models\CashAccount;
use App\Models\PaymentMethod;
use App\Models\PriceLevel;
use App\Models\Role;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Seeder awal: permission, role, satu bisnis, cabang & gudang utama, satuan dasar, level harga,
 * metode pembayaran, dan akun Super Administrator. Tidak membuat transaksi dummy.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            $this->call(RbacSeeder::class);

            $business = Business::firstOrCreate(['name' => env('SEED_BUSINESS_NAME', 'Mart')], ['city' => null]);

            CurrentBusiness::runAs($business->id, function () use ($business) {
                $branch = Branch::firstOrCreate(['code' => 'PUSAT'], ['name' => 'Kantor Pusat']);
                Warehouse::firstOrCreate(['code' => 'GU'], ['name' => 'Gudang Utama', 'branch_id' => $branch->id, 'is_default' => true]);

                foreach (['PCS' => 'Pieces', 'BOX' => 'Box', 'DUS' => 'Dus/Karton', 'PAK' => 'Pak', 'LUSIN' => 'Lusin', 'KG' => 'Kilogram', 'GR' => 'Gram', 'LTR' => 'Liter', 'BTL' => 'Botol', 'SACHET' => 'Sachet'] as $code => $name) {
                    Unit::firstOrCreate(['code' => $code], ['name' => $name]);
                }

                foreach ([['RETAIL', 'Retail', true], ['GROSIR', 'Grosir', false], ['MEMBER', 'Member', false]] as [$code, $name, $default]) {
                    PriceLevel::firstOrCreate(['code' => $code], ['name' => $name, 'is_default' => $default]);
                }

                $kas = CashAccount::firstOrCreate(['code' => 'KAS'], ['name' => 'Kas Toko', 'type' => 'cash']);
                CashAccount::firstOrCreate(['code' => 'LACI'], ['name' => 'Laci Kasir', 'type' => 'cash']);
                $bank = CashAccount::firstOrCreate(['code' => 'BANK'], ['name' => 'Rekening Bank', 'type' => 'bank']);

                foreach ([
                    ['CASH', 'Tunai', 'cash', false, $kas], ['TRANSFER', 'Transfer Bank', 'bank_transfer', true, $bank],
                    ['QRIS', 'QRIS', 'qris', true, $bank], ['DEBIT', 'Kartu Debit', 'card', true, $bank], ['KREDIT', 'Tempo / Piutang', 'credit', false, null],
                ] as [$code, $name, $type, $ref, $account]) {
                    PaymentMethod::firstOrCreate(['code' => $code], ['name' => $name, 'type' => $type, 'requires_reference' => $ref, 'cash_account_id' => $account?->id]);
                }

                ChartOfAccounts::ensure($business->id); // bagan akun + kategori biaya + akun GL untuk kas

                $email = env('SEED_ADMIN_EMAIL', 'admin@mart.test');
                $user = User::where('email', $email)->first();
                if (! $user) {
                    $password = env('SEED_ADMIN_PASSWORD') ?: Str::password(16, symbols: false);
                    $user = new User(['name' => 'Super Administrator', 'email' => $email, 'password' => $password, 'branch_id' => $branch->id]);
                    $user->business_id = $business->id;
                    $user->email_verified_at = now();
                    $user->save();
                    $this->command?->warn("Akun Super Admin dibuat: {$email}");
                    if (! env('SEED_ADMIN_PASSWORD')) {
                        $this->command?->warn("Password sementara: {$password}  (segera ganti setelah login)");
                    }
                }
                $user->roles()->syncWithoutDetaching([Role::where('name', 'super_admin')->value('id')]);
            });
        });
    }
}
