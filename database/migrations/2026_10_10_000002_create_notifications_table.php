<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 64);
            // 非邀请通知此字段为空；级联删除避免保留失效邀请红点。
            $table->foreignId('invitation_id')->nullable()->constrained()->cascadeOnDelete();
            $table->json('data');
            $table->enum('status', ['pending', 'handled'])->default('pending');
            $table->timestamps();
            $table->index(['user_id', 'status', 'created_at']);
            $table->unique('invitation_id');
        });
    }

    public function down()
    {
        Schema::dropIfExists('notifications');
    }
};
