<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->addIndex('matters', ['firm_id', 'status', 'updated_at'], 'matters_firm_status_updated_idx');
        $this->addIndex('documents', ['firm_id', 'matter_id', 'created_at'], 'documents_firm_matter_created_idx');
        $this->addIndex('tasks', ['firm_id', 'status', 'due_date'], 'tasks_firm_status_due_idx');
        $this->addIndex('notes', ['firm_id', 'matter_id', 'created_at'], 'notes_firm_matter_created_idx');
        $this->addIndex('invoices', ['firm_id', 'status', 'created_at'], 'invoices_firm_status_created_idx');
    }

    public function down(): void
    {
        $this->dropIndex('matters', 'matters_firm_status_updated_idx');
        $this->dropIndex('documents', 'documents_firm_matter_created_idx');
        $this->dropIndex('tasks', 'tasks_firm_status_due_idx');
        $this->dropIndex('notes', 'notes_firm_matter_created_idx');
        $this->dropIndex('invoices', 'invoices_firm_status_created_idx');
    }

    /**
     * @param  list<string>  $columns
     */
    private function addIndex(string $table, array $columns, string $name): void
    {
        if (! Schema::hasTable($table) || Schema::hasIndex($table, $name)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($columns, $name) {
            $blueprint->index($columns, $name);
        });
    }

    private function dropIndex(string $table, string $name): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasIndex($table, $name)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($name) {
            $blueprint->dropIndex($name);
        });
    }
};
