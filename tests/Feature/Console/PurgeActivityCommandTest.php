<?php

// torsade/tests/Feature/Console/PurgeActivityCommandTest.php

namespace Tests\Feature\Console;

use App\Enums\ActivityEvent;
use App\Models\Activity;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Actor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use LogicException;
use RuntimeException;
use Tests\TestCase;

/**
 * torsade:purge-activity deletes the entries of the activity log older than
 * the retention period, and nothing when that period is not valid.
 */
class PurgeActivityCommandTest extends TestCase
{
    use RefreshDatabase;

    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();

        config(['activitylog.clean_after_days' => 365]);

        $this->now = Carbon::parse('2026-07-01 01:45:00', 'UTC');
        $this->travelTo($this->now);
    }

    /**
     * An entry written at a given moment.
     */
    private function entryAt(Carbon $at, ActivityEvent $event = ActivityEvent::SiteUpdated): int
    {
        $this->travelTo($at);
        app(AuditLogger::class)->record($event, Actor::console());
        $this->travelTo($this->now);

        return (int) Activity::query()->max('id');
    }

    /**
     * @return list<int>
     */
    private function entriesOtherThanPurges(): array
    {
        return array_values(Activity::query()
            ->where('event', '!=', ActivityEvent::ActivityLogPurged->value)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all());
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function purge(): array
    {
        $code = Artisan::call('torsade:purge-activity');

        return [$code, Artisan::output()];
    }

    public function test_entries_older_than_the_period_go_and_one_exactly_that_old_stays(): void
    {
        $limit = $this->now->copy()->subDays(365);

        $this->entryAt($limit->copy()->subYear());
        $this->entryAt($limit->copy()->subSecond());
        $exactly = $this->entryAt($limit);
        $recent = $this->entryAt($limit->copy()->addSecond());

        [$code, $output] = $this->purge();

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('2 entrées de plus de 365 jours supprimées du journal.', $output);
        $this->assertSame([$exactly, $recent], $this->entriesOtherThanPurges());
    }

    public function test_the_period_set_is_the_one_applied(): void
    {
        config(['activitylog.clean_after_days' => 180]);

        $this->entryAt($this->now->copy()->subDays(181));
        $kept = $this->entryAt($this->now->copy()->subDays(179));

        [$code, $output] = $this->purge();

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('1 entrée de plus de 180 jours supprimée du journal.', $output);
        $this->assertSame([$kept], $this->entriesOtherThanPurges());
    }

    public function test_the_entries_of_authentication_go_like_the_others(): void
    {
        $user = User::factory()->create();

        $this->travelTo($this->now->copy()->subDays(400));
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'wrong-password']);
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
        $this->post(route('logout'));
        $this->travelTo($this->now);

        $this->assertEqualsCanonicalizing(
            [ActivityEvent::LoginFailed->value, ActivityEvent::LoginSucceeded->value, ActivityEvent::LoggedOut->value],
            Activity::query()->pluck('event')->all(),
        );

        $this->purge();

        $this->assertSame([], $this->entriesOtherThanPurges());
    }

    public function test_a_purge_that_deletes_entries_writes_one_without_author_nor_address(): void
    {
        foreach ([366, 367, 400] as $days) {
            $this->entryAt($this->now->copy()->subDays($days));
        }

        $this->purge();

        $entry = Activity::query()->sole();

        $this->assertSame('activity_log.purged', $entry->event);
        $this->assertNull($entry->causer_id);
        $this->assertNull($entry->subject_id);
        $this->assertNull($entry->getProperty('ip'));
        $this->assertSame('console', $entry->getProperty('source'));
        $this->assertSame(3, $entry->getProperty('deleted_count'));
        $this->assertSame(365, $entry->getProperty('retention_days'));
        $this->assertTrue($this->now->equalTo($entry->created_at));
    }

    public function test_a_purge_that_deletes_nothing_writes_nothing(): void
    {
        $kept = $this->entryAt($this->now->copy()->subDays(364));

        [$code, $output] = $this->purge();

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('0 entrée de plus de 365 jours supprimée du journal.', $output);
        $this->assertSame([$kept], Activity::query()->pluck('id')->all());
    }

    public function test_the_deletion_and_its_entry_happen_together_or_not_at_all(): void
    {
        $old = $this->entryAt($this->now->copy()->subDays(400));

        Activity::creating(function (): never {
            throw new RuntimeException('The entry cannot be written.');
        });

        try {
            app(AuditLogger::class)->purge(365, Actor::console());

            $this->fail('The purge went on without its entry.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The entry cannot be written.', $exception->getMessage());
        }

        $this->assertSame([$old], Activity::query()->pluck('id')->all());
    }

    public function test_a_period_that_is_not_valid_deletes_nothing_and_fails(): void
    {
        config(['activitylog.clean_after_days' => null]);

        $old = $this->entryAt($this->now->copy()->subDays(2000));

        [$code, $output] = $this->purge();

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString("Aucune entrée n'a été supprimée : ACTIVITY_LOG_RETENTION_DAYS", $output);
        $this->assertMatchesRegularExpression('/de 180 à\s+1095/u', $output);
        $this->assertSame([$old], Activity::query()->pluck('id')->all());
    }

    public function test_the_command_of_the_package_follows_the_same_period(): void
    {
        config(['activitylog.clean_after_days' => 400]);

        $this->entryAt($this->now->copy()->subDays(401));
        $kept = $this->entryAt($this->now->copy()->subDays(399));

        $this->assertSame(0, Artisan::call('activitylog:clean', ['--force' => true]));
        $this->assertSame([$kept], Activity::query()->pluck('id')->all());
    }

    public function test_the_command_of_the_package_refuses_to_run_without_a_valid_period(): void
    {
        config(['activitylog.clean_after_days' => null]);

        $old = $this->entryAt($this->now->copy()->subDays(2000));

        $this->assertSame(1, Artisan::call('activitylog:clean', ['--force' => true]));
        $this->assertSame([$old], Activity::query()->pluck('id')->all());
    }

    public function test_an_entry_on_its_own_still_cannot_be_deleted_however_old(): void
    {
        $old = $this->entryAt($this->now->copy()->subDays(2000));

        try {
            Activity::query()->findOrFail($old)->delete();

            $this->fail('An entry was deleted.');
        } catch (LogicException) {
            $this->assertSame([$old], Activity::query()->pluck('id')->all());
        }
    }
}
