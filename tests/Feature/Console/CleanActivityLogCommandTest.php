<?php

// torsade/tests/Feature/Console/CleanActivityLogCommandTest.php

namespace Tests\Feature\Console;

use App\Console\Commands\CleanActivityLogCommand;
use App\Enums\ActivityEvent;
use App\Models\Activity;
use App\Services\AuditLogger;
use App\Support\Actor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Commands\CleanActivitylogCommand as CommandOfThePackage;
use Tests\TestCase;

/**
 * activitylog:clean, the command of the package of the activity log, is
 * disabled: whatever it is given, it deletes nothing and points to the purge
 * of Torsade.
 */
class CleanActivityLogCommandTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Every combination of the argument and the options of the command of
     * the package.
     *
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function inputs(): array
    {
        $inputs = [];

        foreach ([[], ['log' => 'default']] as $log) {
            foreach ([[], ['--days' => '1'], ['--days' => '365']] as $days) {
                foreach ([[], ['--force' => true]] as $force) {
                    $input = [...$log, ...$days, ...$force];
                    $inputs[$input === [] ? 'nothing' : http_build_query($input)] = [$input];
                }
            }
        }

        return $inputs;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    #[DataProvider('inputs')]
    public function test_it_refuses_and_deletes_nothing(array $input): void
    {
        $this->travelTo(now()->subDays(2000));
        app(AuditLogger::class)->record(ActivityEvent::SiteUpdated, Actor::console());
        $this->travelBack();

        $code = Artisan::call('activitylog:clean', $input);
        $output = Artisan::output();

        $this->assertSame(1, $code, $output);
        $this->assertRefuses($output);
        $this->assertSame(['site.updated'], Activity::query()->pluck('event')->all());
    }

    public function test_the_command_of_torsade_takes_the_place_of_the_one_of_the_package(): void
    {
        $this->assertInstanceOf(CleanActivityLogCommand::class, Artisan::all()['activitylog:clean']);

        // Including for what would ask for the class of the package.
        $this->assertInstanceOf(CleanActivityLogCommand::class, app(CommandOfThePackage::class));
    }

    /**
     * In a process of its own, as an administrator runs it.
     */
    public function test_the_console_lists_it_once_as_disabled_and_runs_it(): void
    {
        $artisan = fn (string ...$arguments) => Process::path(base_path())
            ->env(['DB_DATABASE' => self::DATABASE])
            ->run([PHP_BINARY, 'artisan', '--no-ansi', ...$arguments]);

        $list = $artisan('list', '--raw');

        $this->assertTrue($list->successful(), $list->errorOutput());
        $this->assertSame(1, preg_match_all('/^activitylog:clean\s+(.+)$/m', $list->output(), $matches));
        $this->assertSame('Disabled: torsade:purge-activity is the only purge of the activity log', trim($matches[1][0]));

        $run = $artisan('activitylog:clean', 'default', '--days=1', '--force');

        $this->assertSame(1, $run->exitCode(), $run->output());
        $this->assertRefuses($run->output());
    }

    private function assertRefuses(string $output): void
    {
        // The console cuts the message at the width of the terminal.
        $message = (string) preg_replace('/\s+/u', ' ', $output);

        $this->assertStringContainsString("Aucune entrée n'a été supprimée : cette commande est désactivée.", $message);
        $this->assertStringContainsString('torsade:purge-activity', $message);
        $this->assertStringContainsString('ACTIVITY_LOG_RETENTION_DAYS', $message);
    }
}
