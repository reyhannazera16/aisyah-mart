<?php

namespace Tests\Feature;

use App\Domain\Accounting\AccountingReports;
use App\Domain\Accounting\CashVoucherService;
use App\Domain\Finance\AdjustmentNoteService;
use App\Domain\Finance\BankReconciliationService;
use App\Domain\Finance\GiroService;
use App\Domain\Finance\RecurringService;
use App\Domain\Inventory\InventoryException;
use App\Domain\Purchasing\PurchasingService;
use App\Domain\Reports\ReportCatalog;
use App\Domain\Sales\SaleService;
use App\Domain\Sales\SalesOrderService;
use App\Domain\Support\Dec;
use App\Models\Account;
use App\Models\CashAccount;
use App\Models\CashTransaction;
use App\Models\Customer;
use App\Models\Department;
use App\Models\ExpenseCategory;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Project;
use App\Models\PurchaseInvoice;
use App\Models\RecurringRun;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\Tag;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinanceExtrasTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Warehouse $wh;

    private CashAccount $kas;

    private CashAccount $bank;

    private Customer $cust;

    private Supplier $sup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->userWithRole('admin');
        $this->actingAs($this->admin);
        $this->wh = Warehouse::create(['code' => 'GU', 'name' => 'Gudang', 'is_default' => true]);
        $this->kas = CashAccount::create(['code' => 'KAS', 'name' => 'Kas', 'type' => 'cash']);
        $this->bank = CashAccount::create(['code' => 'BCA', 'name' => 'Bank BCA', 'type' => 'bank']);
        PaymentMethod::create(['code' => 'CASH', 'name' => 'Tunai', 'type' => 'cash', 'cash_account_id' => $this->kas->id]);
        PaymentMethod::create(['code' => 'KREDIT', 'name' => 'Tempo', 'type' => 'credit']);
        $this->cust = Customer::create(['code' => 'C1', 'name' => 'Toko Maju', 'term_type' => 'credit', 'term_days' => 30]);
        $this->sup = Supplier::create(['code' => 'S1', 'name' => 'Supplier Jaya', 'term_type' => 'credit', 'term_days' => 14]);
        app(CashVoucherService::class)->create(['type' => 'opening', 'date' => now()->subMonths(3)->toDateString(), 'cash_account_id' => $this->kas->id, 'amount' => 10000000, 'description' => 'Modal']);
    }

    private function product(string $sku, float $price): Product
    {
        $p = Product::create(['sku' => $sku, 'name' => "Produk {$sku}", 'base_unit_id' => $this->unit()->id, 'selling_price' => $price]);
        $p->units()->create(['unit_id' => $p->base_unit_id, 'conversion' => 1, 'is_base' => true]);
        app(PurchasingService::class)->receive(['supplier_id' => $this->sup->id, 'warehouse_id' => $this->wh->id, 'date' => now()->toDateString(),
            'items' => [['product_id' => $p->id, 'qty' => 100, 'unit_price' => $price * 0.6]]]);

        return $p;
    }

    private function creditSale(Product $p, int $qty, array $extra = []): Sale
    {
        return app(SaleService::class)->create($extra + ['source' => 'invoice', 'warehouse_id' => $this->wh->id, 'customer_id' => $this->cust->id,
            'items' => [['product_id' => $p->id, 'qty' => $qty]],
            'payments' => [['payment_method_id' => PaymentMethod::where('code', 'KREDIT')->value('id'), 'amount' => $qty * (float) $p->selling_price]]]);
    }

    private function gl(string $key): string
    {
        $id = Account::where('system_key', $key)->value('id');

        return Dec::sub(JournalEntryLine::where('account_id', $id)->sum('debit'), JournalEntryLine::where('account_id', $id)->sum('credit'), 2);
    }

    private function assertBalanced(): void
    {
        $this->assertSame('0.00', Dec::sub(JournalEntryLine::sum('debit'), JournalEntryLine::sum('credit'), 2));
        $this->assertTrue(app(AccountingReports::class)->balanceSheet(now()->toDateString())['balanced']);
    }

    public function test_project_department_tags_flow_into_journals_and_profit_report(): void
    {
        $prj = Project::create(['code' => 'PRJ1', 'name' => 'Pengadaan Sekolah', 'budget' => 300000, 'status' => 'active']);
        $dept = Department::create(['code' => 'GROSIR', 'name' => 'Grosir']);
        $p = $this->product('A', 100000);

        $sale = $this->creditSale($p, 5, ['project_id' => $prj->id, 'department_id' => $dept->id, 'tags' => ['Bazar', ' bazar ', 'Sekolah']]);
        $this->assertSame(['Bazar', 'Sekolah'], $sale->tags, 'tag dirapikan & tanpa duplikat');
        $this->assertSame(2, Tag::count(), 'tag baru otomatis terdaftar');
        $this->assertTrue(JournalEntry::where('reference_type', $sale->getMorphClass())->where('reference_id', $sale->id)->where('project_id', $prj->id)->exists());

        $cat = ExpenseCategory::first();
        app(CashVoucherService::class)->create(['type' => 'expense', 'date' => now()->toDateString(), 'cash_account_id' => $this->kas->id, 'expense_category_id' => $cat->id,
            'amount' => 50000, 'description' => 'Ongkir proyek', 'project_id' => $prj->id]);

        // SO bertanda proyek → faktur dari pengiriman mewarisi proyek
        $so = app(SalesOrderService::class);
        $order = $so->save('order', ['customer_id' => $this->cust->id, 'warehouse_id' => $this->wh->id, 'date' => now()->toDateString(), 'project_id' => $prj->id,
            'items' => [['product_id' => $p->id, 'qty' => 2, 'unit_price' => 100000]]]);
        $d = $so->deliver($order, ['date' => now()->toDateString(), 'items' => [['sales_order_item_id' => $order->items[0]->id, 'qty' => 2]]]);
        $inv = $so->invoice($d, ['payments' => [['payment_method_id' => PaymentMethod::where('code', 'KREDIT')->value('id'), 'amount' => 1]]]);
        $this->assertSame($prj->id, $inv->project_id);

        $report = app(ReportCatalog::class)->run('project-profit', [], $this->admin);
        $row = collect($report['rows'])->firstWhere('label', 'PRJ1 · Pengadaan Sekolah');
        $this->assertSame('700000.00', $row['net_sales']);     // 5 + 2 × 100.000
        $this->assertSame('420000.00', $row['cogs']);          // 7 × 60.000
        $this->assertSame('50000.00', $row['expense']);
        $this->assertSame('230000.00', $row['net_profit']);
        $this->assertSame('156.67', $row['budget_used']);      // (420.000 + 50.000) / 300.000
        $dept = collect(app(ReportCatalog::class)->run('department-profit', [], $this->admin)['rows'])->firstWhere('label', 'GROSIR · Grosir');
        $this->assertSame('500000.00', $dept['net_sales']);

        // pembalik jurnal ikut bertanda sehingga laba proyek kembali nol untuk faktur yang dibatalkan
        app(SaleService::class)->void($sale, 'salah input');
        $row = collect(app(ReportCatalog::class)->run('project-profit', [], $this->admin)['rows'])->firstWhere('label', 'PRJ1 · Pengadaan Sekolah');
        $this->assertSame('200000.00', $row['net_sales']);
        $this->assertBalanced();
    }

    public function test_recurring_voucher_catches_up_and_stops_at_max_runs(): void
    {
        $this->travelTo(now()->setDate(2026, 3, 15));
        $svc = app(RecurringService::class);
        $cat = ExpenseCategory::first();
        $rec = $svc->save(['name' => 'Sewa ruko', 'kind' => 'voucher', 'frequency' => 'monthly', 'interval' => 1, 'start_date' => '2026-01-31', 'max_runs' => 3,
            'template' => ['type' => 'expense', 'cash_account_id' => $this->kas->id, 'expense_category_id' => $cat->id, 'amount' => 1000000, 'description' => 'Sewa ruko']]);
        $this->assertSame(['2026-01-31', '2026-02-28', '2026-03-31'], $svc->preview($rec), 'akhir bulan tidak bergeser');

        $this->assertSame(['success' => 2, 'failed' => 0], $svc->runDue());
        $rec->refresh();
        $this->assertSame(2, $rec->run_count);
        $this->assertSame('2026-03-31', $rec->next_run->toDateString());
        $this->assertSame(['2026-01-31', '2026-02-28'], RecurringRun::orderBy('id')->pluck('scheduled_for')->map->toDateString()->all());
        $this->assertSame('8000000.00', $this->kas->fresh()->balance);
        $this->assertSame(0, $svc->runDue()['success'], 'tidak dobel');

        // jalankan sekarang (jadwal 31 Mar belum tiba → tanggal hari ini), mencapai batas 3× lalu nonaktif
        $run = $svc->runNow($rec->fresh());
        $this->assertSame('2026-03-15', $run->scheduled_for->toDateString());
        $this->assertFalse($rec->fresh()->is_active);
        $this->assertSame(3, RecurringRun::where('status', 'success')->count());
        $this->expectException(InventoryException::class);
        $svc->runNow($rec->fresh());
    }

    public function test_recurring_failure_is_logged_and_retried(): void
    {
        $svc = app(RecurringService::class);
        $rec = $svc->save(['name' => 'Transfer ke bank', 'kind' => 'voucher', 'frequency' => 'weekly', 'interval' => 1, 'start_date' => now()->toDateString(),
            'template' => ['type' => 'transfer', 'cash_account_id' => $this->bank->id, 'to_cash_account_id' => $this->kas->id, 'amount' => 500000, 'description' => 'Tarik tunai']]);
        $this->assertSame(['success' => 0, 'failed' => 1], $svc->runDue());
        $rec->refresh();
        $this->assertSame(0, $rec->run_count);
        $this->assertSame(now()->toDateString(), $rec->next_run->toDateString(), 'jadwal tidak maju saat gagal');
        $this->assertStringContainsString('tidak cukup', $rec->last_error);

        app(CashVoucherService::class)->create(['type' => 'transfer', 'date' => now()->toDateString(), 'cash_account_id' => $this->kas->id, 'to_cash_account_id' => $this->bank->id,
            'amount' => 600000, 'description' => 'Setor']);
        $this->assertSame(['success' => 1, 'failed' => 0], $svc->runDue());
        $this->assertNull($rec->fresh()->last_error);
        $this->assertSame(0, RecurringRun::where('status', 'failed')->count(), 'log gagal dihapus setelah berhasil');
        $this->assertSame(now()->addWeek()->toDateString(), $rec->fresh()->next_run->toDateString());

        // jurnal berulang
        $j = $svc->save(['name' => 'Amortisasi', 'kind' => 'journal', 'frequency' => 'monthly', 'interval' => 1, 'start_date' => now()->toDateString(),
            'template' => ['description' => 'Amortisasi sewa', 'project_id' => null, 'lines' => [
                ['account_id' => Account::where('system_key', 'exp_rent')->value('id'), 'debit' => 250000, 'credit' => 0],
                ['account_id' => Account::where('system_key', 'prepaid')->value('id'), 'debit' => 0, 'credit' => 250000]]]]);
        $svc->runNow($j);
        $this->assertSame('-250000.00', $this->gl('prepaid'));
        $this->expectException(InventoryException::class);
        $svc->save(['name' => 'X', 'kind' => 'journal', 'frequency' => 'monthly', 'start_date' => now()->toDateString(),
            'template' => ['lines' => [['account_id' => 1, 'debit' => 10, 'credit' => 0], ['account_id' => 2, 'debit' => 0, 'credit' => 5]]]]);
    }

    public function test_giro_received_cleared_bounced_and_void(): void
    {
        $svc = app(GiroService::class);
        $p = $this->product('G', 100000);
        $sale = $this->creditSale($p, 3); // 300.000
        $g1 = $svc->create(['direction' => 'in', 'customer_id' => $this->cust->id, 'invoice_id' => $sale->id, 'giro_number' => 'BG-001', 'date' => now()->toDateString(),
            'due_date' => now()->addDays(14)->toDateString(), 'amount' => 200000]);
        $this->assertSame('100000.00', $sale->fresh()->balance_due);
        $this->assertSame('200000.00', $this->gl('giro_receivable'));
        $this->assertSame('100000.00', $this->gl('receivable'));
        $this->assertSame('0.00', $this->bank->fresh()->balance, 'bank belum bergerak sebelum cair');

        try {
            app(SaleService::class)->void($sale->fresh(), 'coba batal');
            $this->fail('faktur dengan giro tidak boleh dibatalkan');
        } catch (InventoryException $e) {
            $this->assertStringContainsString('giro', $e->getMessage());
        }

        $svc->clear($g1, $this->bank->id, now()->toDateString());
        $this->assertSame('200000.00', $this->bank->fresh()->balance);
        $this->assertSame('0.00', $this->gl('giro_receivable'));

        $g2 = $svc->create(['direction' => 'in', 'customer_id' => $this->cust->id, 'invoice_id' => $sale->id, 'giro_number' => 'BG-002', 'date' => now()->toDateString(),
            'due_date' => now()->toDateString(), 'amount' => 100000]);
        $this->assertSame('paid', $sale->fresh()->payment_status);
        $svc->bounce($g2, 'Saldo tidak cukup', now()->toDateString());
        $this->assertSame('100000.00', $sale->fresh()->balance_due);
        $this->assertSame('partial', $sale->fresh()->payment_status);
        $this->assertSame('100000.00', $this->gl('receivable'));

        $g3 = $svc->create(['direction' => 'in', 'customer_id' => $this->cust->id, 'invoice_id' => $sale->id, 'giro_number' => 'BG-003', 'date' => now()->toDateString(),
            'due_date' => now()->toDateString(), 'amount' => 100000]);
        $svc->void($g3, 'salah nomor');
        $this->assertSame('100000.00', $sale->fresh()->balance_due);
        try {
            $svc->clear($g3->fresh(), $this->bank->id, now()->toDateString());
            $this->fail('giro batal tidak bisa dicairkan');
        } catch (InventoryException) {
        }

        // giro keluar untuk hutang supplier
        $inv = PurchaseInvoice::first();
        $go = $svc->create(['direction' => 'out', 'supplier_id' => $this->sup->id, 'invoice_id' => $inv->id, 'giro_number' => 'CK-77', 'date' => now()->toDateString(),
            'due_date' => now()->addWeek()->toDateString(), 'amount' => 1000000]);
        $this->assertSame('5000000.00', $inv->fresh()->balance_due); // 100 × 60.000 − 1.000.000
        $this->assertSame('-1000000.00', $this->gl('giro_payable'));
        $svc->clear($go, $this->kas->id, now()->toDateString());
        $this->assertSame('9000000.00', $this->kas->fresh()->balance);
        $this->expectException(InventoryException::class);
        $svc->create(['direction' => 'in', 'customer_id' => $this->cust->id, 'invoice_id' => $sale->id, 'giro_number' => 'X', 'date' => now()->toDateString(),
            'due_date' => now()->toDateString(), 'amount' => 999999]);
    }

    public function test_bank_reconciliation_requires_zero_difference(): void
    {
        $svc = app(BankReconciliationService::class);
        $vouchers = app(CashVoucherService::class);
        $vouchers->create(['type' => 'transfer', 'date' => now()->subDays(5)->toDateString(), 'cash_account_id' => $this->kas->id, 'to_cash_account_id' => $this->bank->id, 'amount' => 2000000, 'description' => 'Setor']);
        $v2 = $vouchers->create(['type' => 'transfer', 'date' => now()->subDays(4)->toDateString(), 'cash_account_id' => $this->kas->id, 'to_cash_account_id' => $this->bank->id, 'amount' => 300000, 'description' => 'Salah']);
        $vouchers->void($v2, 'salah input transfer');
        $vouchers->create(['type' => 'transfer', 'date' => now()->subDays(1)->toDateString(), 'cash_account_id' => $this->bank->id, 'to_cash_account_id' => $this->kas->id, 'amount' => 500000, 'description' => 'Cek belum cair']);

        // rekening koran: setoran 2.000.000 masuk, biaya admin 15.000, cek 500.000 belum lewat bank
        $rec = $svc->start(['cash_account_id' => $this->bank->id, 'statement_date' => now()->toDateString(), 'statement_balance' => 1985000]);
        $candidates = $svc->candidates($rec)->get();
        $this->assertCount(2, $candidates, 'pasangan batal tidak ditampilkan');
        $deposit = $candidates->firstWhere('amount', '2000000.00');
        $svc->select($rec, [$deposit->id]);
        $this->assertSame('2000000.00', $svc->clearedBalance($rec->fresh()));
        try {
            $svc->complete($rec);
            $this->fail('selisih 15.000 harus ditolak');
        } catch (InventoryException $e) {
            $this->assertStringContainsString('15.000', $e->getMessage());
        }
        $svc->adjust($rec->fresh(), 'fee', '15000', now()->toDateString(), null);
        $this->assertSame('15000.00', $this->gl('exp_bank'));
        $svc->complete($rec->fresh());
        $this->assertSame('completed', $rec->fresh()->status);
        $this->assertSame(4, CashTransaction::where('cash_account_id', $this->bank->id)->whereNotNull('reconciled_at')->count()); // setor, pasangan batal ×2, biaya admin
        $this->assertSame(1, CashTransaction::where('cash_account_id', $this->bank->id)->whereNull('reconciled_at')->count());

        // rekonsiliasi berikutnya mulai dari saldo cocok sebelumnya
        try {
            $svc->start(['cash_account_id' => $this->bank->id, 'statement_date' => now()->subDay()->toDateString(), 'statement_balance' => 0]);
            $this->fail('tanggal harus setelah rekonsiliasi terakhir');
        } catch (InventoryException) {
        }
        $svc->reopen($rec->fresh());
        $this->assertSame('draft', $rec->fresh()->status);
        $this->assertSame(0, CashTransaction::whereNotNull('reconciled_at')->count());
    }

    public function test_credit_and_debit_notes(): void
    {
        $svc = app(AdjustmentNoteService::class);
        $prj = Project::create(['code' => 'P', 'name' => 'Proyek', 'status' => 'active']);
        $p = $this->product('N', 100000);
        $sale = $this->creditSale($p, 2, ['project_id' => $prj->id]);
        $note = $svc->create(['party_type' => 'customer', 'invoice_id' => $sale->id, 'date' => now()->toDateString(), 'amount' => 25000, 'reason' => 'Kemasan penyok']);
        $sale->refresh();
        $this->assertSame('175000.00', $sale->balance_due);
        $this->assertSame('25000.00', $sale->adjusted_amount);
        $this->assertSame('25000.00', $this->gl('sales_discount'));
        $this->assertSame('175000.00', $this->gl('receivable'));
        $this->assertSame($prj->id, JournalEntry::where('reference_type', $note->getMorphClass())->value('project_id'), 'nota mewarisi proyek faktur');
        $pl = app(AccountingReports::class)->profitLoss(now()->toDateString(), now()->toDateString());
        $this->assertSame('175000.00', $pl['net_sales']);

        try {
            app(SaleService::class)->void($sale, 'batal');
            $this->fail('faktur dengan nota potong tidak boleh dibatalkan');
        } catch (InventoryException) {
        }
        $svc->void($note, 'salah nominal');
        $this->assertSame('200000.00', $sale->fresh()->balance_due);
        $this->assertSame('0.00', $this->gl('sales_discount'));

        $inv = PurchaseInvoice::first();
        $dn = $svc->create(['party_type' => 'supplier', 'invoice_id' => $inv->id, 'date' => now()->toDateString(), 'amount' => 60000, 'reason' => 'Klaim 1 pcs rusak']);
        $this->assertSame('5940000.00', $inv->fresh()->balance_due);
        $this->assertSame('-60000.00', $this->gl('purchase_discount'));
        $this->assertStringStartsWith('ND', $dn->number);
        $this->assertBalanced();

        $this->expectException(InventoryException::class);
        $svc->create(['party_type' => 'supplier', 'invoice_id' => $inv->id, 'date' => now()->toDateString(), 'amount' => 1, 'reason' => 'akun salah',
            'account_id' => Account::where('system_key', 'sales')->value('id')]);
    }
}
