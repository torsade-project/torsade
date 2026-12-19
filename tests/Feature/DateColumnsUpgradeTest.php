<?php

// torsade/tests/Feature/DateColumnsUpgradeTest.php

namespace Tests\Feature;

use App\Support\DateColumnConversion;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PDOException;
use Tests\TestCase;

/**
 * An installation of version 0.21.1 is upgraded: its dates, TIMESTAMP
 * columns until then, become DATETIME ones. Each date still reads as the
 * application wrote it, whatever the time zone of the server, and nothing
 * else of the schema changes.
 *
 * These tests change the schema, which no transaction can undo: each one
 * rebuilds the database before and after itself.
 */
class DateColumnsUpgradeTest extends TestCase
{
    /**
     * Everything from this migration on is rolled back to get the schema of
     * version 0.21.1.
     */
    private const string MIGRATION = '2026_12_19_100000_convert_timestamp_columns_to_datetime';

    /**
     * The dates of three sites: in winter, in summer, and none.
     *
     * @var list<array{created_at: string|null, updated_at: string|null}>
     */
    private const array DATES = [
        ['created_at' => '2026-01-15 12:00:00', 'updated_at' => '2026-07-15 12:00:00'],
        ['created_at' => '2025-12-31 23:30:00', 'updated_at' => null],
        ['created_at' => null, 'updated_at' => '2026-06-30 22:45:10'],
    ];

    private const string LAST_LOGIN = '2026-08-01 06:00:00';

    private const string FAILURE = '2026-02-01 00:15:00';

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate:fresh')->assertSuccessful();

