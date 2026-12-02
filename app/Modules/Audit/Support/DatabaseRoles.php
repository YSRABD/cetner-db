<?php

namespace App\Modules\Audit\Support;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The application's own database role (D-057). The tables belong to the owner role, which only the migrations use;
 * the running application connects as a role that reads and writes rows and nothing more: it cannot change the
 * schema, so it cannot switch off a guard trigger, and it holds no UPDATE or DELETE on the history.
 */
final class DatabaseRoles
{
    /** Rows are only ever added: no UPDATE, no DELETE. */
    public const APPEND_ONLY = [
        'audit_events', 'audit_seals', 'audit_seal_items', 'employee_change_items', 'employee_reviews', 'record_change_items',
    ];

    /** Rows change but are never deleted (their triggers refuse it, or nothing in the application deletes them). */
    public const NO_DELETE = [
        'employees', 'employee_change_sets', 'employee_documents', 'employee_attendance', 'employee_conduct_records',
        'employee_debts', 'employee_debt_payments', 'employee_movements', 'record_change_sets', 'imports', 'import_rows',
        'staff_users', 'roles', 'permissions', 'field_definitions', 'work_settings',
    ];

    /** Not the application's at all. */
    public const NONE = ['migrations'];

    /**
     * Create the role if it is missing, set its password, and give it exactly its rights on every table there is
     * now. Run as the owner after every migration (the `migrate` service does).
     */
    public static function grant(string $role, string $password): void
    {
        if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $role) !== 1) {
            throw new InvalidArgumentException('The application role name must be lower-case letters, digits and _.');
        }

        if ($role === DB::connection()->getConfig('username')) {
            throw new InvalidArgumentException('The application role must not be the owner role.');
        }

        $pdo = DB::connection()->getPdo();
        $database = DB::connection()->getDatabaseName();
        $quotedPassword = $pdo->quote($password);

        if (! DB::table('pg_roles')->where('rolname', $role)->exists()) {
            DB::statement("CREATE ROLE {$role} LOGIN");
        }

        DB::statement("ALTER ROLE {$role} WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS INHERIT PASSWORD {$quotedPassword}");
        DB::statement('GRANT CONNECT ON DATABASE "'.str_replace('"', '""', $database).'" TO '.$role);
        DB::statement("REVOKE CREATE ON SCHEMA public FROM PUBLIC, {$role}");
        DB::statement("GRANT USAGE ON SCHEMA public TO {$role}");
        DB::statement("REVOKE ALL ON ALL TABLES IN SCHEMA public FROM {$role}");
        DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO {$role}");
        DB::statement("GRANT USAGE, SELECT, UPDATE ON ALL SEQUENCES IN SCHEMA public TO {$role}");

        $tables = DB::table('pg_tables')->where('schemaname', 'public')->pluck('tablename')->all();
        $present = fn (array $names) => implode(', ', array_intersect($names, $tables));

        if ($present(self::APPEND_ONLY) !== '') {
            DB::statement('REVOKE UPDATE, DELETE ON '.$present(self::APPEND_ONLY)." FROM {$role}");
        }

        if ($present(self::NO_DELETE) !== '') {
            DB::statement('REVOKE DELETE ON '.$present(self::NO_DELETE)." FROM {$role}");
        }

        if ($present(self::NONE) !== '') {
            DB::statement('REVOKE ALL ON '.$present(self::NONE)." FROM {$role}");
        }
    }
}
