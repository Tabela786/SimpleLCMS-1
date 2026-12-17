<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Office receipt for an invoice payment, UK payment methods, and a
 * per-firm matter reference prefix. Existing matter numbers and old
 * payment methods (including SEPA) are left as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE financial_transactions MODIFY transaction_type ENUM('client_receipt', 'client_payment', 'client_to_office_transfer', 'reversal', 'bill', 'invoice_payment') NOT NULL");
            DB::statement("ALTER TABLE payments MODIFY method ENUM('stripe_card', 'stripe_sepa', 'bank_transfer', 'cash', 'cheque', 'bacs', 'faster_payments', 'chaps', 'card') NOT NULL");
        } else {
            DB::statement('ALTER TABLE financial_transactions DROP CONSTRAINT IF EXISTS financial_transactions_transaction_type_check');
            DB::statement("ALTER TABLE financial_transactions ADD CONSTRAINT financial_transactions_transaction_type_check CHECK (transaction_type IN ('client_receipt', 'client_payment', 'client_to_office_transfer', 'reversal', 'bill', 'invoice_payment'))");
        }

        Schema::table('payments', function (Blueprint $table) {
            $table->uuid('ledger_transaction_id')->nullable()->after('invoice_id');
            $table->foreign('ledger_transaction_id')->references('id')->on('financial_transactions')->nullOnDelete();
        });

        Schema::table('firms', function (Blueprint $table) {
            $table->string('matter_prefix', 8)->nullable()->after('invoice_prefix');
            $table->unsignedInteger('matter_sequence')->default(0)->after('matter_prefix');
        });
    }

    public function down(): void
    {
        Schema::table('firms', function (Blueprint $table) {
            $table->dropColumn(['matter_prefix', 'matter_sequence']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropForeign(['ledger_transaction_id']);
            $table->dropColumn('ledger_transaction_id');
        });
    }
};
