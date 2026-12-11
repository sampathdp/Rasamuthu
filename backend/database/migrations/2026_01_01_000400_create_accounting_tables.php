<?php

use App\Modules\Core\Database\DatabaseGuards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Double-entry accounting core: chart of accounts, account mappings, journal entries and lines.
 *
 * Integrity is enforced in two layers:
 *  1. App\Modules\Accounting\Services\JournalPostingService (validation, locking, idempotency).
 *  2. MySQL CHECK constraints and triggers created here (balance check on posting,
 *     immutability of posted entries and their lines).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_categories', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name', 100);
            $table->string('account_type', 20)->unique();
            $table->string('normal_balance', 6);
            $table->string('financial_statement', 20);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('account_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_category_id')->constrained()->restrictOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('account_groups')->restrictOnDelete();
            $table->string('code', 20)->unique();
            $table->string('name', 150);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('code', 20)->unique();
            $table->string('name', 150);
            $table->foreignId('account_category_id')->constrained()->restrictOnDelete();
            $table->foreignId('account_group_id')->constrained()->restrictOnDelete();
            $table->char('currency_code', 3)->nullable();
            $table->boolean('is_control_account')->default(false);
            $table->boolean('allow_manual_entries')->default(true);
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->string('description', 500)->nullable();
            $table->userStamps();
            $table->timestamps();

            $table->foreign('currency_code')->references('code')->on('currencies')->restrictOnDelete();
            $table->index(['account_category_id', 'is_active']);
        });

        Schema::create('account_mappings', function (Blueprint $table) {
            $table->id();
            $table->string('mapping_key', 80)->unique();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->string('description', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('journal_entries', function (Blueprint $table) {
            $table->id();
            $table->publicId();
            $table->string('entry_number', 40)->unique();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('financial_year_id')->constrained()->restrictOnDelete();
            $table->foreignId('accounting_period_id')->constrained()->restrictOnDelete();
            $table->date('entry_date');
            $table->string('journal_source', 40);
            $table->string('source_type', 60)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('source_event', 40)->nullable();
            $table->string('source_reference', 60)->nullable();
            $table->string('narration', 500);
            $table->string('status', 20)->default('draft');
            $table->amount('total_debit');
            $table->amount('total_credit');
            $table->char('currency_code', 3);
            $table->decimal('exchange_rate', 18, 8)->default(1);
            $table->postingStamps();
            $table->foreignId('reversal_of_id')->nullable()->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->string('reversal_reason', 500)->nullable();
            $table->userStamps();
            $table->timestamps();

            $table->foreign('currency_code')->references('code')->on('currencies')->restrictOnDelete();
            $table->unique(['source_type', 'source_id', 'source_event'], 'uq_journal_entries_source');
            $table->index(['status', 'entry_date']);
            $table->index(['journal_source', 'entry_date']);
            $table->index(['accounting_period_id', 'status']);
        });
        DatabaseGuards::addCheck('journal_entries', 'chk_journal_entries_totals', 'total_debit >= 0 AND total_credit >= 0');

        Schema::create('journal_entry_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journal_entry_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('line_number');
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->date('entry_date');
            $table->amount('debit');
            $table->amount('credit');
            $table->string('description', 255)->nullable();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->unsignedBigInteger('cash_bank_account_id')->nullable();
            $table->unsignedBigInteger('warehouse_id')->nullable();
            $table->unsignedBigInteger('vehicle_id')->nullable();
            $table->unsignedBigInteger('sales_representative_id')->nullable();
            $table->unsignedBigInteger('tax_type_id')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['journal_entry_id', 'line_number']);
            $table->index(['account_id', 'entry_date']);
            $table->index(['customer_id', 'entry_date']);
            $table->index(['supplier_id', 'entry_date']);
            $table->index(['vehicle_id', 'entry_date']);
            $table->index(['sales_representative_id', 'entry_date']);
        });
        DatabaseGuards::addCheck(
            'journal_entry_lines',
            'chk_journal_entry_lines_one_side',
            'debit >= 0 AND credit >= 0 AND ((debit > 0 AND credit = 0) OR (credit > 0 AND debit = 0))',
        );

        Schema::create('account_opening_balances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('financial_year_id')->constrained()->restrictOnDelete();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->amount('debit');
            $table->amount('credit');
            $table->foreignId('journal_entry_id')->nullable()->constrained()->restrictOnDelete();
            $table->userStamps();
            $table->timestamps();

            $table->unique(['financial_year_id', 'account_id']);
        });

        $this->createJournalTriggers();
    }

    private function createJournalTriggers(): void
    {
        DatabaseGuards::createTrigger('trg_journal_entries_before_update', 'BEFORE', 'UPDATE', 'journal_entries', <<<'SQL'
            DECLARE v_debit DECIMAL(18,2);
            DECLARE v_credit DECIMAL(18,2);
            DECLARE v_lines INT;
            IF OLD.status IN ('posted', 'reversed') THEN
                IF NOT (NEW.entry_number <=> OLD.entry_number AND NEW.entry_date <=> OLD.entry_date
                    AND NEW.accounting_period_id <=> OLD.accounting_period_id AND NEW.branch_id <=> OLD.branch_id
                    AND NEW.total_debit <=> OLD.total_debit AND NEW.total_credit <=> OLD.total_credit
                    AND NEW.source_type <=> OLD.source_type AND NEW.source_id <=> OLD.source_id
                    AND NEW.source_event <=> OLD.source_event AND NEW.journal_source <=> OLD.journal_source
                    AND NEW.narration <=> OLD.narration AND NEW.posted_at <=> OLD.posted_at
                    AND NEW.posted_by <=> OLD.posted_by AND NEW.reversal_of_id <=> OLD.reversal_of_id) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted journal entries are immutable; post a reversal instead';
                END IF;
                IF NOT ((OLD.status = 'posted' AND NEW.status IN ('posted', 'reversed')) OR (OLD.status = 'reversed' AND NEW.status = 'reversed')) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid journal entry status transition';
                END IF;
            END IF;
            IF OLD.status = 'draft' AND NEW.status = 'reversed' THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A draft journal entry cannot be reversed';
            END IF;
            IF OLD.status = 'draft' AND NEW.status = 'posted' THEN
                SELECT COALESCE(SUM(debit), 0), COALESCE(SUM(credit), 0), COUNT(*)
                  INTO v_debit, v_credit, v_lines
                  FROM journal_entry_lines WHERE journal_entry_id = NEW.id;
                IF v_lines < 2 OR v_debit = 0 OR v_debit <> v_credit
                    OR v_debit <> NEW.total_debit OR v_credit <> NEW.total_credit THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Journal entry is not balanced and cannot be posted';
                END IF;
            END IF;
        SQL);

        DatabaseGuards::createTrigger('trg_journal_entries_before_delete', 'BEFORE', 'DELETE', 'journal_entries', <<<'SQL'
            IF OLD.status <> 'draft' THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted journal entries cannot be deleted';
            END IF;
        SQL);

        foreach (['INSERT' => 'NEW', 'UPDATE' => 'OLD', 'DELETE' => 'OLD'] as $event => $row) {
            DatabaseGuards::createTrigger(
                'trg_journal_entry_lines_before_'.strtolower($event),
                'BEFORE',
                $event,
                'journal_entry_lines',
                <<<SQL
                    DECLARE v_status VARCHAR(20);
                    SELECT status INTO v_status FROM journal_entries WHERE id = {$row}.journal_entry_id;
                    IF v_status IS NULL OR v_status <> 'draft' THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Lines of a posted journal entry are immutable';
                    END IF;
                SQL,
            );
        }
    }

    public function down(): void
    {
        foreach (['insert', 'update', 'delete'] as $event) {
            DatabaseGuards::dropTrigger("trg_journal_entry_lines_before_{$event}");
        }
        DatabaseGuards::dropTrigger('trg_journal_entries_before_delete');
        DatabaseGuards::dropTrigger('trg_journal_entries_before_update');
        Schema::dropIfExists('account_opening_balances');
        Schema::dropIfExists('journal_entry_lines');
        Schema::dropIfExists('journal_entries');
        Schema::dropIfExists('account_mappings');
        Schema::dropIfExists('accounts');
        Schema::dropIfExists('account_groups');
        Schema::dropIfExists('account_categories');
    }
};
