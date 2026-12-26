<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the five Spatie laravel-permission tables — as a COMMITTED migration.
 *
 * ROOT CAUSE THIS FIXES
 * ---------------------
 * Until now the table-creating migration only existed as a runtime artifact:
 * docker/init.sh ran `php artisan vendor:publish --tag="permission-migrations"`,
 * which stamped a freshly dated copy of the package stub into
 * database/migrations at runtime. That copy was never committed, so on any
 * fresh clone or rebuilt container the CREATE migration did not exist at all:
 *
 *   1. `php artisan migrate` had nothing to create the tables with.
 *   2. 9999_12_31_235959_add_display_columns_to_spatie_tables.php silently
 *      skipped (its operations are guarded by Schema::hasTable) while still
 *      being recorded in the migrations table as completed.
 *   3. db:seed -> RolePermissionSeeder -> Permission::firstOrCreate() hit
 *      SQLSTATE[42P01] "relation permissions does not exist".
 *   4. The seeder chain aborted, AdminUserSeeder never ran, no admin account
 *      existed, and login was impossible.
 *
 * DESIGN
 * ------
 * - Committed in the repository: the schema no longer depends on a runtime
 *   publish step (init.sh no longer publishes anything; see init.sh step 4).
 * - Idempotent / state-aware: every table is created ONLY if missing, and
 *   existing tables are patched with any missing custom columns. This makes
 *   the migration safe on:
 *     a) a fresh database (creates all five tables complete),
 *     b) a database where the five tables are entirely missing (the bug
 *        scenario above) — creates them without touching any business data,
 *     c) a database where an older runtime-published stub already created the
 *        tables WITHOUT the application's custom columns — adds the missing
 *        columns so the seeders can write display_name / module / description.
 * - Custom columns are BAKED IN at creation time (not left to the 9999
 *   migration): permissions.display_name / permissions.module /
 *   permissions.description and roles.display_name / roles.description,
 *   matching the column types of the 9999 migration exactly.
 *   RolePermissionSeeder writes these columns during firstOrCreate, so a
 *   spatie table without them still breaks seeding even after creation.
 * - Never destructive in up(): no DROP of existing tables, no business data
 *   touched. down() drops the tables it manages in FK-safe order.
 */

