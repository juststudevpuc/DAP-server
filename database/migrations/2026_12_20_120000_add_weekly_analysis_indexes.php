<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('weekly_action_plans', function (Blueprint $table): void {
            $table->index(['start_date', 'user_id'], 'weekly_plans_start_user_idx');
        });

        Schema::table('daily_metrics', function (Blueprint $table): void {
            $table->index(['weekly_plan_id', 'record_date'], 'daily_metrics_plan_date_idx');
        });
    }

    public function down(): void
    {
        Schema::table('daily_metrics', function (Blueprint $table): void {
            $table->dropIndex('daily_metrics_plan_date_idx');
        });

        Schema::table('weekly_action_plans', function (Blueprint $table): void {
            $table->dropIndex('weekly_plans_start_user_idx');
        });
    }
};
