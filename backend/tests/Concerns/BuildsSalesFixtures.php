<?php

namespace Tests\Concerns;

use App\Modules\Customers\Models\Customer;
use App\Modules\Products\Models\Product;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Services\SalesInvoiceService;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Requires BuildsErpFixtures.
 */
trait BuildsSalesFixtures
{
    protected function cashAccountId(string $glCode = '1010'): int
    {
        $existing = DB::table('cash_bank_accounts')->where('gl_account_id', $this->accountId($glCode))->value('id');
        if ($existing !== null) {
            return (int) $existing;
        }

        return (int) DB::table('cash_bank_accounts')->insertGetId([
            'ulid' => (string) Str::ulid(), 'code' => 'CB'.$glCode, 'name' => 'Cash '.$glCode, 'account_kind' => 'cash',
            'branch_id' => $this->branch->id, 'currency_code' => 'LKR', 'gl_account_id' => $this->accountId($glCode),
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * A representative's own cash float (decision BD-12): cash and cheques they collect go here.
     */
    protected function representativeCashAccountId(int $representativeId, string $glCode = '1030'): int
    {
        return (int) DB::table('cash_bank_accounts')->insertGetId([
            'ulid' => (string) Str::ulid(), 'code' => 'FLOAT'.$representativeId, 'name' => 'Rep float '.$representativeId, 'account_kind' => 'cash',
            'branch_id' => $this->branch->id, 'currency_code' => 'LKR', 'gl_account_id' => $this->accountId($glCode),
            'sales_representative_id' => $representativeId, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * The company bank account; transfers and card payments go here.
     */
    protected function bankAccountId(string $glCode = '1100'): int
    {
        return (int) DB::table('cash_bank_accounts')->insertGetId([
            'ulid' => (string) Str::ulid(), 'code' => 'BANK'.$glCode, 'name' => 'Bank '.$glCode, 'account_kind' => 'bank',
            'branch_id' => $this->branch->id, 'currency_code' => 'LKR', 'gl_account_id' => $this->accountId($glCode),
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function paymentMethodId(string $code = 'CASH'): int
    {
        return (int) DB::table('payment_methods')->where('code', $code)->value('id');
    }

    /**
     * @param  list<array{product: Product, quantity: string, unit_price?: string, discount_percent?: string, discount_amount?: string, is_free_issue?: bool}>  $lines
     */
    protected function draftInvoice(Customer $customer, Warehouse $warehouse, array $lines, string $saleType = 'credit', array $overrides = []): SalesInvoice
    {
        return app(SalesInvoiceService::class)->createDraft($overrides + [
            'branch_id' => $this->branch->id,
            'customer_id' => $customer->id,
            'warehouse_id' => $warehouse->id,
            'sale_type' => $saleType,
            'invoice_date' => '2026-12-05',
            'items' => array_map(fn (array $line): array => [
                'product_id' => $line['product']->id,
                'unit_id' => $line['product']->base_unit_id,
            ] + array_diff_key($line, ['product' => true]), $lines),
        ]);
    }

    protected function ledgerBalance(string $accountCode): string
    {
        return (string) DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->whereIn('e.status', ['posted', 'reversed'])
            ->where('l.account_id', $this->accountId($accountCode))
            ->selectRaw('COALESCE(SUM(l.debit - l.credit), 0) AS balance')
            ->value('balance');
    }

    protected function assertAllJournalsBalanced(): void
    {
        $unbalanced = DB::table('journal_entries as e')
            ->join('journal_entry_lines as l', 'l.journal_entry_id', '=', 'e.id')
            ->groupBy('e.id')
            ->havingRaw('SUM(l.debit) <> SUM(l.credit)')
            ->pluck('e.id');

        $this->assertSame([], $unbalanced->all(), 'Unbalanced journals found.');
    }

    protected function assertReceivablesSubledgerMatchesControlAccount(): void
    {
        $subledger = (string) DB::table('customer_ledger_entries')->selectRaw('COALESCE(SUM(debit - credit), 0) AS b')->value('b');

        $this->assertSame($this->ledgerBalance('1200'), $subledger, 'Customer sub-ledger does not match Trade Receivables control account.');
    }
}