return new class extends Migration
{
    public function up(): void
    {
        $teams = config('permission.teams');
        $tableNames = config('permission.table_names');
        $columnNames = config('permission.column_names');
        $pivotRole = $columnNames['role_pivot_key'] ?? 'role_id';
        $pivotPermission = $columnNames['permission_pivot_key'] ?? 'permission_id';

        throw_if(empty($tableNames), Exception::class, 'Error: config/permission.php not loaded. Run [php artisan config:clear] and try again.');

        //
        // 1. permissions — create if missing; patch missing custom columns.
        //

        if (! Schema::hasTable($tableNames['permissions'])) {
            Schema::create($tableNames['permissions'], static function (Blueprint $table) {
                $table->bigIncrements('id'); // permission id
                $table->string('name');
                $table->string('guard_name');
                $table->timestamps();

                // Application custom columns (kept in sync with
                // 9999_12_31_235959_add_display_columns_to_spatie_tables.php).
                $table->string('display_name')->nullable(); // UI label
                $table->string('module', 50)->nullable();   // grouping in the permission matrix
                $table->text('description')->nullable();    // role/permission info

                $table->unique(['name', 'guard_name']);
            });
        } else {
            $this->addColumnIfMissing($tableNames['permissions'], 'display_name', static fn (Blueprint $t) => $t->string('display_name')->nullable());
            $this->addColumnIfMissing($tableNames['permissions'], 'module', static fn (Blueprint $t) => $t->string('module', 50)->nullable());
            $this->addColumnIfMissing($tableNames['permissions'], 'description', static fn (Blueprint $t) => $t->text('description')->nullable());
        }

        //
        // 2. roles — create if missing; patch missing custom columns.
        //

        if (! Schema::hasTable($tableNames['roles'])) {
            Schema::create($tableNames['roles'], static function (Blueprint $table) use ($teams, $columnNames) {
                $table->bigIncrements('id'); // role id
                if ($teams || config('permission.testing')) {
                    $table->unsignedBigInteger($columnNames['team_foreign_key'])->nullable();
                    $table->index($columnNames['team_foreign_key'], 'roles_team_foreign_key_index');
                }
                $table->string('name');
                $table->string('guard_name');
                $table->timestamps();

                // Application custom columns (kept in sync with the 9999 migration).
                $table->string('display_name')->nullable(); // UI label
                $table->text('description')->nullable();    // role info

                if ($teams || config('permission.testing')) {
                    $table->unique([$columnNames['team_foreign_key'], 'name', 'guard_name']);
                } else {
                    $table->unique(['name', 'guard_name']);
                }
            });
        } else {
            $this->addColumnIfMissing($tableNames['roles'], 'display_name', static fn (Blueprint $t) => $t->string('display_name')->nullable());
            $this->addColumnIfMissing($tableNames['roles'], 'description', static fn (Blueprint $t) => $t->text('description')->nullable());
        }

        //
        // 3. model_has_permissions — create if missing.
        //

        if (! Schema::hasTable($tableNames['model_has_permissions'])) {
            Schema::create($tableNames['model_has_permissions'], static function (Blueprint $table) use ($tableNames, $columnNames, $pivotPermission, $teams) {
                $table->unsignedBigInteger($pivotPermission);

                $table->string('model_type');
                $table->unsignedBigInteger($columnNames['model_morph_key']);
                $table->index([$columnNames['model_morph_key'], 'model_type'], 'model_has_permissions_model_id_model_type_index');

                $table->foreign($pivotPermission)
                    ->references('id') // permission id
                    ->on($tableNames['permissions'])
                    ->onDelete('cascade');

                if ($teams) {
                    $table->unsignedBigInteger($columnNames['team_foreign_key']);
                    $table->index($columnNames['team_foreign_key'], 'model_has_permissions_team_foreign_key_index');

                    $table->primary([$columnNames['team_foreign_key'], $pivotPermission, $columnNames['model_morph_key'], 'model_type'],
                        'model_has_permissions_permission_model_type_primary');
                } else {
                    $table->primary([$pivotPermission, $columnNames['model_morph_key'], 'model_type'],
                        'model_has_permissions_permission_model_type_primary');
                }
            });
        }

        //
        // 4. model_has_roles — create if missing.
        //

        if (! Schema::hasTable($tableNames['model_has_roles'])) {
            Schema::create($tableNames['model_has_roles'], static function (Blueprint $table) use ($tableNames, $columnNames, $pivotRole, $teams) {
                $table->unsignedBigInteger($pivotRole);

                $table->string('model_type');
                $table->unsignedBigInteger($columnNames['model_morph_key']);
                $table->index([$columnNames['model_morph_key'], 'model_type'], 'model_has_roles_model_id_model_type_index');

                $table->foreign($pivotRole)
                    ->references('id') // role id
                    ->on($tableNames['roles'])
                    ->onDelete('cascade');

                if ($teams) {
                    $table->unsignedBigInteger($columnNames['team_foreign_key']);
                    $table->index($columnNames['team_foreign_key'], 'model_has_roles_team_foreign_key_index');

                    $table->primary([$columnNames['team_foreign_key'], $pivotRole, $columnNames['model_morph_key'], 'model_type'],
                        'model_has_roles_role_model_type_primary');
                } else {
                    $table->primary([$pivotRole, $columnNames['model_morph_key'], 'model_type'],
                        'model_has_roles_role_model_type_primary');
                }
            });
        }

        //
        // 5. role_has_permissions — create if missing.
        //

        if (! Schema::hasTable($tableNames['role_has_permissions'])) {
            Schema::create($tableNames['role_has_permissions'], static function (Blueprint $table) use ($tableNames, $pivotRole, $pivotPermission) {
                $table->unsignedBigInteger($pivotPermission);
                $table->unsignedBigInteger($pivotRole);

                $table->foreign($pivotPermission)
                    ->references('id') // permission id
                    ->on($tableNames['permissions'])
                    ->onDelete('cascade');

                $table->foreign($pivotRole)
                    ->references('id') // role id
                    ->on($tableNames['roles'])
                    ->onDelete('cascade');

                $table->primary([$pivotPermission, $pivotRole], 'role_has_permissions_permission_id_role_id_primary');
            });
        }

        //
        // Reset the Spatie permission cache so freshly created/patched tables
        // are picked up immediately. Wrapped defensively: in a repair scenario
        // the cache store may be unavailable, and that must not fail the
        // migration itself.
        //

        try {
            app('cache')
                ->store(config('permission.cache.store') != 'default' ? config('permission.cache.store') : null)
                ->forget(config('permission.cache.key'));
        } catch (Throwable $e) {
            // Cache store unavailable during repair — the seeders call
            // PermissionRegistrar::forgetCachedPermissions() as well, so this
            // is a best-effort reset only.
        }
    }

    /**
     * Add a column to an existing table only when it does not exist yet.
     * Guarded closure keeps the Schema::table call a no-op when nothing is
     * missing.
     *
     * @param  string  $table
     * @param  string  $column
     * @param  callable(Blueprint $table): void  $definition
     */
    protected function addColumnIfMissing(string $table, string $column, callable $definition): void
    {
        if (Schema::hasColumn($table, $column)) {
            return;
        }

        Schema::table($table, static function (Blueprint $blueprint) use ($definition, $column, $table) {
            // Re-check inside the closure: Schema::table would fail on an
            // empty blueprint if another migration added the column meanwhile.
            if (! Schema::hasColumn($table, $column)) {
                $definition($blueprint);
            }
        });
    }

    public function down(): void
    {
        $tableNames = config('permission.table_names');

        throw_if(empty($tableNames), Exception::class, 'Error: config/permission.php not found and defaults could not be merged. Please publish the package configuration before proceeding, or drop the tables manually.');

        Schema::dropIfExists($tableNames['role_has_permissions']);
        Schema::dropIfExists($tableNames['model_has_roles']);
        Schema::dropIfExists($tableNames['model_has_permissions']);
        Schema::dropIfExists($tableNames['roles']);
        Schema::dropIfExists($tableNames['permissions']);
    }
};
