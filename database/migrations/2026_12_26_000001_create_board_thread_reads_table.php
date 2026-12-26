<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('t_board_thread_reads', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id');
            $table->foreignId('thread_id')->constrained('t_board_threads')->cascadeOnDelete();
            $table->unsignedBigInteger('last_reply_id')->default(0);
            $table->unsignedBigInteger('last_attachment_id')->default(0);
            $table->primary(['user_id', 'thread_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('t_board_thread_reads');
    }
};
