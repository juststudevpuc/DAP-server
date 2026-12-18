<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('security_events', function (Blueprint $table): void {
            $table->string('source_ip', 45)->nullable();
            $table->string('country_code', 8)->nullable();
            $table->string('target_path', 2048)->nullable();
            $table->string('method', 10)->nullable();
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->string('action_taken', 20)->default('logged');
            $table->timestamp('occurred_at')->nullable();
        });

        Schema::table('security_events', function (Blueprint $table): void {
            $table->index('occurred_at');
            $table->index(['source_ip', 'occurred_at']);
            $table->index(['event_type', 'occurred_at']);
        });

        // Backfill the new dashboard columns for events written before this
        // migration while keeping the legacy columns intact.
        DB::table('security_events')
            ->whereNull('source_ip')
            ->update(['source_ip' => DB::raw('ip_address')]);
        DB::table('security_events')
            ->whereNull('occurred_at')
            ->update(['occurred_at' => DB::raw('created_at')]);

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE security_events ALTER COLUMN metadata TYPE jsonb USING metadata::jsonb');
        }

        Schema::create('blocked_ips', function (Blueprint $table): void {
            $table->id();
            $table->string('ip_address', 45);
            $table->text('reason')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('blocked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['ip_address', 'is_active']);
            $table->index(['is_active', 'expires_at']);
        });

        Schema::create('security_metric_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->timestamp('window_start');
            $table->unsignedInteger('window_minutes');
            $table->unsignedInteger('total_requests')->default(0);
            $table->unsignedInteger('failed_logins')->default(0);
            $table->unsignedInteger('rate_limited_429')->default(0);
            $table->unsignedInteger('blocked_probes')->default(0);
            $table->unsignedInteger('server_5xx')->default(0);
            $table->unsignedInteger('active_sessions')->default(0);
            $table->unsignedSmallInteger('health_score')->default(100);
            $table->string('status_label', 32)->default('Healthy');
            $table->timestamps();

            $table->unique(['window_start', 'window_minutes']);
            $table->index('window_start');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('security_metric_snapshots');
        Schema::dropIfExists('blocked_ips');

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE security_events ALTER COLUMN metadata TYPE json USING metadata::json');
        }

        Schema::table('security_events', function (Blueprint $table): void {
            $table->dropIndex(['occurred_at']);
            $table->dropIndex(['source_ip', 'occurred_at']);
            $table->dropIndex(['event_type', 'occurred_at']);
        });

        Schema::table('security_events', function (Blueprint $table): void {
            $table->dropColumn([
                'source_ip',
                'country_code',
                'target_path',
                'method',
                'status_code',
                'action_taken',
                'occurred_at',
            ]);
        });
    }
};
