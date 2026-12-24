<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_email_connections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('firm_id');
            $table->uuid('user_id');
            $table->string('provider', 40);
            $table->string('email_address');
            $table->string('display_name')->nullable();
            $table->string('microsoft_user_id')->nullable();
            $table->string('tenant_id')->nullable();
            $table->text('access_token');
            $table->text('refresh_token')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->text('scopes')->nullable();
            $table->timestamp('connected_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'provider']);
            $table->index(['firm_id', 'user_id']);
            $table->foreign('firm_id')->references('id')->on('firms')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('matter_emails', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('firm_id');
            $table->uuid('matter_id');
            $table->uuid('user_id');
            $table->string('direction', 20);
            $table->string('provider', 40)->default('microsoft');
            $table->string('external_message_id')->nullable();
            $table->string('conversation_id')->nullable();
            $table->string('from_name')->nullable();
            $table->string('from_email')->nullable();
            $table->json('to_recipients')->nullable();
            $table->json('cc_recipients')->nullable();
            $table->string('subject')->nullable();
            $table->text('body_preview')->nullable();
            $table->longText('body_html')->nullable();
            $table->longText('body_text')->nullable();
            $table->boolean('has_attachments')->default(false);
            $table->json('attachments_meta')->nullable();
            $table->timestamp('sent_or_received_at')->nullable();
            $table->timestamp('filed_at')->nullable();
            $table->timestamps();

            $table->index(['firm_id', 'matter_id', 'sent_or_received_at'], 'matter_emails_firm_matter_sent_idx');
            $table->unique(['matter_id', 'external_message_id'], 'matter_emails_matter_message_unique');
            $table->foreign('firm_id')->references('id')->on('firms')->cascadeOnDelete();
            $table->foreign('matter_id')->references('id')->on('matters')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('matter_emails');
        Schema::dropIfExists('user_email_connections');
    }
};
