<?php

// torsade/database/migrations/2026_12_19_100000_convert_timestamp_columns_to_datetime.php

use App\Support\DateColumnConversion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Every date becomes a DATETIME that holds the time in UTC, as the
     * application writes it. MariaDB converted the TIMESTAMP columns from
     * and to the time zone of the session, which was that of the machine:
     * it refused the dates of the hour skipped in spring, and a backup
     * restored on a machine of another time zone came back shifted.
     */
    public function up(): void
    {
        $this->conversion()->toDateTime();
    }

    /**
     * Reverse the migrations. No column was a DATETIME before: all of them
     * become TIMESTAMP again.
     */
    public function down(): void
    {
        $this->conversion()->toTimestamp();
    }

    /**
     * In the time zone the values were written in: the default one of the
     * server, which the connection of the application did not set until
     * this migration came.
     */
    private function conversion(): DateColumnConversion
    {
        $connection = DB::connection();

        return new DateColumnConversion($connection, (string) $connection->scalar('SELECT @@global.time_zone'));
    }
};
