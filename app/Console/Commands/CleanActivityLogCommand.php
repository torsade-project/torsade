<?php

// torsade/app/Console/Commands/CleanActivityLogCommand.php

namespace App\Console\Commands;

use App\Support\ActivityLogRetention;
use Illuminate\Console\Command;

/**
 * Takes the place of the command of the same name that the package of the
 * activity log registers, and refuses to run. That one deletes the entries
 * older than any number of days it is given, and leaves no trace of it in
 * the log: a wrong number would empty the log. The purge of Torsade is the
 * only one. AppServiceProvider puts this class in place of the other.
 */
class CleanActivityLogCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'activitylog:clean';

    /**
     * @var string
     */
    protected $description = 'Disabled: torsade:purge-activity is the only purge of the activity log';

    /**
     * Whatever arguments and options it is given, it gives the same answer.
     */
    protected function configure(): void
    {
        $this->ignoreValidationErrors();
    }

    public function handle(): int
    {
        $this->components->error(__('No entry was deleted: this command is disabled. Use :command, which applies the retention period set by :variable.', [
            'command' => 'torsade:purge-activity',
            'variable' => ActivityLogRetention::VARIABLE,
        ]));

        return self::FAILURE;
    }
}
