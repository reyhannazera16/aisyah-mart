<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\CashAccount;
use App\Models\ExpenseCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountingHttpTest extends TestCase
{
    use RefreshDatabase;

    public function test_finance_pages_render_and_voucher_flow(): void
    {
        config(['business_defaults.proof_required' => false]); // kewajiban bukti diuji di ProofsTest
        $admin = $this->userWithRole('admin');
        $this->actingAs($admin);
        $kas = CashAccount::create(['code' => 'KAS', 'name' => 'Kas', 'type' => 'cash']);

        foreach (['/finance', "/finance/cash/{$kas->id}", '/finance/vouchers', '/finance/aging/receivable', '/finance/aging/payable', '/accounting/accounts', '/accounting/journals',
            '/accounting/profit-loss', '/accounting/balance-sheet', '/accounting/trial-balance', '/accounting/ledger', '/accounting/cashflow?group=month', '/accounting/tax',
            '/accounting/closing', '/master/expense-categories', '/notifications'] as $url) {
            $this->get($url)->assertOk();
        }

        $this->withHeaders(['X-Idempotency-Key' => 'v1'])->post('/finance/vouchers', ['type' => 'opening', 'date' => now()->toDateString(), 'cash_account_id' => $kas->id, 'amount' => 500000, 'description' => 'Saldo awal'])
            ->assertRedirect();
        $this->flushHeaders()->post('/finance/vouchers', ['type' => 'expense', 'date' => now()->toDateString(), 'cash_account_id' => $kas->id,
            'expense_category_id' => ExpenseCategory::first()->id, 'amount' => 20000, 'description' => 'Parkir'])->assertRedirect();
        $this->assertSame('480000.00', $kas->fresh()->balance);

        $this->post('/accounting/journals', ['date' => now()->toDateString(), 'description' => 'tidak seimbang', 'lines' => [
            ['account_id' => Account::where('system_key', 'drawing')->value('id'), 'debit' => 1000],
            ['account_id' => $kas->fresh()->account_id, 'credit' => 900],
        ]])->assertSessionHasErrors('lines');

        $this->get('/accounting/profit-loss')->assertInertia(fn ($p) => $p->where('report.net_profit', '-20000.00'));
    }

    public function test_cashier_cannot_see_financial_reports(): void
    {
        $this->actingAs($this->userWithRole('cashier'));
        $this->get('/accounting/profit-loss')->assertForbidden();
        $this->get('/finance')->assertForbidden();
        $this->post('/finance/vouchers', [])->assertForbidden();
        $this->post('/accounting/closing', [])->assertForbidden();
        $this->get('/notifications')->assertOk()->assertJsonPath('count', 0);
    }
}
