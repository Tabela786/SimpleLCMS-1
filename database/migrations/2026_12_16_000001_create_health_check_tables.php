<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('health_alerts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('firm_id');
            $table->string('check_key', 64);
            $table->string('area', 32);
            $table->string('severity', 16);
            $table->string('fingerprint', 191);
            $table->uuid('matter_id')->nullable();
            $table->string('title');
            $table->text('reason');
            $table->text('suggested_fix');
            $table->decimal('amount', 12, 2)->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('detected_at');
            $table->timestamp('last_seen_at');
            $table->string('status', 16)->default('open');
            $table->timestamp('reviewed_at')->nullable();
            $table->uuid('reviewed_by')->nullable();
            $table->text('review_note')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();

            $table->foreign('firm_id')->references('id')->on('firms')->cascadeOnDelete();
            $table->foreign('matter_id')->references('id')->on('matters')->nullOnDelete();
            $table->foreign('reviewed_by')->references('id')->on('users')->nullOnDelete();
            $table->unique(['firm_id', 'fingerprint']);
            $table->index(['firm_id', 'status', 'severity']);
        });

        Schema::create('health_reports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('firm_id');
            $table->date('period_start');
            $table->date('period_end');
            $table->json('scores');
            $table->json('top_fixes');
            $table->unsignedInteger('open_count')->default(0);
            $table->unsignedInteger('serious_count')->default(0);
            $table->timestamp('generated_at');
            $table->timestamp('emailed_at')->nullable();
            $table->timestamps();

            $table->foreign('firm_id')->references('id')->on('firms')->cascadeOnDelete();
            $table->unique(['firm_id', 'period_start']);
        });

        Schema::create('health_mail_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('firm_id');
            $table->uuid('user_id');
            $table->string('kind', 32);
            $table->string('period_key', 64);
            $table->timestamp('sent_at');
            $table->timestamps();

            $table->foreign('firm_id')->references('id')->on('firms')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->unique(['firm_id', 'user_id', 'kind', 'period_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('health_mail_logs');
        Schema::dropIfExists('health_reports');
        Schema::dropIfExists('health_alerts');
    }
};
