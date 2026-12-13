<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attachments', function (Blueprint $table) {
            $table->string('file_hash', 64)->nullable()->after('size');
            $table->index(['ledger_id', 'file_hash'], 'idx_attachments_ledger_hash');
        });
    }

    public function down(): void
    {
        Schema::table('attachments', function (Blueprint $table) {
            $table->dropIndex('idx_attachments_ledger_hash');
            $table->dropColumn('file_hash');
        });
    }
};
