<?php

// torsade/config/activitylog.php

use App\Models\Activity;
use App\Support\ActivityLogRetention;
use Illuminate\Support\Env;
use Spatie\Activitylog\Actions\CleanActivityLogAction;
use Spatie\Activitylog\Actions\LogActivityAction;

return [

    /*
    | The activity log is part of the product: it cannot be switched
    | off through the environment.
    */
    'enabled' => true,

    /*
    | Days the entries are kept: 365 when the variable is missing or empty,
    | null when it is not a whole number from 180 to 1095. A daily timer
    | runs "torsade:purge-activity", which then deletes nothing and fails.
    | The command of the package, "activitylog:clean", is disabled: its
    | --days option ignores these bounds, and it deletes entries without
    | writing that it did. The value is read as it is written: env() would
    | turn the word "null" into no value, thus into 365 days, for someone who
    | means that nothing is to be deleted.
    */
    'clean_after_days' => ActivityLogRetention::parse(Env::getRepository()->get(ActivityLogRetention::VARIABLE)),

    'default_log_name' => 'default',

    'default_auth_driver' => null,

    'include_soft_deleted_subjects' => false,

    /*
    | Torsade's own model: nothing mass assignable, entries are read-only.
    */
    'activity_model' => Activity::class,

    'default_except_attributes' => [],

    /*
    | Entries are written immediately, never buffered: an entry must exist
    | even if the request fails afterwards.
    */
    'buffer' => [
        'enabled' => false,
    ],

    'actions' => [
        'log_activity' => LogActivityAction::class,
        // Run by "torsade:purge-activity" only.
        'clean_log' => CleanActivityLogAction::class,
    ],

];
