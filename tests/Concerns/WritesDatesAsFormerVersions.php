<?php

// torsade/tests/Concerns/WritesDatesAsFormerVersions.php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * For the tests that upgrade an installation of a former version. Until
 * version 0.22.0, the dates were TIMESTAMP columns, written and read in the
 * time zone of the server, which the connection of the application left as
 * it was. Its upgrade converts them in that time zone.
 */
trait WritesDatesAsFormerVersions
{
    private function useTheTimeZoneOfTheServer(): void
    {
        DB::statement('SET time_zone = @@global.time_zone');
    }
}
