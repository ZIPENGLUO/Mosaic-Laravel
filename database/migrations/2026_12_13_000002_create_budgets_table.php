<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('budgets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ledger_id')->constrained('ledgers')->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->constrained('categories')->cascadeOnDelete();
            $table->string('month', 7);
            $table->string('scope_key', 32);
            $table->decimal('amount', 12, 2);
            $table->unsignedTinyInteger('alert_threshold')->default(80);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['ledger_id', 'month', 'scope_key'], 'uniq_budgets_ledger_month_scope');
            $table->index(['ledger_id', 'month'], 'idx_budgets_ledger_month');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('budgets');
    }
};
