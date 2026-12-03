<?php

namespace Tests\Feature;

use App\Models\BankReconciliation;
use App\Models\CashAccount;
use App\Models\CashTransaction;
use App\Models\CashVoucher;
use App\Models\Customer;
use App\Models\Department;
use App\Models\ExpenseCategory;
use App\Models\Giro;
use App\Models\JournalEntry;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Project;
use App\Models\RecurringTransaction;
use App\Models\Sale;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinanceExtrasHttpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['business_defaults.proof_required' => false]); // kewajiban bukti diuji di ProofsTest
        $this->actingAs($this->userWithRole('admin'));
    }

    public function test_pages_and_flows_through_http(): void
    {
        $wh = Warehouse::create(['code' => 'GU', 'name' => 'Gudang', 'is_default' => true]);
        $kas = CashAccount::create(['code' => 'KAS', 'name' => 'Kas', 'type' => 'cash']);
        $bank = CashAccount::create(['code' => 'BCA', 'name' => 'BCA', 'type' => 'bank']);
        PaymentMethod::create(['code' => 'KREDIT', 'name' => 'Tempo', 'type' => 'credit']);
        $cust = Customer::create(['code' => 'C1', 'name' => 'Toko Maju', 'term_type' => 'credit', 'term_days' => 30]);
        $p = Product::create(['sku' => 'A', 'name' => 'Produk A', 'base_unit_id' => $this->unit()->id, 'selling_price' => 50000]);
        $p->units()->create(['unit_id' => $p->base_unit_id, 'conversion' => 1, 'is_base' => true]);
        $this->post('/inventory/in', ['source' => 'opening', 'date' => now()->toDateString(), 'warehouse_id' => $wh->id, 'post' => true,
            'items' => json_encode([['product_id' => $p->id, 'qty' => 50, 'unit_price' => 30000]])])->assertSessionHasNoErrors();
        $this->post('/finance/vouchers', ['type' => 'opening', 'date' => now()->toDateString(), 'cash_account_id' => $kas->id, 'amount' => 5000000, 'description' => 'Modal'])->assertSessionHasNoErrors();

        // master proyek, departemen, tag
        $this->post('/master/projects', ['code' => 'prj-a', 'name' => 'Proyek A', 'status' => 'active', 'budget' => 1000000, 'start_date' => now()->toDateString()])->assertSessionHasNoErrors();
        $this->post('/master/departments', ['code' => 'ONLINE', 'name' => 'Online', 'is_active' => true])->assertSessionHasNoErrors();
        $this->post('/master/tags', ['name' => 'Ramadan'])->assertSessionHasNoErrors();
        $prj = Project::where('code', 'PRJ-A')->firstOrFail();
        foreach (['/master/projects', '/master/departments', '/master/tags', '/finance/recurring', '/finance/giros', '/finance/giros?direction=out',
            '/finance/reconciliations', '/finance/notes', '/finance/notes?party_type=supplier', '/reports/project-profit', '/reports/department-profit', '/sales/create', '/sales-docs/orders/create'] as $url) {
            $this->get($url)->assertOk();
        }

        // faktur bertanda proyek lewat form
        $this->post('/sales', ['date' => now()->toDateString(), 'customer_id' => $cust->id, 'warehouse_id' => $wh->id, 'items' => [['product_id' => $p->id, 'qty' => 4]],
            'payments' => [['payment_method_id' => PaymentMethod::first()->id, 'amount' => 200000]], 'project_id' => $prj->id,
            'department_id' => Department::first()->id, 'tags' => ['Ramadan', 'Grosir']])->assertRedirect();
        $sale = Sale::firstOrFail();
        $this->assertSame($prj->id, $sale->project_id);
        $this->get("/sales/{$sale->id}")->assertOk()->assertInertia(fn ($pg) => $pg->where('sale.project.code', 'PRJ-A')->where('sale.tags', ['Ramadan', 'Grosir']));
        $this->get('/reports/project-profit')->assertInertia(fn ($pg) => $pg->where('result.rows.0.net_sales', '200000.00'));
        $this->get("/accounting/journals?project={$prj->id}")->assertOk();

        // voucher & jurnal manual bertanda
        $this->post('/finance/vouchers', ['type' => 'expense', 'date' => now()->toDateString(), 'cash_account_id' => $kas->id, 'expense_category_id' => ExpenseCategory::first()->id,
            'amount' => 10000, 'description' => 'Bensin', 'project_id' => $prj->id, 'tags' => ['Ramadan']])->assertRedirect();
        $this->assertSame($prj->id, CashVoucher::where('type', 'expense')->value('project_id'));
        $this->post('/finance/vouchers', ['type' => 'expense', 'date' => now()->toDateString(), 'cash_account_id' => $kas->id, 'expense_category_id' => ExpenseCategory::first()->id,
            'amount' => 10000, 'description' => 'X', 'project_id' => 999999])->assertSessionHasErrors('project_id');

        // transaksi berulang
        $this->post('/finance/recurring', ['name' => 'Internet', 'kind' => 'voucher', 'frequency' => 'monthly', 'interval' => 1, 'start_date' => now()->toDateString(), 'is_active' => true,
            'template' => ['type' => 'expense', 'cash_account_id' => $kas->id, 'expense_category_id' => ExpenseCategory::first()->id, 'amount' => 350000, 'description' => 'Internet bulanan']])
            ->assertSessionHasNoErrors();
        $rec = RecurringTransaction::firstOrFail();
        $this->post("/finance/recurring/{$rec->id}/run")->assertSessionHas('success');
        $this->assertSame(1, $rec->fresh()->run_count);
        $this->post('/finance/recurring', ['name' => 'Bad', 'kind' => 'voucher', 'frequency' => 'monthly', 'interval' => 1, 'start_date' => now()->toDateString(),
            'template' => ['type' => 'expense', 'cash_account_id' => $kas->id, 'amount' => 1, 'description' => 'x']])->assertSessionHasErrors('template.expense_category_id');
        $this->get('/finance/recurring')->assertInertia(fn ($pg) => $pg->where('rows.0.runs.0.status', 'success'));
        $this->post("/finance/recurring/{$rec->id}/toggle");
        $this->assertFalse($rec->fresh()->is_active);

        // giro
        $this->getJson("/finance/giros/invoices?direction=in&party={$cust->id}")->assertJsonPath('0.id', $sale->id);
        $this->post('/finance/giros', ['direction' => 'in', 'instrument' => 'giro', 'customer_id' => $cust->id, 'invoice_id' => $sale->id, 'giro_number' => 'BG1',
            'date' => now()->toDateString(), 'due_date' => now()->addDays(2)->toDateString(), 'amount' => 150000])->assertSessionHasNoErrors();
        $g = Giro::firstOrFail();
        $this->get('/finance/giros')->assertInertia(fn ($pg) => $pg->where('summary.in.due', 1));
        $this->post("/finance/giros/{$g->id}/clear", ['cash_account_id' => $bank->id, 'date' => now()->toDateString()])->assertSessionHas('success');
        $this->assertSame('150000.00', $bank->fresh()->balance);

        // nota kredit
        $this->post('/finance/notes', ['party_type' => 'customer', 'invoice_id' => $sale->id, 'date' => now()->toDateString(), 'amount' => 10000, 'reason' => 'Potongan harga'])
            ->assertRedirect();
        $this->assertSame('40000.00', $sale->fresh()->balance_due);
        $this->assertTrue(JournalEntry::where('description', 'like', 'Nota kredit%')->where('project_id', $prj->id)->exists());

        // rekonsiliasi bank
        $this->post('/finance/reconciliations', ['cash_account_id' => $bank->id, 'statement_date' => now()->toDateString(), 'statement_balance' => 150000])->assertRedirect();
        $r = BankReconciliation::firstOrFail();
        $tx = CashTransaction::where('cash_account_id', $bank->id)->firstOrFail();
        $this->put("/finance/reconciliations/{$r->id}", ['ids' => [$tx->id]])->assertRedirect();
        $this->get("/finance/reconciliations/{$r->id}")->assertOk()->assertInertia(fn ($pg) => $pg->where('rec.difference', '0.00'));
        $this->post("/finance/reconciliations/{$r->id}/complete")->assertSessionHas('success');
        $this->assertSame('completed', $r->fresh()->status);
    }

    public function test_permissions(): void
    {
        $this->actingAs($this->userWithRole('cashier'));
        foreach (['/finance/recurring', '/finance/giros', '/finance/reconciliations', '/finance/notes', '/reports/project-profit'] as $url) {
            $this->get($url)->assertForbidden();
        }
        $this->actingAs($this->userWithRole('finance'));
        $this->get('/finance/giros')->assertOk();
        $this->get('/master/projects')->assertOk();
        $this->post('/master/projects', ['code' => 'X', 'name' => 'X', 'status' => 'active'])->assertForbidden();
        $this->actingAs($this->userWithRole('owner'));
        $this->get('/finance/notes')->assertOk()->assertInertia(fn ($pg) => $pg->where('can.manage', false));
        $this->post('/finance/recurring', ['kind' => 'voucher'])->assertForbidden();
    }
}
