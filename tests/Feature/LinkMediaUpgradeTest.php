<?php

// torsade/tests/Feature/LinkMediaUpgradeTest.php

namespace Tests\Feature;

use App\Enums\ActivityEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * An installation that wrote a DAC and an AOC alike, as a direct-attach
 * cable, is upgraded: its direct-attach links are DACs, the other links and
 * what the activity log tells of the time before are left as they are.
 *
 * These tests change the schema, which no transaction can undo: each one
 * rebuilds the database before and after itself.
 */
class LinkMediaUpgradeTest extends TestCase
{
    private const string MIGRATION = '2026_12_19_200000_detail_the_media_of_links';

    /**
     * The links of the former version, by their description.
     *
     * @var array<string, string|null>
     */
    private const array FORMER = ['DAC du cœur' => 'direct_attach', 'Cordon' => 'copper', 'Rocade' => 'fiber_multimode', 'Inconnu' => null];

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate:fresh')->assertSuccessful();

        $this->rollBackToTheFormerVersion();
    }

    protected function tearDown(): void
    {
        // The other tests expect the current schema, and an empty database.
        $this->artisan('migrate:fresh')->assertSuccessful();

        parent::tearDown();
    }

    private function rollBackToTheFormerVersion(): void
    {
        while (DB::table('migrations')->where('migration', self::MIGRATION)->exists()) {
            $this->artisan('migrate:rollback', ['--step' => 1])->assertSuccessful();
        }
    }

    /**
     * @return array<string, string|null>
     */
    private function media(): array
    {
        return DB::table('links')->orderBy('id')->pluck('medium', 'description')->all();
    }

    public function test_a_direct_attach_link_becomes_a_dac_and_the_log_of_the_time_still_reads_as_it_did(): void
    {
        $stamps = ['created_at' => '2026-11-02 09:00:00', 'updated_at' => '2026-11-03 10:00:00'];

        foreach (self::FORMER as $description => $medium) {
            DB::table('links')->insert(['medium' => $medium, 'description' => $description, 'status' => 'active', ...$stamps]);
        }

        $changes = json_encode(['attributes' => ['medium' => 'direct_attach', 'status' => 'active']], JSON_THROW_ON_ERROR);

        DB::table('activity_log')->insert([
            'description' => 'link.created', 'event' => ActivityEvent::LinkCreated->value, 'attribute_changes' => $changes,
            'properties' => json_encode(['label' => 'a ↔ b'], JSON_THROW_ON_ERROR), ...$stamps,
        ]);

        $this->artisan('migrate')->assertSuccessful();

        $this->assertSame([...self::FORMER, 'DAC du cœur' => 'dac'], $this->media());
        $this->assertSame([null], DB::table('links')->distinct()->pluck('grade')->all());
        // The dates of the links are theirs: nobody changed them.
        $this->assertSame(['2026-11-03 10:00:00'], DB::table('links')->distinct()->pluck('updated_at')->all());

        // The entry is not rewritten, and is shown as it always was.
        $this->assertJsonStringEqualsJsonString($changes, (string) DB::table('activity_log')->value('attribute_changes'));

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('activity-log.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('entries.data.0.changes.0', ['field' => 'Support', 'old' => null, 'new' => 'Câble direct']));
    }

    public function test_going_back_gives_the_former_version_only_the_media_it_knows(): void
    {
        $this->artisan('migrate')->assertSuccessful();

        foreach ([['dac', null], ['aoc', null], ['copper', 'cat6a'], ['fiber_singlemode', 'os2']] as [$medium, $grade]) {
            DB::table('links')->insert(['medium' => $medium, 'grade' => $grade, 'description' => $medium, 'status' => 'active']);
        }

        $this->rollBackToTheFormerVersion();

        $this->assertFalse(Schema::hasColumn('links', 'grade'));
        $this->assertSame(['dac' => 'direct_attach', 'aoc' => 'direct_attach', 'copper' => 'copper', 'fiber_singlemode' => 'fiber_singlemode'], $this->media());
    }
}
