<?php
/**
 * ICTHospital - upgrading an existing install, not only installing a new one.
 *
 * Every other test starts from an empty database, where every date parses and no
 * id is orphaned because there is no data at all. That proves a fresh install and
 * says nothing about an install that already holds years of CodeIgniter-era rows.
 *
 * This builds the legacy schema with the migrations that predate the
 * modernisation, puts in the kind of rows the old application wrote (a blank date,
 * a date nobody can read, an appointment for a patient who was deleted), then runs
 * the rest of the migrations. The result has to match a fresh install, except for
 * exactly the columns the moderniser reported it skipped and why. Two hospitals on
 * the same release should never end up with different schemas silently.
 *
 * It alters column types, so it needs MySQL or MariaDB, and it wipes the database,
 * so it only runs against one whose name ends in _test. CI runs it in its own job:
 *
 *   php artisan test --testsuite=Upgrade
 *
 * Copyright (c) ICT Innovations <https://www.ictinnovations.com>
 * Part of ICTHospital <https://www.icthospital.com>
 * Licensed under the GNU General Public License v3.0.
 */

namespace Tests\Upgrade;

use App\Services\SchemaModerniser;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LegacyUpgradeTest extends TestCase
{
    protected $seedPermissions = false;

    /** The first migration that changes the legacy schema. Everything before it builds it. */
    private const FIRST_MODERN = '2026_09_09_120000_modernise_hospital_schema.php';

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('needs MySQL or MariaDB: the upgrade alters column types');
        }

        if (! str_ends_with(DB::connection()->getDatabaseName(), '_test')) {
            $this->markTestSkipped('wipes the database, so it only runs on one whose name ends in _test');
        }
    }

    public function test_an_upgraded_install_matches_a_fresh_one_except_what_it_reports(): void
    {
        $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
        $fresh = $this->schema();

        $this->artisan('db:wipe', ['--force' => true])->assertExitCode(0);
        $this->artisan('migrate', ['--path' => $this->legacyMigrations(), '--realpath' => true, '--force' => true])
            ->assertExitCode(0);

        $this->legacyRows();
        $report = (new SchemaModerniser())->run(false);

        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
        $upgraded = $this->schema();

        $skipped = collect($report)->where('status', 'skip')->pluck('target')->sort()->values()->all();

        $differs = collect(array_keys($fresh + $upgraded))
            ->filter(fn ($key) => ($fresh[$key] ?? null) !== ($upgraded[$key] ?? null))
            ->sort()->values()->all();

        // The bad rows are reported, and they are the only reason the schemas differ.
        $this->assertSame(['appointment.date', 'appointment.patient'], $skipped);
        $this->assertSame($skipped, $differs);

        // What could be converted was, and the data in it survived.
        $this->assertNull(DB::table('patient')->where('id', 1)->value('birthdate'), 'a blank date becomes NULL');
        $this->assertSame('1980-03-15', (string) DB::table('patient')->where('id', 2)->value('birthdate'));
        $this->assertSame('unknown', DB::table('appointment')->where('id', 1)->value('date'), 'an unreadable date is kept, not guessed');

        // Patient numbers carry on after the highest one the old system issued.
        $this->assertSame(41, (int) DB::table('id_counter')->where('name', 'patient')->value('value'));
    }

    /** Full paths of the migrations that create the legacy schema. */
    private function legacyMigrations()
    {
        $files = glob(database_path('migrations/*.php'));
        sort($files);

        return array_values(array_filter($files, fn ($f) => strcmp(basename($f), self::FIRST_MODERN) < 0));
    }

    /** Rows the way the CodeIgniter application wrote them: strings, blanks for unknowns. */
    private function legacyRows()
    {
        $this->insert('doctor', ['id' => 1, 'name' => 'Dr Legacy']);
        $this->insert('patient', ['id' => 1, 'name' => 'No Birthdate', 'patient_id' => '000040', 'birthdate' => '']);
        $this->insert('patient', ['id' => 2, 'name' => 'Has Birthdate', 'patient_id' => '000041', 'birthdate' => '1980-03-15']);

        // Booked for a patient deleted long ago, on a date typed as free text.
        $this->insert('appointment', ['id' => 1, 'patient' => '999', 'doctor' => '1', 'date' => 'unknown']);
        $this->insert('appointment', ['id' => 2, 'patient' => '2', 'doctor' => '1', 'date' => '2019-05-02']);
    }

    /** Inserts a row, filling every other NOT NULL column with the empty string the old code used. */
    private function insert($table, array $values)
    {
        $columns = DB::select(
            'select column_name as c from information_schema.columns
              where table_schema = database() and table_name = ?
                and is_nullable = "NO" and column_default is null and extra not like "%auto_increment%"',
            [$table]
        );

        foreach ($columns as $column) {
            $values += [$column->c => ''];
        }

        DB::table($table)->insert($values);
    }

    /** Every column's type and nullability, and every foreign key, keyed by table.column. */
    private function schema()
    {
        $out = [];

        foreach (DB::select(
            'select table_name as t, column_name as c, column_type as type, is_nullable as n
               from information_schema.columns where table_schema = database()'
        ) as $r) {
            $out[$r->t . '.' . $r->c] = $r->type . ($r->n === 'YES' ? ' null' : ' not null');
        }

        foreach (DB::select(
            'select table_name as t, column_name as c, referenced_table_name as p
               from information_schema.key_column_usage
              where table_schema = database() and referenced_table_name is not null'
        ) as $r) {
            $out[$r->t . '.' . $r->c] .= ' -> ' . $r->p;
        }

        unset($out['migrations.id'], $out['migrations.migration'], $out['migrations.batch']);

        return $out;
    }
}
