<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Allow assignments.type = 'mixed'.
 *
 * Laravel's enum() is created differently per driver, so each is altered
 * explicitly instead of relying on ->change():
 *  - PostgreSQL: varchar(255) with an inline CHECK constraint. The actual
 *    constraint name(s) are looked up in pg_constraint, dropped, and replaced
 *    by one named constraint.
 *  - MySQL/MariaDB: native ENUM, widened with MODIFY.
 *  - SQLite: varchar with an inline CHECK, rebuilt through Schema ->change().
 *
 * No row is modified. The down migration refuses to run while mixed
 * assignments exist, because narrowing the constraint would reject them.
 */
return new class extends Migration
{
    private const LEGACY = ['essay', 'mcq', 'code'];

    private const WITH_MIXED = ['essay', 'mcq', 'code', 'mixed'];

    public function up(): void
    {
        $this->setAllowedTypes(self::WITH_MIXED);
    }

    public function down(): void
    {
        if (DB::table('assignments')->where('type', 'mixed')->exists()) {
            throw new RuntimeException(
                'Cannot remove the mixed assignment type while mixed assignments exist.'
            );
        }

        $this->setAllowedTypes(self::LEGACY);
    }

    private function setAllowedTypes(array $types): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'pgsql') {
            $this->replacePostgresCheck($types);

            return;
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $list = $this->sqlList($types);

            DB::statement("ALTER TABLE assignments MODIFY type ENUM({$list}) NOT NULL");

            return;
        }

        Schema::table('assignments', function (Blueprint $table) use ($types) {
            $table->enum('type', $types)->change();
        });
    }

    private function replacePostgresCheck(array $types): void
    {
        $constraints = DB::select(
            <<<'SQL'
                SELECT con.conname
                FROM pg_constraint con
                JOIN pg_class rel ON rel.oid = con.conrelid
                JOIN pg_namespace nsp ON nsp.oid = rel.relnamespace
                JOIN pg_attribute att ON att.attrelid = rel.oid AND att.attnum = ANY (con.conkey)
                WHERE con.contype = 'c'
                  AND rel.relname = 'assignments'
                  AND nsp.nspname = current_schema()
                  AND att.attname = 'type'
                SQL
        );

        foreach ($constraints as $constraint) {
            DB::statement('ALTER TABLE assignments DROP CONSTRAINT "'.str_replace('"', '""', $constraint->conname).'"');
        }

        $list = $this->sqlList($types);

        DB::statement("ALTER TABLE assignments ADD CONSTRAINT assignments_type_check CHECK (type IN ({$list}))");
    }

    /**
     * Quote the fixed type constants as SQL string literals. The values are
     * compile-time constants (no user input), so standard '' escaping is
     * sufficient and no live PDO connection is needed.
     */
    private function sqlList(array $types): string
    {
        return implode(', ', array_map(
            fn (string $type) => "'".str_replace("'", "''", $type)."'",
            $types
        ));
    }
};
