<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->string('reference', 100)->nullable()->after('type');
            $table->unique(['firm_id', 'reference']);
            $table->index(['firm_id', 'email']);
        });

        Schema::create('import_batches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('firm_id');
            $table->uuid('user_id');
            $table->string('type', 40);
            $table->string('source', 20);
            $table->string('original_filename')->nullable();
            $table->string('stored_path')->nullable();
            $table->string('status', 30);
            $table->string('duplicate_mode', 10)->default('skip');
            $table->boolean('dry_run')->default(false);
            $table->json('column_map')->nullable();
            $table->json('headers')->nullable();
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('processed_rows')->default(0);
            $table->unsignedInteger('created_count')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->text('failure_reason')->nullable();
            $table->json('undo_notes')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('undone_at')->nullable();
            $table->uuid('undone_by')->nullable();
            $table->timestamp('file_delete_after')->nullable();
            $table->timestamps();

            $table->foreign('firm_id')->references('id')->on('firms')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
            $table->index(['firm_id', 'created_at']);
        });

        Schema::create('import_batch_records', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('import_batch_id');
            $table->uuid('firm_id');
            $table->string('record_type', 40);
            $table->string('record_id', 64);
            $table->string('fingerprint', 64);
            $table->timestamps();

            $table->foreign('import_batch_id')->references('id')->on('import_batches')->cascadeOnDelete();
            $table->index(['import_batch_id', 'record_type']);
            $table->index(['firm_id', 'record_type', 'record_id']);
        });

        Schema::create('import_identities', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('firm_id');
            $table->string('kind', 40);
            $table->string('reference', 191);
            $table->string('record_type', 40);
            $table->string('record_id', 64);
            $table->timestamps();

            $table->unique(['firm_id', 'kind', 'reference']);
            $table->index(['firm_id', 'record_type', 'record_id']);
        });

        Schema::create('import_row_results', function (Blueprint $table) {
            $table->id();
            $table->uuid('import_batch_id');
            $table->uuid('firm_id');
            $table->unsignedInteger('row_number');
            $table->string('status', 20);
            $table->text('message');
            $table->timestamps();

            $table->foreign('import_batch_id')->references('id')->on('import_batches')->cascadeOnDelete();
            $table->index(['import_batch_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_row_results');
        Schema::dropIfExists('import_identities');
        Schema::dropIfExists('import_batch_records');
        Schema::dropIfExists('import_batches');

        Schema::table('contacts', function (Blueprint $table) {
            $table->dropUnique(['firm_id', 'reference']);
            $table->dropIndex(['firm_id', 'email']);
            $table->dropColumn('reference');
        });
    }
};
