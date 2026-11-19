<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_categories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name_ar')->unique();
            $table->string('name_en')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // K4/K6: catalog items. current_stock is a cached balance, ALWAYS changed together with a stock movement
        // (StockLedger, under a row lock); the CHECK is the database backstop for "never below zero" (ST2).
        Schema::create('store_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('category_id')->constrained('store_categories')->restrictOnDelete();
            $table->string('code', 64)->nullable()->unique();
            $table->string('name_ar');
            $table->string('name_en')->nullable();
            $table->text('description')->nullable();
            $table->string('unit', 16);                 // piece | box | pack | ream | set | kg | litre | metre
            $table->string('kind', 16);                 // consumable | returnable (ST3)
            $table->boolean('track_serials')->default(false); // returnable assets with serial numbers (K4)
            $table->decimal('min_stock', 12, 3)->default(0);
            $table->decimal('current_stock', 12, 3)->default(0);
            $table->boolean('below_min_alerted')->default(false); // K6: alert once per crossing below the minimum
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
            $table->softDeletes();

            $table->index('category_id');
        });

        Schema::create('store_item_units', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('item_id')->constrained('store_items')->restrictOnDelete();
            $table->string('serial_number', 128);
            $table->string('status', 16); // in_stock | in_custody | written_off
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['item_id', 'serial_number']);
        });

        // K5: item requests (approval engine subject, request type store_item).
        Schema::create('item_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignUuid('for_department_id')->nullable()->constrained('departments')->restrictOnDelete(); // shared custody (K1/K5)
            $table->text('reason')->nullable();
            $table->string('status', 24)->index(); // pending | approved | rejected | cancelled | partially_handed_over | handed_over | closed
            $table->foreignUuid('submitted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('close_note')->nullable(); // Administration closes the remaining (K5)
            $table->timestamps();

            $table->index('employee_id');
        });

        Schema::create('item_request_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('item_request_id')->constrained('item_requests')->cascadeOnDelete();
            $table->foreignUuid('item_id')->constrained('store_items')->restrictOnDelete();
            $table->decimal('quantity_requested', 12, 3);
            $table->decimal('quantity_approved', 12, 3)->nullable(); // K5: lowered by the Administration step
            $table->decimal('quantity_handed_over', 12, 3)->default(0);
            $table->text('approval_note')->nullable();
            $table->timestamps();

            $table->unique(['item_request_id', 'item_id']);
        });

        // K2: the handover record (محضر استلام). Numbered per year; acknowledged in the app by the recipient.
        Schema::create('handovers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('number', 32)->unique(); // HO-2026-0001
            $table->foreignUuid('item_request_id')->nullable()->constrained('item_requests')->restrictOnDelete(); // null = direct (K5)
            $table->string('recipient_type', 16); // employee | department
            $table->foreignUuid('recipient_employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->foreignUuid('recipient_department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->foreignUuid('received_by_employee_id')->constrained('employees')->restrictOnDelete(); // who physically receives / acknowledges
            $table->foreignUuid('handed_over_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('handed_over_at');
            $table->text('reason')->nullable(); // required for a direct handover
            $table->text('notes')->nullable();
            $table->timestampTz('acknowledged_at')->nullable();
            $table->foreignUuid('acknowledged_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('transferred_from_custody_id')->nullable(); // K8 transfers (FK below)
            $table->timestamps();

            $table->index('recipient_employee_id');
            $table->index('recipient_department_id');
        });

        Schema::create('handover_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('handover_id')->constrained('handovers')->cascadeOnDelete();
            $table->foreignUuid('item_id')->constrained('store_items')->restrictOnDelete();
            $table->foreignUuid('unit_id')->nullable()->constrained('store_item_units')->restrictOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->uuid('stock_movement_id')->nullable(); // FK below
            $table->timestamps();
        });

        // ST3/ST4: one row per returnable thing (or quantity) in someone's custody. Consumables never create custody.
        Schema::create('custody_records', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('item_id')->constrained('store_items')->restrictOnDelete();
            $table->foreignUuid('unit_id')->nullable()->constrained('store_item_units')->restrictOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->string('holder_type', 16); // employee | department
            $table->foreignUuid('holder_employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->foreignUuid('holder_department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->foreignUuid('handover_line_id')->constrained('handover_lines')->restrictOnDelete();
            $table->string('status', 16); // open | returned | written_off | transferred
            $table->timestampTz('opened_at');
            $table->timestampTz('closed_at')->nullable();
            $table->foreignUuid('closed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('close_reason')->nullable();
            $table->timestamps();
        });

        Schema::table('handovers', function (Blueprint $table) {
            $table->foreign('transferred_from_custody_id')->references('id')->on('custody_records')->nullOnDelete();
        });

        // Append-only stock ledger (the only way stock changes).
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('item_id')->constrained('store_items')->restrictOnDelete();
            $table->string('type', 20); // receipt | handover | return | adjustment_in | adjustment_out | write_off
            $table->smallInteger('direction'); // +1 | -1
            $table->decimal('quantity', 12, 3);
            $table->decimal('balance_after', 12, 3);
            $table->timestampTz('occurred_at');
            $table->foreignUuid('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('item_request_id')->nullable()->constrained('item_requests')->restrictOnDelete();
            $table->foreignUuid('handover_id')->nullable()->constrained('handovers')->restrictOnDelete();
            $table->foreignUuid('custody_record_id')->nullable()->constrained('custody_records')->restrictOnDelete();
            $table->uuid('inventory_count_id')->nullable();
            $table->foreignUuid('unit_id')->nullable()->constrained('store_item_units')->restrictOnDelete();
            $table->text('reason')->nullable(); // required for adjustments and write-offs
            $table->string('supplier')->nullable();
            $table->string('reference_no', 64)->nullable();
            $table->timestamps();

            $table->index(['item_id', 'occurred_at']);
        });

        Schema::table('handover_lines', function (Blueprint $table) {
            $table->foreign('stock_movement_id')->references('id')->on('stock_movements')->restrictOnDelete();
        });

        Schema::create('custody_returns', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('custody_record_id')->constrained('custody_records')->restrictOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->string('condition', 16); // good | damaged | lost (K3)
            $table->timestampTz('returned_at');
            $table->foreignUuid('received_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('stock_movement_id')->nullable()->constrained('stock_movements')->restrictOnDelete(); // only when good
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('custody_write_offs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('custody_record_id')->nullable()->constrained('custody_records')->restrictOnDelete(); // null = from stock
            $table->foreignUuid('item_id')->constrained('store_items')->restrictOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->text('reason');
            $table->foreignUuid('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete(); // Administration (K8)
            $table->timestampTz('occurred_at');
            $table->foreignUuid('stock_movement_id')->nullable()->constrained('stock_movements')->restrictOnDelete();
            $table->timestamps();
        });

        // K7: one follow-up person per department (history in the audit log).
        Schema::create('department_custody_followers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('department_id')->unique()->constrained('departments')->restrictOnDelete();
            $table->foreignUuid('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignUuid('appointed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('appointed_at');
            $table->timestamps();
        });

        Schema::create('inventory_count_schedules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('department_id')->nullable()->constrained('departments')->restrictOnDelete(); // null = every department with shared custody
            $table->string('frequency', 16); // monthly | quarterly | semiannual | annual
            $table->date('next_due_on');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('inventory_counts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('schedule_id')->nullable()->constrained('inventory_count_schedules')->nullOnDelete();
            $table->foreignUuid('department_id')->constrained('departments')->restrictOnDelete();
            $table->date('due_on');
            $table->string('status', 16)->index(); // open | submitted | reviewed
            $table->foreignUuid('counted_by_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->timestampTz('submitted_at')->nullable();
            $table->foreignUuid('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('reviewed_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['department_id', 'due_on']);
        });

        Schema::create('inventory_count_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('inventory_count_id')->constrained('inventory_counts')->cascadeOnDelete();
            $table->foreignUuid('custody_record_id')->constrained('custody_records')->restrictOnDelete();
            $table->decimal('expected_quantity', 12, 3);
            $table->decimal('counted_quantity', 12, 3)->nullable();
            $table->string('condition', 16)->nullable();
            $table->text('note')->nullable();
            $table->timestamps();

            $table->unique(['inventory_count_id', 'custody_record_id']);
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->foreign('inventory_count_id')->references('id')->on('inventory_counts')->nullOnDelete();
        });

        // K10: a fault report may link to custody.
        Schema::table('fault_reports', function (Blueprint $table) {
            $table->foreignUuid('custody_record_id')->nullable()->after('department_id')->constrained('custody_records')->nullOnDelete();
        });

        // Per-year handover numbering (locked FOR UPDATE when assigning).
        Schema::create('document_counters', function (Blueprint $table) {
            $table->string('key', 32)->primary(); // e.g. 'handover:2026'
            $table->unsignedInteger('last_number')->default(0);
            $table->timestamps();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE store_items
                ADD CONSTRAINT store_items_stock_not_negative CHECK (current_stock >= 0),
                ADD CONSTRAINT store_items_min_not_negative CHECK (min_stock >= 0);
            ALTER TABLE item_request_lines
                ADD CONSTRAINT item_request_lines_quantities CHECK (
                    quantity_requested > 0
                    AND (quantity_approved IS NULL OR (quantity_approved >= 0 AND quantity_approved <= quantity_requested))
                    AND quantity_handed_over >= 0
                    AND quantity_handed_over <= COALESCE(quantity_approved, quantity_requested)
                );
            ALTER TABLE handovers
                ADD CONSTRAINT handovers_one_recipient CHECK (
                    (recipient_type = 'employee' AND recipient_employee_id IS NOT NULL AND recipient_department_id IS NULL)
                    OR (recipient_type = 'department' AND recipient_department_id IS NOT NULL AND recipient_employee_id IS NULL)
                );
            ALTER TABLE handover_lines ADD CONSTRAINT handover_lines_quantity CHECK (quantity > 0);
            ALTER TABLE custody_records
                ADD CONSTRAINT custody_records_one_holder CHECK (
                    (holder_type = 'employee' AND holder_employee_id IS NOT NULL AND holder_department_id IS NULL)
                    OR (holder_type = 'department' AND holder_department_id IS NOT NULL AND holder_employee_id IS NULL)
                ),
                ADD CONSTRAINT custody_records_quantity CHECK (quantity > 0);
            ALTER TABLE stock_movements
                ADD CONSTRAINT stock_movements_quantity CHECK (quantity > 0),
                ADD CONSTRAINT stock_movements_balance CHECK (balance_after >= 0),
                ADD CONSTRAINT stock_movements_direction CHECK (
                    (direction = 1 AND type IN ('receipt', 'return', 'adjustment_in'))
                    OR (direction = -1 AND type IN ('handover', 'adjustment_out', 'write_off'))
                );
            ALTER TABLE custody_returns ADD CONSTRAINT custody_returns_quantity CHECK (quantity > 0);
            ALTER TABLE custody_write_offs ADD CONSTRAINT custody_write_offs_quantity CHECK (quantity > 0);

            CREATE INDEX custody_records_open_employee ON custody_records (holder_employee_id) WHERE status = 'open';
            CREATE INDEX custody_records_open_department ON custody_records (holder_department_id) WHERE status = 'open';

            -- The stock ledger is append-only, like audit_logs.
            CREATE OR REPLACE FUNCTION hr_block_changes() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION '% is append-only: % is not allowed', TG_TABLE_NAME, TG_OP;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER stock_movements_no_update_delete
                BEFORE UPDATE OR DELETE ON stock_movements FOR EACH ROW EXECUTE FUNCTION hr_block_changes();
            CREATE TRIGGER stock_movements_no_truncate
                BEFORE TRUNCATE ON stock_movements FOR EACH STATEMENT EXECUTE FUNCTION hr_block_changes();
        SQL);
    }

    public function down(): void
    {
        Schema::table('fault_reports', fn (Blueprint $table) => $table->dropConstrainedForeignId('custody_record_id'));
        Schema::table('stock_movements', fn (Blueprint $table) => $table->dropForeign(['inventory_count_id']));
        Schema::table('handover_lines', fn (Blueprint $table) => $table->dropForeign(['stock_movement_id']));
        Schema::table('handovers', fn (Blueprint $table) => $table->dropForeign(['transferred_from_custody_id']));
        foreach (['document_counters', 'inventory_count_lines', 'inventory_counts', 'inventory_count_schedules',
            'department_custody_followers', 'custody_write_offs', 'custody_returns', 'stock_movements', 'custody_records',
            'handover_lines', 'handovers', 'item_request_lines', 'item_requests', 'store_item_units', 'store_items',
            'store_categories'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
