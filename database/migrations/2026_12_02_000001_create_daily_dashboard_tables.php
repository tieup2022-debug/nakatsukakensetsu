<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 今日の現場ダッシュボード用テーブル群:
 * - t_intranet_schedules: 旧イントラ「予定表 事務所」の同期データ
 * - t_daily_dashboard_summaries: 日報×配置の現場別サマリーキャッシュ（AIまたはルール抽出）
 * - t_daily_dashboard_memos: 専務・管理者による現場別の補完メモ
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('t_intranet_schedules')) {
            Schema::create('t_intranet_schedules', function (Blueprint $table): void {
                $table->id();
                $table->date('schedule_date')->index();
                $table->string('start_time', 16)->nullable();
                $table->string('title', 255);
                $table->string('location', 255)->nullable();
                $table->string('assignee', 255)->nullable();
                $table->text('note')->nullable();
                $table->string('source_key', 64)->unique();
                $table->timestamp('synced_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('t_daily_dashboard_summaries')) {
            Schema::create('t_daily_dashboard_summaries', function (Blueprint $table): void {
                $table->id();
                $table->date('work_date')->unique();
                $table->longText('payload_json');
                $table->string('source_fingerprint', 64);
                $table->string('generated_by', 32)->default('rule');
                $table->string('model_name', 100)->nullable();
                $table->timestamp('synced_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('t_daily_dashboard_memos')) {
            Schema::create('t_daily_dashboard_memos', function (Blueprint $table): void {
                $table->id();
                $table->date('work_date');
                $table->unsignedBigInteger('workplace_id');
                $table->text('memo');
                $table->unsignedBigInteger('updated_by_user_id')->nullable();
                $table->string('updated_by_name', 255)->nullable();
                $table->timestamps();

                $table->unique(['work_date', 'workplace_id']);
                $table->index('work_date');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('t_daily_dashboard_memos');
        Schema::dropIfExists('t_daily_dashboard_summaries');
        Schema::dropIfExists('t_intranet_schedules');
    }
};
