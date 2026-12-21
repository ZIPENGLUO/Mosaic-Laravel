<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recurring_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ledger_id')->constrained('ledgers')->cascadeOnDelete();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->foreignId('account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->foreignId('category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->string('title', 120);
            $table->enum('type', ['income', 'expense']);
            $table->decimal('amount', 15, 2);
            $table->enum('frequency', ['daily', 'weekly', 'monthly', 'yearly']);
            $table->unsignedTinyInteger('day_of_week')->nullable();
            $table->unsignedTinyInteger('day_of_month')->nullable();
            $table->unsignedTinyInteger('month_of_year')->nullable();
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->text('note')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_run_at')->nullable();
            $table->timestamps();

            $table->index(['ledger_id', 'is_active'], 'idx_recurring_rules_ledger_active');
        });

        DB::statement("ALTER TABLE `transactions` MODIFY COLUMN `source` ENUM('manual', 'ocr', 'recurring') NOT NULL DEFAULT 'manual'");

        Schema::table('transactions', function (Blueprint $table) {
            $table->foreignId('recurring_rule_id')->nullable()->after('source')->constrained('recurring_rules')->nullOnDelete();
            $table->string('recurring_cycle_key', 32)->nullable()->after('recurring_rule_id');
            $table->unique(['recurring_rule_id', 'recurring_cycle_key'], 'uniq_transactions_recurring_rule_cycle');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropUnique('uniq_transactions_recurring_rule_cycle');
            $table->dropConstrainedForeignId('recurring_rule_id');
            $table->dropColumn('recurring_cycle_key');
        });

        DB::statement("ALTER TABLE `transactions` MODIFY COLUMN `source` ENUM('manual', 'ocr') NOT NULL DEFAULT 'manual'");
        Schema::dropIfExists('recurring_rules');
    }
};
