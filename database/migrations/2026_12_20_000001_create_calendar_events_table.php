<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ledger_id')->constrained('ledgers')->cascadeOnDelete();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->string('title', 120);
            $table->date('event_date');
            $table->string('event_time', 5)->nullable();
            $table->decimal('amount_hint', 12, 2)->nullable();
            $table->enum('status', ['pending', 'done'])->default('pending');
            $table->text('note')->nullable();
            $table->timestamps();

            $table->index(['ledger_id', 'event_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_events');
    }
};
