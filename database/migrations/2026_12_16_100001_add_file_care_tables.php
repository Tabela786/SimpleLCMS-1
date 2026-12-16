<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * File-care records: handover notes, holiday-cover names, closure
 * checklists and supervision reviews. Existing closed matters gain no
 * closure row — the checklist applies only when a file is closed from
 * now on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('firms', function (Blueprint $table) {
            $table->unsignedSmallInteger('file_retention_years')->default(6)->after('payment_terms_days');
        });

        Schema::create('matter_handovers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('firm_id');
            $table->uuid('matter_id');
            $table->uuid('from_user_id')->nullable();
            $table->uuid('to_user_id')->nullable();
            $table->uuid('prepared_by_id')->nullable();
            $table->text('body');
            $table->string('status', 20)->default('pending');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->foreign('firm_id')->references('id')->on('firms')->cascadeOnDelete();
            $table->foreign('matter_id')->references('id')->on('matters')->cascadeOnDelete();
            $table->foreign('from_user_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('to_user_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('prepared_by_id')->references('id')->on('users')->nullOnDelete();
            $table->index(['firm_id', 'matter_id']);
            $table->index(['to_user_id', 'status']);
        });

        Schema::create('cover_assignments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('firm_id');
            $table->uuid('fee_earner_id');
            $table->uuid('cover_user_id')->nullable();
            $table->uuid('matter_id');
            $table->string('item_type', 32);
            $table->uuid('item_id');
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->timestamps();

            $table->foreign('firm_id')->references('id')->on('firms')->cascadeOnDelete();
            $table->foreign('fee_earner_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('cover_user_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('matter_id')->references('id')->on('matters')->cascadeOnDelete();
            $table->unique(['fee_earner_id', 'item_type', 'item_id'], 'cover_assignments_item_unique');
            $table->index(['firm_id', 'fee_earner_id']);
        });

        Schema::create('matter_closures', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('firm_id');
            $table->uuid('matter_id');
            $table->uuid('closed_by_user_id')->nullable();
            $table->timestamp('closed_at');
            $table->decimal('client_money_balance', 14, 2)->default(0);
            $table->boolean('final_bill_settled')->default(false);
            $table->boolean('documents_filed')->default(false);
            $table->date('retention_until');
            $table->timestamps();

            $table->foreign('firm_id')->references('id')->on('firms')->cascadeOnDelete();
            $table->foreign('matter_id')->references('id')->on('matters')->cascadeOnDelete();
            $table->foreign('closed_by_user_id')->references('id')->on('users')->nullOnDelete();
            $table->index(['firm_id', 'matter_id']);
        });

        Schema::create('file_reviews', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('firm_id');
            $table->uuid('matter_id');
            $table->uuid('reviewer_id')->nullable();
            $table->date('reviewed_on');
            $table->string('rating', 10);
            $table->text('comments');
            $table->timestamps();

            $table->foreign('firm_id')->references('id')->on('firms')->cascadeOnDelete();
            $table->foreign('matter_id')->references('id')->on('matters')->cascadeOnDelete();
            $table->foreign('reviewer_id')->references('id')->on('users')->nullOnDelete();
            $table->index(['firm_id', 'reviewed_on']);
            $table->index(['firm_id', 'matter_id']);
        });

        Schema::create('file_review_actions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('firm_id');
            $table->uuid('file_review_id');
            $table->string('description', 500);
            $table->uuid('task_id')->nullable();
            $table->timestamps();

            $table->foreign('firm_id')->references('id')->on('firms')->cascadeOnDelete();
            $table->foreign('file_review_id')->references('id')->on('file_reviews')->cascadeOnDelete();
            $table->foreign('task_id')->references('id')->on('tasks')->nullOnDelete();
            $table->index(['firm_id', 'file_review_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('file_review_actions');
        Schema::dropIfExists('file_reviews');
        Schema::dropIfExists('matter_closures');
        Schema::dropIfExists('cover_assignments');
        Schema::dropIfExists('matter_handovers');
        Schema::table('firms', function (Blueprint $table) {
            $table->dropColumn('file_retention_years');
        });
    }
};
