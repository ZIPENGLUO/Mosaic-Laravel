<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ledger_id')->constrained()->cascadeOnDelete();
            $table->foreignId('inviter_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('invitee_id')->constrained('users')->cascadeOnDelete();
            // 接受邀请后固定为 member，管理员仅由账本所有者设置。
            $table->enum('status', ['pending', 'accepted', 'rejected'])->default('pending');
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index(['invitee_id', 'status', 'expires_at']);
            $table->index(['ledger_id', 'invitee_id', 'status']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('invitations');
    }
};
