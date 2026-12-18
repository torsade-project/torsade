<?php

// torsade/app/Console/Commands/PurgeActivityCommand.php

namespace App\Console\Commands;

use App\Services\AuditLogger;
use App\Support\ActivityLogRetention;
use App\Support\Actor;
use Illuminate\Console\Command;

/**
 * Deletes the entries of the activity log older than the retention period,
 * authentication included. A period that is not valid deletes nothing and
 * fails: an entry deleted too early cannot be brought back. A daily timer
 * of the system, installed with the application, runs it.
 */
class PurgeActivityCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'torsade:purge-activity';

    /**
     * @var string
     */
    protected $description = 'Delete the entries of the activity log older than the retention period';

    public function handle(AuditLogger $audit): int
    {
        $days = ActivityLogRetention::days();

        if ($days === null) {
            $this->components->error(__('No entry was deleted: :variable must be a whole number of days from :min to :max, or be left empty for :default.', [
                'variable' => ActivityLogRetention::VARIABLE,
                'min' => ActivityLogRetention::MIN_DAYS,
                'max' => ActivityLogRetention::MAX_DAYS,
                'default' => ActivityLogRetention::DEFAULT_DAYS,
            ]));

            return self::FAILURE;
        }

        $deleted = $audit->purge($days, Actor::console());

        $this->components->info(trans_choice(
            ':count entry older than :days days deleted from the activity log.|:count entries older than :days days deleted from the activity log.',
            $deleted,
            ['days' => $days],
        ));

        return self::SUCCESS;
    }
}
