<?php

// torsade/tests/Feature/DateColumnsTest.php

namespace Tests\Feature;

use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The dates are in UTC in the database, whatever the time zone of the
 * machine: DATETIME columns, which MariaDB never converts, and a session in
 * UTC for the times MariaDB gives by itself.
 */
class DateColumnsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * MariaDB converts a TIMESTAMP from and to the time zone of the session.
     * A new migration uses dateTime(), datetimes() or softDeletesDatetime(),
     * never timestamp(), timestamps() nor softDeletes().
     */
    public function test_no_column_is_a_timestamp(): void
    {
        $columns = DB::table('information_schema.COLUMNS')
            ->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
            ->where('DATA_TYPE', 'timestamp')
            ->selectRaw("CONCAT(TABLE_NAME, '.', COLUMN_NAME) AS name")
            ->pluck('name')
            ->all();

        $this->assertSame([], $columns, 'A date is a DATETIME column: use dateTime(), datetimes() or softDeletesDatetime().');
    }

    public function test_the_session_is_in_utc(): void
    {
        $this->assertSame('+00:00', DB::scalar('SELECT @@session.time_zone'));

        $this->assertIsUtcNow(DB::scalar('SELECT NOW()'));
    }

    public function test_a_date_that_mariadb_gives_by_default_is_in_utc(): void
    {
        DB::table('failed_jobs')->insert(['uuid' => 'a', 'connection' => 'sync', 'queue' => 'default', 'payload' => '{}', 'exception' => '']);

        $this->assertIsUtcNow(DB::table('failed_jobs')->value('failed_at'));
    }

    /**
     * At 2:30 in UTC that day, the clocks of Paris have just gone from 2:00
     * to 3:00: there is no 2:30 there.
     */
    public function test_the_hour_that_summer_time_skips_is_written_like_any_other(): void
    {
        $this->travelTo(Carbon::parse('2027-03-28 02:30:00', 'UTC'));

        // Even in the session of a client that does not set its time zone,
        // on a machine set to the time of Paris.
        DB::statement('SET time_zone = @@global.time_zone');

        $site = Site::factory()->create();

        $this->assertSame('2027-03-28 02:30:00', DB::table('sites')->where('id', $site->id)->value('created_at'));
        $this->assertTrue(now()->equalTo($site->fresh()?->created_at));
    }

    private function assertIsUtcNow(mixed $date): void
    {
        $this->assertIsString($date);
        $this->assertEqualsWithDelta(time(), Carbon::parse($date, 'UTC')->getTimestamp(), 60, $date);
    }
}
