<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 人員配置の変更履歴（誰が・いつ・誰を・どこからどこへ動かしたか）。
 * 名前は表示用にスナップショットとして保存し、マスタ削除後も履歴を読めるようにする。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('t_assignment_logs')) {
            return;
        }

        Schema::create('t_assignment_logs', function (Blueprint $table): void {
            $table->id();
            $table->date('work_date')->index();
            $table->unsignedBigInteger('staff_id')->index();
            $table->string('staff_name', 255)->nullable();
            $table->string('action', 16); // place / move / remove / copy
            $table->string('source', 16); // board / legacy / copy
            $table->unsignedBigInteger('from_workplace_id')->nullable();
            $table->string('from_workplace_name', 255)->nullable();
            $table->unsignedBigInteger('to_workplace_id')->nullable();
            $table->string('to_workplace_name', 255)->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_name', 255)->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('t_assignment_logs');
    }
};
