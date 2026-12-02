<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The uploader's reading of the titles the import did not recognise (owner, 2 Dec, D-058): an import read again with
 * a column map is a new import (`column_map`) that replaces the one before (`replaces_id`), cancelled. Both are part
 * of what was uploaded, and the guard freezes them.
 */
return new class extends Migration
{
    private const UPLOADED = 'NEW.sha256 <> OLD.sha256 OR NEW.file_name <> OLD.file_name OR NEW.uploaded_by <> OLD.uploaded_by
                       OR NEW.uploaded_at <> OLD.uploaded_at OR NEW.duplicates <> OLD.duplicates';

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE imports
                ADD COLUMN column_map jsonb NOT NULL DEFAULT '{}',
                ADD COLUMN replaces_id uuid NULL REFERENCES imports (id) ON DELETE RESTRICT,
                ADD CONSTRAINT imports_column_map_object CHECK (jsonb_typeof(column_map) = 'object');
            CREATE UNIQUE INDEX imports_replaced_once ON imports (replaces_id) WHERE replaces_id IS NOT NULL;
            SQL);

        $this->guard(self::UPLOADED."\n                       OR NEW.column_map <> OLD.column_map OR NEW.replaces_id IS DISTINCT FROM OLD.replaces_id");
    }

    public function down(): void
    {
        $this->guard(self::UPLOADED);

        DB::unprepared('ALTER TABLE imports DROP CONSTRAINT imports_column_map_object, DROP COLUMN replaces_id, DROP COLUMN column_map');
    }

    /** The guard of 2026_12_02_000100, with what was uploaded given here. */
    private function guard(string $uploaded): void
    {
        DB::unprepared(str_replace('UPLOADED_CLAUSE', $uploaded, <<<'SQL'
            CREATE OR REPLACE FUNCTION imports_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION '% rows are never deleted', TG_TABLE_NAME USING ERRCODE = 'restrict_violation';
                END IF;
                IF TG_TABLE_NAME = 'imports' THEN
                    IF UPLOADED_CLAUSE THEN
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
                       OR NEW.action <> OLD.action OR NEW.personal_number IS DISTINCT FROM OLD.personal_number OR NEW.full_name IS DISTINCT FROM OLD.full_name OR NEW.cells <> OLD.cells OR NEW.values <> OLD.values OR NEW.changes IS DISTINCT FROM OLD.changes OR NEW.issues <> OLD.issues THEN
                        RAISE EXCEPTION 'import_rows: a staged row never changes' USING ERRCODE = 'restrict_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;
            SQL));
    }
};
