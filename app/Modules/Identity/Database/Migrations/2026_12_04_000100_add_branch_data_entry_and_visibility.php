<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The owner's rules of 2 Dec (D-058):
 *  - each role can hide employee fields, registers and document kinds from its users (the administrator sets them on
 *    the two data entry roles);
 *  - a branch data entry user sees the employees of one unit and the units under it (`staff_users.unit_id`);
 *  - data entry no longer adds employees, the supervisor does (the administrator approves): for a database seeded
 *    before, `employees.create` moves from data entry's role to the supervisor's. The branch data entry role is made
 *    by the seeder, with data entry's defaults.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE roles
                ADD COLUMN hidden_fields jsonb NOT NULL DEFAULT '[]',
                ADD COLUMN hidden_registers jsonb NOT NULL DEFAULT '[]',
                ADD COLUMN hidden_documents jsonb NOT NULL DEFAULT '[]',
                ADD CONSTRAINT roles_hidden_are_lists CHECK (
                    jsonb_typeof(hidden_fields) = 'array' AND jsonb_typeof(hidden_registers) = 'array'
                    AND jsonb_typeof(hidden_documents) = 'array'
                );

            ALTER TABLE staff_users ADD COLUMN unit_id bigint NULL REFERENCES org_units (id) ON DELETE RESTRICT;
            CREATE INDEX staff_users_unit_id_index ON staff_users (unit_id);
            SQL);

        $create = DB::table('permissions')->where('slug', 'employees.create')->value('id');
        $dataEntry = DB::table('roles')->where('slug', 'data_entry')->value('id');
        $supervisor = DB::table('roles')->where('slug', 'supervisor')->value('id');

        if ($create !== null && $dataEntry !== null) {
            DB::table('permission_role')->where('role_id', $dataEntry)->where('permission_id', $create)->delete();
        }

        if ($create !== null && $supervisor !== null) {
            DB::table('permission_role')->insertOrIgnore(['role_id' => $supervisor, 'permission_id' => $create]);
        }
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE staff_users DROP COLUMN unit_id;
            ALTER TABLE roles DROP CONSTRAINT roles_hidden_are_lists,
                DROP COLUMN hidden_fields, DROP COLUMN hidden_registers, DROP COLUMN hidden_documents;
            SQL);
    }
};
