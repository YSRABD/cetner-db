<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Protecting the audit log (D-057).
 *  - Every event records the device it came from (the token's device; the login names its own).
 *  - Seals: every minute the events not yet sealed are fingerprinted together with the previous seal's hash, so a
 *    row changed, removed or slipped in later around the application breaks the chain; the nightly check recomputes
 *    it, and the head is written to its own log each night, to be kept off the server.
 *  - The audit log's own events (`audit.*`) are security events.
 * Seals and their items are append-only, like the events.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE audit_events ADD COLUMN device_id uuid NULL REFERENCES staff_devices (id) ON DELETE RESTRICT;
            CREATE INDEX audit_events_device_id_created_at_index ON audit_events (device_id, created_at);

            ALTER TABLE audit_events
                DROP CONSTRAINT audit_events_category_follows_event,
                ADD CONSTRAINT audit_events_category_follows_event CHECK (
                    (category = 'security') = (event LIKE 'access.%' OR event LIKE 'device.%' OR event LIKE 'auth.%'
                        OR event LIKE 'audit.%' OR event = 'documents.downloaded')
                );

            CREATE TABLE audit_seals (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                version smallint NOT NULL,
                previous_hash char(64) NULL,
                hash char(64) NOT NULL,
                events_count integer NOT NULL,
                first_event_at timestamptz NOT NULL,
                last_event_at timestamptz NOT NULL,
                scanned_from timestamptz NULL,
                sealed_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT audit_seals_hash_hex CHECK (hash ~ '^[0-9a-f]{64}$' AND (previous_hash IS NULL OR previous_hash ~ '^[0-9a-f]{64}$')),
                CONSTRAINT audit_seals_version CHECK (version = 1),
                CONSTRAINT audit_seals_events_count CHECK (events_count > 0)
            );
            -- One first seal, and never two seals after the same one: the chain cannot fork.
            CREATE UNIQUE INDEX audit_seals_one_successor ON audit_seals (previous_hash) NULLS NOT DISTINCT;

            CREATE TABLE audit_seal_items (
                event_id uuid PRIMARY KEY REFERENCES audit_events (id) ON DELETE RESTRICT,
                seal_id bigint NOT NULL REFERENCES audit_seals (id) ON DELETE RESTRICT
            );
            CREATE INDEX audit_seal_items_seal_id_index ON audit_seal_items (seal_id);

            CREATE OR REPLACE FUNCTION audit_seals_refuse_change() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION '% is append-only', TG_TABLE_NAME USING ERRCODE = 'restrict_violation';
            END;
            $$;

            -- A seal follows the last one: its previous hash is the last seal's hash (none for the first).
            CREATE OR REPLACE FUNCTION audit_seals_follow_chain() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                last_hash char(64);
            BEGIN
                SELECT hash INTO last_hash FROM audit_seals ORDER BY id DESC LIMIT 1;

                IF NEW.previous_hash IS DISTINCT FROM last_hash THEN
                    RAISE EXCEPTION 'a seal must follow the last seal' USING ERRCODE = 'check_violation';
                END IF;

                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER audit_seals_follow_chain BEFORE INSERT ON audit_seals
                FOR EACH ROW EXECUTE FUNCTION audit_seals_follow_chain();
            CREATE TRIGGER audit_seals_append_only BEFORE UPDATE OR DELETE ON audit_seals
                FOR EACH ROW EXECUTE FUNCTION audit_seals_refuse_change();
            CREATE TRIGGER audit_seals_no_truncate BEFORE TRUNCATE ON audit_seals
                FOR EACH STATEMENT EXECUTE FUNCTION audit_seals_refuse_change();
            CREATE TRIGGER audit_seal_items_append_only BEFORE UPDATE OR DELETE ON audit_seal_items
                FOR EACH ROW EXECUTE FUNCTION audit_seals_refuse_change();
            CREATE TRIGGER audit_seal_items_no_truncate BEFORE TRUNCATE ON audit_seal_items
                FOR EACH STATEMENT EXECUTE FUNCTION audit_seals_refuse_change();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS audit_seal_items;
            DROP TABLE IF EXISTS audit_seals;
            DROP FUNCTION IF EXISTS audit_seals_follow_chain();
            DROP FUNCTION IF EXISTS audit_seals_refuse_change();

            ALTER TABLE audit_events
                DROP CONSTRAINT audit_events_category_follows_event,
                ADD CONSTRAINT audit_events_category_follows_event CHECK (
                    (category = 'security') = (event LIKE 'access.%' OR event LIKE 'device.%' OR event LIKE 'auth.%' OR event = 'documents.downloaded')
                );
            ALTER TABLE audit_events DROP COLUMN device_id;
            SQL);
    }
};
