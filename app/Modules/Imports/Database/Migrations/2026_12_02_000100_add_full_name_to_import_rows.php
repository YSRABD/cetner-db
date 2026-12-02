<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who a staged row is about (feedback item 8, D-056), stored with the row as staged. The guard now freezes it, and
 * the other columns a staged row never changes (its action, number and changes) that it did not list before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('import_rows', function (Blueprint $table) {
            $table->string('full_name', 300)->nullable();
        });

        $this->guard('OR NEW.action <> OLD.action OR NEW.personal_number IS DISTINCT FROM OLD.personal_number'
            .' OR NEW.full_name IS DISTINCT FROM OLD.full_name OR NEW.cells <> OLD.cells OR NEW.values <> OLD.values'
            .' OR NEW.changes IS DISTINCT FROM OLD.changes OR NEW.issues <> OLD.issues');
    }

    public function down(): void
    {
        $this->guard('OR NEW.cells <> OLD.cells OR NEW.values <> OLD.values OR NEW.issues <> OLD.issues');

        Schema::table('import_rows', function (Blueprint $table) {
            $table->dropColumn('full_name');
        });
    }

    /** The guard of 2026_11_30_000100, with the staged row's frozen columns after its import, sheet, line and status. */
    private function guard(string $rowClause): void
    {
        DB::unprepared(str_replace('ROW_CLAUSE', $rowClause, <<<'SQL'
            CREATE OR REPLACE FUNCTION imports_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION '% rows are never deleted', TG_TABLE_NAME USING ERRCODE = 'restrict_violation';
                END IF;
                IF TG_TABLE_NAME = 'imports' THEN
                    IF NEW.sha256 <> OLD.sha256 OR NEW.file_name <> OLD.file_name OR NEW.uploaded_by <> OLD.uploaded_by
                       OR NEW.uploaded_at <> OLD.uploaded_at OR NEW.duplicates <> OLD.duplicates THEN
                        RAISE EXCEPTION 'imports: what was uploaded never changes' USING ERRCODE = 'restrict_violation';
                    END IF;
                    IF OLD.status NOT IN ('pending', 'applying') AND NEW.status <> OLD.status THEN
                        RAISE EXCEPTION 'imports: a decided import is not decided again' USING ERRCODE = 'restrict_violation';
                    END IF;
                    IF OLD.status = 'applying' AND NEW.status NOT IN ('applying', 'approved', 'failed') THEN
                        RAISE EXCEPTION 'imports: an import being applied ends approved or failed' USING ERRCODE = 'restrict_violation';
                    END IF;
                ELSE
                    -- A staged row only learns what it made (its employee or record).
                    IF NEW.import_id <> OLD.import_id OR NEW.sheet <> OLD.sheet OR NEW.line <> OLD.line OR NEW.status <> OLD.status
                       ROW_CLAUSE THEN
                        RAISE EXCEPTION 'import_rows: a staged row never changes' USING ERRCODE = 'restrict_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;
            SQL));
    }
};
