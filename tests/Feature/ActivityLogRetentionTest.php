<?php

// torsade/tests/Feature/ActivityLogRetentionTest.php

namespace Tests\Feature;

use App\Support\ActivityLogRetention;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * ACTIVITY_LOG_RETENTION_DAYS, as config/activitylog.php reads it: 365 days
 * when it is missing or empty, a whole number from 180 to 1095, and no
 * period at all for anything else.
 */
class ActivityLogRetentionTest extends TestCase
{
    /**
     * The period the configuration holds for a value of the environment, or
     * for none.
     */
    private function configuredFor(?string $value): mixed
    {
        $name = ActivityLogRetention::VARIABLE;
        $saved = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name)];

        unset($_SERVER[$name], $_ENV[$name]);
        putenv($name);

        if ($value !== null) {
            $_SERVER[$name] = $_ENV[$name] = $value;
        }

        try {
            return (require config_path('activitylog.php'))['clean_after_days'];
        } finally {
            [$server, $env, $put] = $saved;
            unset($_SERVER[$name], $_ENV[$name]);

            if ($server !== null) {
                $_SERVER[$name] = $server;
            }

            if ($env !== null) {
                $_ENV[$name] = $env;
            }

            if ($put !== false) {
                putenv($name.'='.$put);
            }
        }
    }

    /**
     * @return array<string, array{0: string|null, 1: int|null}>
     */
    public static function values(): array
    {
        return [
            'missing' => [null, 365],
            'empty' => ['', 365],
            'one below the lowest' => ['179', null],
            'the lowest' => ['180', 180],
            'the default' => ['365', 365],
            'the highest' => ['1095', 1095],
            'one above the highest' => ['1096', null],
            'zero' => ['0', null],
            'negative' => ['-365', null],
            'signed' => ['+365', null],
            'a decimal' => ['365.5', null],
            'a whole number written as a decimal' => ['365.0', null],
            'an exponent' => ['3e2', null],
            'a word' => ['never', null],
            'with its unit' => ['365 days', null],
            'surrounded by spaces' => [' 365 ', null],
            'followed by a line' => ["365\n", null],
            'a leading zero' => ['0365', null],
            'a boolean' => ['true', null],
            'another boolean' => ['false', null],
            'the word null' => ['null', null],
            'the word null in brackets' => ['(null)', null],
            'the word empty' => ['empty', null],
            'far too large' => ['99999999999999999999', null],
        ];
    }

    #[DataProvider('values')]
    public function test_the_setting_gives_the_period_or_none(?string $value, ?int $days): void
    {
        $this->assertSame($days, $this->configuredFor($value));
    }

    /**
     * The scripts of the installation refuse a value that is not valid
     * before they change anything: they hold the same bounds.
     */
    public function test_the_scripts_of_the_installation_hold_the_same_bounds(): void
    {
        $library = (string) file_get_contents(base_path('deploy/lib/torsade.sh'));

        $this->assertStringContainsString('TORSADE_RETENTION_MIN_DAYS='.ActivityLogRetention::MIN_DAYS."\n", $library);
        $this->assertStringContainsString('TORSADE_RETENTION_MAX_DAYS='.ActivityLogRetention::MAX_DAYS."\n", $library);
    }

    public function test_a_period_that_is_not_valid_is_no_period(): void
    {
        config(['activitylog.clean_after_days' => 200]);
        $this->assertSame(200, ActivityLogRetention::days());

        config(['activitylog.clean_after_days' => null]);
        $this->assertNull(ActivityLogRetention::days());
    }
}
