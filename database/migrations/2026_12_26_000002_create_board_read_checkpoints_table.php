<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('t_board_read_checkpoints', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->primary();
            $table->unsignedBigInteger('last_thread_id');
            $table->unsignedBigInteger('last_reply_id');
            $table->unsignedBigInteger('last_attachment_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('t_board_read_checkpoints');
    }
};
