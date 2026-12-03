<?php

namespace Tests\Feature;

use App\Domain\Accounting\AccountingReports;
use App\Domain\Accounting\CashVoucherService;
use App\Domain\Inventory\InventoryException;
use App\Domain\Purchasing\PurchasingService;
use App\Domain\Sales\PosSessionService;
use App\Domain\Sales\SaleService;
use App\Domain\Sales\SalesReturnService;
use App\Domain\Support\Dec;
use App\Models\Account;
use App\Models\Business;
use App\Models\BusinessSetting;
use App\Models\CashAccount;
use App\Models\CashVoucher;
use App\Models\Customer;
use App\Models\ExpenseCategory;
use App\Models\JournalEntryLine;
use App\Models\PaymentMethod;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Warehouse $wh;

    private CashAccount $kas;

    private PaymentMethod $cash;

    private PaymentMethod $credit;

    private Product $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->userWithRole('admin');
        $this->actingAs($this->admin);
        $this->wh = Warehouse::create(['code' => 'GU', 'name' => 'Gudang']);
        $this->kas = CashAccount::create(['code' => 'KAS', 'name' => 'Kas Toko', 'type' => 'cash']);
        $this->cash = PaymentMethod::create(['code' => 'CASH', 'name' => 'Tunai', 'type' => 'cash', 'cash_account_id' => $this->kas->id]);
        $this->credit = PaymentMethod::create(['code' => 'KREDIT', 'name' => 'Tempo', 'type' => 'credit']);
        $this->a = Product::create(['sku' => 'A', 'name' => 'Produk A', 'base_unit_id' => $this->unit()->id, 'selling_price' => 50000]);
        $this->a->units()->create(['unit_id' => $this->a->base_unit_id, 'conversion' => 1, 'is_base' => true]);
    }

    private function reports(): AccountingReports
    {
        return app(AccountingReports::class);
    }

    private function scenario(): void
    {
        app(CashVoucherService::class)->create(['type' => 'opening', 'date' => now()->toDateString(), 'cash_account_id' => $this->kas->id, 'amount' => 1000000, 'description' => 'Modal awal']);
        $supplier = Supplier::create(['code' => 'S1', 'name' => 'Supplier', 'term_type' => 'credit', 'term_days' => 30]);
        [$gr] = app(PurchasingService::class)->receive(['supplier_id' => $supplier->id, 'warehouse_id' => $this->wh->id, 'date' => now()->toDateString(),
            'items' => [['product_id' => $this->a->id, 'qty' => 10, 'unit_price' => 30000]]]);
        $session = app(PosSessionService::class)->open($this->wh->id, $this->kas->id, '0');
        app(SaleService::class)->create(['source' => 'pos', 'warehouse_id' => $this->wh->id, 'pos_session_id' => $session->id, 'discount_amount' => 10000,
            'items' => [['product_id' => $this->a->id, 'qty' => 10]], 'payments' => [['payment_method_id' => $this->cash->id, 'amount' => 490000]]]);
        app(CashVoucherService::class)->create(['type' => 'expense', 'date' => now()->toDateString(), 'cash_account_id' => $this->kas->id,
            'expense_category_id' => ExpenseCategory::where('name', 'Listrik')->value('id'), 'amount' => 50000, 'description' => 'Token listrik']);
        app(PurchasingService::class)->pay($gr->invoice, ['amount' => 300000, 'cash_account_id' => $this->kas->id]);
    }

    public function test_master_prompt_net_profit_example_and_balanced_books(): void
    {
        $this->scenario();
        $today = now()->toDateString();
        $pl = $this->reports()->profitLoss(now()->startOfMonth()->toDateString(), $today);

        $this->assertSame('500000.00', $pl['gross_sales']['total']);
        $this->assertSame('10000.00', $pl['discounts']['total']);
        $this->assertSame('490000.00', $pl['net_sales']);
        $this->assertSame('300000.00', $pl['cogs']['total']);
        $this->assertSame('190000.00', $pl['gross_profit']);
        $this->assertSame('50000.00', $pl['operating_expenses']['total']);
        $this->assertSame('140000.00', $pl['net_profit'], 'Sesuai contoh master prompt: 190.000 − 50.000');
        $this->assertStringContainsString('Rp140.000', implode(' ', $this->reports()->explain($pl, 'bulan ini')));

        $bs = $this->reports()->balanceSheet($today);
        $this->assertTrue($bs['balanced'], 'Aset = Kewajiban + Ekuitas');
        $this->assertSame('1140000.00', $bs['assets']['total']); // kas 1.000.000 + 490.000 − 50.000 − 300.000; persediaan 0
        $this->assertSame('140000.00', $bs['current_earnings']);

        $tb = $this->reports()->trialBalance(now()->startOfMonth()->toDateString(), $today);
        $this->assertSame($tb['total_debit'], $tb['total_credit']);
        $this->assertSame($tb['ending_debit'], $tb['ending_credit']);
        $this->assertSame('0.00', Dec::sub(JournalEntryLine::sum('debit'), JournalEntryLine::sum('credit'), 2));

        $cf = $this->reports()->cashflow(now()->startOfMonth()->toDateString(), $today, 'day');
        $this->assertSame('1490000.00', $cf['in']);
        $this->assertSame('350000.00', $cf['out']);
        $this->assertSame($this->kas->fresh()->balance, $cf['closing']);

        $ledger = $this->reports()->ledger(Account::where('system_key', 'inventory')->first(), now()->startOfMonth()->toDateString(), $today);
        $this->assertSame('0.00', $ledger['closing']);
    }

    public function test_credit_sale_is_profit_but_not_cash_and_return_and_void_reverse(): void
    {
        $supplier = Supplier::create(['code' => 'S1', 'name' => 'Supplier']);
        app(PurchasingService::class)->receive(['supplier_id' => $supplier->id, 'warehouse_id' => $this->wh->id, 'date' => now()->toDateString(),
            'items' => [['product_id' => $this->a->id, 'qty' => 10, 'unit_price' => 30000]]]);
        $c = Customer::create(['code' => 'C', 'name' => 'Toko', 'term_type' => 'credit', 'term_days' => 30]);
        $sale = app(SaleService::class)->create(['source' => 'invoice', 'warehouse_id' => $this->wh->id, 'customer_id' => $c->id,
            'items' => [['product_id' => $this->a->id, 'qty' => 4]], 'payments' => [['payment_method_id' => $this->credit->id, 'amount' => 200000]]]);

        $today = now()->toDateString();
        $this->assertSame('80000.00', $this->reports()->profitLoss($today, $today)['net_profit']);
        $this->assertSame('0.00', $this->reports()->cashflow($today, $today, 'day')['in'], 'Penjualan kredit bukan uang masuk');
        $this->assertSame('200000.00', $this->reports()->aging('receivable', $today)['totals']['total']);

        app(SalesReturnService::class)->create($sale, ['reason' => 'rusak', 'settlement' => 'reduce_receivable', 'items' => [['sale_item_id' => $sale->items->first()->id, 'qty' => 1, 'condition' => 'good']]]);
        $pl = $this->reports()->profitLoss($today, $today);
        $this->assertSame('50000.00', $pl['returns']['total']);
        $this->assertSame('60000.00', $pl['net_profit']); // (200.000−50.000) − (120.000−30.000)
        $this->assertTrue($this->reports()->balanceSheet($today)['balanced']);
        $this->assertSame('150000.00', $this->reports()->aging('receivable', $today)['totals']['total']);
    }

    public function test_expense_approval_and_period_lock(): void
    {
        BusinessSetting::create(['business_id' => $this->admin->business_id, 'key' => 'expense_approval', 'value' => true]);
        BusinessSetting::create(['business_id' => $this->admin->business_id, 'key' => 'expense_approval_threshold', 'value' => 100000]);
        app(CashVoucherService::class)->create(['type' => 'opening', 'date' => now()->toDateString(), 'cash_account_id' => $this->kas->id, 'amount' => 1000000, 'description' => 'Modal']);

        $finance = $this->userWithRole('finance');
        $finance->roles()->first()->permissions()->detach(Permission::where('name', 'finance.expense_approve')->value('id'));
        $finance->unsetRelation('roles');
        $this->actingAs(User::find($finance->id));
        $v = app(CashVoucherService::class)->create(['type' => 'expense', 'date' => now()->toDateString(), 'cash_account_id' => $this->kas->id,
            'expense_category_id' => ExpenseCategory::first()->id, 'amount' => 500000, 'description' => 'Gaji']);
        $this->assertSame('pending', $v->status);
        $this->assertSame('1000000.00', $this->kas->fresh()->balance, 'Belum disetujui → kas belum berkurang');

        $this->actingAs($this->admin);
        app(CashVoucherService::class)->approve($v);
        $this->assertSame('500000.00', $this->kas->fresh()->balance);
        app(CashVoucherService::class)->void(CashVoucher::find($v->id), 'salah nominal');
        $this->assertSame('1000000.00', $this->kas->fresh()->balance);
        $this->assertSame('0.00', $this->reports()->profitLoss(now()->toDateString(), now()->toDateString())['net_profit']);

        Business::find($this->admin->business_id)->forceFill(['locked_until' => now()->toDateString()])->save();
        $this->expectException(InventoryException::class);
        app(CashVoucherService::class)->create(['type' => 'expense', 'date' => now()->toDateString(), 'cash_account_id' => $this->kas->id,
            'expense_category_id' => ExpenseCategory::first()->id, 'amount' => 1000, 'description' => 'Parkir']);
    }

    public function test_vat_report(): void
    {
        $this->a->update(['sales_tax_rate' => 11]);
        $supplier = Supplier::create(['code' => 'S1', 'name' => 'Supplier']);
        app(PurchasingService::class)->receive(['supplier_id' => $supplier->id, 'warehouse_id' => $this->wh->id, 'date' => now()->toDateString(),
            'items' => [['product_id' => $this->a->id, 'qty' => 10, 'unit_price' => 30000, 'tax_rate' => 11]]]);
        $s = app(PosSessionService::class)->open($this->wh->id, $this->kas->id, '0');
        app(SaleService::class)->create(['source' => 'pos', 'warehouse_id' => $this->wh->id, 'pos_session_id' => $s->id,
            'items' => [['product_id' => $this->a->id, 'qty' => 2]], 'payments' => [['payment_method_id' => $this->cash->id, 'amount' => 111000]]]);
        $tax = $this->reports()->tax(now()->toDateString(), now()->toDateString());
        $this->assertSame('11000.00', $tax['output']);
        $this->assertSame('33000.00', $tax['input']);
        $this->assertSame('-22000.00', $tax['payable'], 'Lebih bayar PPN');
        $pl = $this->reports()->profitLoss(now()->toDateString(), now()->toDateString());
        $this->assertSame('100000.00', $pl['net_sales'], 'PPN keluaran bukan pendapatan');
    }
}