        $this->rollBackToTheFormerVersion();
    }

    protected function tearDown(): void
    {
        // The other tests expect the current schema, and an empty database.
        $this->artisan('migrate:fresh')->assertSuccessful();

        parent::tearDown();
    }

    private function rollBackToTheFormerVersion(): void
    {
        while (DB::table('migrations')->where('migration', self::MIGRATION)->exists()) {
            $this->artisan('migrate:rollback', ['--step' => 1])->assertSuccessful();
        }
    }

    private function useTimeZone(string $timeZone): void
    {
        DB::statement('SET time_zone = ?', [$timeZone]);
    }

    private function timeZone(): string
    {
        return (string) DB::scalar('SELECT @@session.time_zone');
    }

    private function timeZoneOfTheServer(): string
    {
        return (string) DB::scalar('SELECT @@global.time_zone');
    }

    /**
     * Write the dates as version 0.21.1 did, on a server of this time zone.
     */
    private function writeDatesIn(string $timeZone): void
    {
        $former = $this->timeZone();
        $this->useTimeZone($timeZone);

        foreach (self::DATES as $index => $dates) {
            DB::table('sites')->insert(['name' => 'Site '.($index + 1), ...$dates]);
        }

        DB::table('users')->insert(['name' => 'Camille Martin', 'email' => 'camille.martin@example.test', 'password' => '-', 'last_login_at' => self::LAST_LOGIN]);
        DB::table('activity_log')->insert(['description' => 'console.command', ...self::DATES[0]]);
        DB::table('failed_jobs')->insert(['uuid' => 'a', 'connection' => 'sync', 'queue' => 'default', 'payload' => '{}', 'exception' => '', 'failed_at' => self::FAILURE]);

        $this->useTimeZone($former);
    }

    private function assertDatesAreThoseWritten(): void
    {
        $this->assertSame(self::DATES, DB::table('sites')->orderBy('id')->get(['created_at', 'updated_at'])->map(fn (object $row): array => (array) $row)->all());
        $this->assertSame(
            ['last_login_at' => self::LAST_LOGIN, 'two_factor_confirmed_at' => null, 'created_at' => null, 'updated_at' => null],
            (array) DB::table('users')->first(['last_login_at', 'two_factor_confirmed_at', 'created_at', 'updated_at']),
        );
        $this->assertSame(self::DATES[0], (array) DB::table('activity_log')->first(['created_at', 'updated_at']));
        $this->assertSame(self::FAILURE, DB::table('failed_jobs')->value('failed_at'));
    }

    /**
     * The tables that hold at least one column of a type.
     *
     * @return list<string>
     */
    private function tablesWith(string $type): array
    {
        return array_values(DB::table('information_schema.COLUMNS')
            ->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
            ->where('DATA_TYPE', $type)
            ->distinct()
            ->orderBy('TABLE_NAME')
            ->pluck('TABLE_NAME')
            ->map(fn (mixed $table): string => (string) $table)
            ->all());
    }

    /**
     * Every table as MariaDB defines it: its columns in their order, their
     * defaults, its indexes, its keys and its checks.
     *
     * @return array<string, string>
     */
    private function definitions(): array
    {
        $definitions = [];

        foreach (Schema::getTableListing(DB::connection()->getDatabaseName(), schemaQualified: false) as $table) {
            $definitions[$table] = ((array) DB::selectOne('SHOW CREATE TABLE '.DB::getQueryGrammar()->wrapTable($table)))['Create Table'];
        }

        return $definitions;
    }

    /**
     * Two tables bound by a key on a TIMESTAMP column, which MariaDB refuses
     * to change: the conversion stops there, halfway through the tables.
     */
    private function putATableThatCannotBeConverted(): void
    {
        Schema::create('obstacles', function (Blueprint $table): void {
            $table->timestamp('at')->primary();
        });
        Schema::create('obstacle_children', function (Blueprint $table): void {
            $table->timestamp('at')->primary();
            $table->foreign('at')->references('at')->on('obstacles');
        });
    }

    public function test_the_former_schema_is_the_one_of_version_0_21_1(): void
    {
        $this->assertSame([], $this->tablesWith('datetime'));
        $this->assertCount(30, $this->tablesWith('timestamp'));
    }

    public function test_each_date_reads_as_it_was_written_in_the_time_zone_given(): void
    {
        $this->writeDatesIn('+01:00');

        // An hour apart from what MariaDB holds: in another time zone, the
        // conversion would shift every date.
        $this->assertSame('2026-01-15 11:00:00', DB::table('sites')->orderBy('id')->value('created_at'));

        $conversion = new DateColumnConversion(DB::connection(), '+01:00');
        $conversion->toDateTime();

        $this->assertSame([], $this->tablesWith('timestamp'));
        $this->assertDatesAreThoseWritten();
        $this->assertSame('+00:00', $this->timeZone());

        // And back, in the same time zone.
        $conversion->toTimestamp();

        $this->assertSame([], $this->tablesWith('datetime'));
        $this->assertSame('2026-01-15 11:00:00', DB::table('sites')->orderBy('id')->value('created_at'));

        $this->useTimeZone('+01:00');
        $this->assertDatesAreThoseWritten();
    }

    public function test_the_migration_converts_in_the_time_zone_of_the_server_and_goes_back(): void
    {
        $former = $this->definitions();

        $this->writeDatesIn($this->timeZoneOfTheServer());

        // A session in a time zone of its own, found again afterwards.
        $this->useTimeZone('-03:00');
        $this->artisan('migrate')->assertSuccessful();

        $this->assertSame('-03:00', $this->timeZone());
        $this->assertSame([], $this->tablesWith('timestamp'));
        $this->assertDatesAreThoseWritten();

        $this->rollBackToTheFormerVersion();

        $this->assertSame('-03:00', $this->timeZone());
        $this->assertSame(array_keys($former), array_keys($this->definitions()));

        $this->useTimeZone($this->timeZoneOfTheServer());
        $this->assertDatesAreThoseWritten();
    }

    public function test_a_simulation_changes_nothing(): void
    {
        $former = $this->definitions();

        $this->artisan('migrate', ['--pretend' => true])->assertSuccessful();

        $this->assertSame($former, $this->definitions());

        $this->artisan('migrate')->assertSuccessful();

        $converted = $this->definitions();

        // The conversion among them, with any later migration.
        $steps = DB::table('migrations')->where('migration', '>=', self::MIGRATION)->count();
        $this->artisan('migrate:rollback', ['--pretend' => true, '--step' => $steps])->assertSuccessful();

        $this->assertSame($converted, $this->definitions());
        $this->assertNotSame($former, $converted);
    }

    public function test_only_the_type_of_the_dates_changes(): void
    {
        Schema::create('precise_dates', function (Blueprint $table): void {
            $table->timestamp('at', 3)->useCurrent();
            $table->timestamp('later', 6)->nullable()->index();
        });

        $former = $this->definitions();

        $conversion = new DateColumnConversion(DB::connection(), '+01:00');
        $conversion->toDateTime();

        $this->assertSame(
            preg_replace(
                ['/ timestamp(\(\d\))? NULL DEFAULT NULL/', '/ timestamp(\(\d\))? NOT NULL DEFAULT current_timestamp/'],
                [' datetime$1 DEFAULT NULL', ' datetime$1 NOT NULL DEFAULT current_timestamp'],
                $former,
            ),
            $this->definitions(),
        );
        $this->assertStringContainsString('`at` datetime(3) NOT NULL DEFAULT current_timestamp(3)', $this->definitions()['precise_dates']);

        $conversion->toTimestamp();

        $this->assertSame($former, $this->definitions());
    }

    public function test_after_an_interruption_the_migration_goes_on_where_it_stopped(): void
    {
        $this->writeDatesIn($this->timeZoneOfTheServer());
        $this->putATableThatCannotBeConverted();
        $this->useTimeZone('-03:00');

        try {
            $this->artisan('migrate');

            $this->fail('The table was converted.');
        } catch (PDOException $exception) {
            $this->assertStringContainsString('foreign key', strtolower($exception->getMessage()));
        }

        // Part of the tables only, and the migration still to run.
        $this->assertContains('activity_log', $this->tablesWith('datetime'));
        $this->assertContains('sites', $this->tablesWith('timestamp'));
        $this->assertFalse(DB::table('migrations')->where('migration', self::MIGRATION)->exists());
        $this->assertSame('-03:00', $this->timeZone());

        Schema::drop('obstacle_children');
        Schema::drop('obstacles');

        // Even a table of which only one date was converted.
        $this->useTimeZone($this->timeZoneOfTheServer());
        DB::statement('ALTER TABLE sites MODIFY created_at DATETIME NULL');
        $this->useTimeZone('-03:00');

        $this->artisan('migrate')->assertSuccessful();

        $this->assertSame([], $this->tablesWith('timestamp'));
        $this->assertDatesAreThoseWritten();
    }

    /**
     * Laravel opens a new session when the connection is lost, in the time
     * zone of the configuration: a statement run again there would shift the
     * dates. The conversion stops instead.
     */
    public function test_a_connection_lost_stops_the_conversion_and_shifts_no_date(): void
    {
        $this->writeDatesIn('+01:00');

        config(['database.connections.other' => config('database.connections.mariadb')]);

        $cut = false;

        DB::listen(function (QueryExecuted $query) use (&$cut): void {
            if (! $cut && $query->bindings === ['+01:00']) {
                $cut = true;
                DB::connection('other')->statement('KILL CONNECTION '.(int) DB::scalar('SELECT CONNECTION_ID()'));
            }
        });

        $conversion = new DateColumnConversion(DB::connection(), '+01:00');

        try {
            $conversion->toDateTime();

            $this->fail('The conversion went on.');
        } catch (PDOException) {
            $this->assertTrue($cut);
        }

        $this->assertSame([], $this->tablesWith('datetime'));
        $this->assertSame('+00:00', $this->timeZone());

        $conversion->toDateTime();

        $this->assertDatesAreThoseWritten();
    }

    public function test_a_column_whose_definition_would_be_lost_is_refused_before_any_change(): void
    {
        DB::statement('CREATE TABLE zones (at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)');
        $former = $this->definitions();

        try {
            (new DateColumnConversion(DB::connection(), '+01:00'))->toDateTime();

            $this->fail('The column was converted.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('zones.at', $exception->getMessage());
        }

        $this->assertSame($former, $this->definitions());
    }
}
