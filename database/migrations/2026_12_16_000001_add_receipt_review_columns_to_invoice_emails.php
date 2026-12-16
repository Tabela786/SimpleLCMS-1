<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Columns for a payment receipt that staff check before it is sent.
 *
 * Additive only. Existing rows stay queued, sent or failed exactly as they
 * are — nothing already waiting in the queue is rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_emails', function (Blueprint $table) {
            $table->uuid('sent_by_user_id')->nullable()->after('user_id');
            $table->foreign('sent_by_user_id')->references('id')->on('users')->nullOnDelete();

            $table->uuid('declined_by_user_id')->nullable()->after('sent_by_user_id');
            $table->foreign('declined_by_user_id')->references('id')->on('users')->nullOnDelete();

            $table->timestamp('declined_at')->nullable()->after('sent_at');
        });
    }

    public function down(): void
    {
        Schema::table('invoice_emails', function (Blueprint $table) {
            $table->dropForeign(['sent_by_user_id']);
            $table->dropForeign(['declined_by_user_id']);
            $table->dropColumn(['sent_by_user_id', 'declined_by_user_id', 'declined_at']);
        });
    }
};
