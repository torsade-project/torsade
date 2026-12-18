<?php

// torsade/app/Support/ActivityLogRetention.php

namespace App\Support;

/**
 * How long the entries of the activity log are kept, in days. They hold
 * names and IP addresses, which are personal data: they are kept for a
 * year unless the organisation sets another period, between six months and
 * three years, through ACTIVITY_LOG_RETENTION_DAYS.
 */
final class ActivityLogRetention
{
    public const string VARIABLE = 'ACTIVITY_LOG_RETENTION_DAYS';

    public const int DEFAULT_DAYS = 365;

    public const int MIN_DAYS = 180;

    public const int MAX_DAYS = 1095;

    /**
     * The period in force, as config/activitylog.php holds it, or null when
     * the one that was set is not valid: nothing must then be deleted.
     */
    public static function days(): ?int
    {
        $days = config('activitylog.clean_after_days');

        return is_int($days) ? $days : null;
    }

    /**
     * The period a value of the environment stands for: the default one when
     * it is missing or empty, null when it is anything else than a whole
     * number within the bounds.
     */
    public static function parse(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return self::DEFAULT_DAYS;
        }

        // Digits only, and no more than the highest bound takes.
        if (! is_string($value) || preg_match('/\A[1-9][0-9]{0,3}\z/', $value) !== 1) {
            return null;
        }

        $days = (int) $value;

        return $days >= self::MIN_DAYS && $days <= self::MAX_DAYS ? $days : null;
    }
}
