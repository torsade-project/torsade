<?php

// torsade/tests/Feature/Network/FaceplateArrangementTest.php

namespace Tests\Feature\Network;

use App\Enums\ActivityEvent;
use App\Enums\FaceplateNumbering;
use App\Enums\PortConnector;
use App\Http\Presenters\ActivityPresenter;
use App\Models\Activity;
use App\Models\Device;
use App\Models\DeviceMember;
use App\Models\FaceplateBlock;
use App\Models\Port;
use App\Models\Site;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

/**
 * Arranging the faceplate of a member: every block is given, only what
 * differs from what the ports tell is kept, over the ports and the settings
 * the window was opened on, with one entry of the activity log per save that
 * changes something.
 */
class FaceplateArrangementTest extends NetworkTestCase
{
    private Device $switch;

    private DeviceMember $member;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();

        // 24 copper ports, a port of administration after them, 4 cages.
        $this->switch = Device::factory()->create(['site_id' => Site::factory()->create(['name' => 'Siège'])->id, 'name' => 'sw-etage-1']);
        $this->member = DeviceMember::factory()->primary()->create(['device_id' => $this->switch->id]);
        $this->editor = $this->editor();

        foreach (range(1, 24) as $number) {
            $this->port('1/0/'.$number);
        }

        $this->port('MGMT');

        foreach (range(1, 4) as $number) {
            $this->port('1/1/'.$number, PortConnector::SfpPlus);
        }
    }

    private function port(string $name, PortConnector $connector = PortConnector::Rj45, ?DeviceMember $member = null): Port
    {
        $member ??= $this->member;

        return Port::factory()->create([
            'device_member_id' => $member->id,
            'name' => $name,
            'position' => (int) $member->ports()->max('position') + 1,
            'connector' => $connector,
        ]);
    }

    private function named(string $name): Port
    {
        return Port::query()->where('device_id', $this->switch->id)->where('name', $name)->sole();
    }

    private function version(): string
    {
        $props = (array) $this->actingAs($this->editor)->get(route('devices.show', $this->switch))->assertOk()->inertiaProps();

        return $props['faceplates'][0]['version'];
    }

    /**
     * @param  array<string, array{int, string}>  $blocks  By the name of the port each one starts at.
     * @return list<array{first_port_id: int, row_count: int, numbering: string}>
     */
    private function given(array $blocks): array
    {
        return array_map(
            fn (string $name, array $rows): array => ['first_port_id' => $this->named($name)->id, 'row_count' => $rows[0], 'numbering' => $rows[1]],
            array_map(strval(...), array_keys($blocks)),
            array_values($blocks),
        );
    }

    /**
     * @param  array<string, array{int, string}>  $blocks
     * @return TestResponse<Response>
     */
    private function save(array $blocks, ?string $version = null, ?User $user = null): TestResponse
    {
        $version ??= $this->version();

        return $this->actingAs($user ?? $this->editor)->put(route('device-members.faceplate.update', $this->member), [
            'version' => $version,
            'blocks' => $this->given($blocks),
        ]);
    }

    /**
     * The settings stored, by the name of the port each one starts at.
     *
     * @return array<string, array{int, string}>
     */
    private function stored(): array
    {
        return FaceplateBlock::query()->with('firstPort')->orderBy('first_port_id')->get()
            ->mapWithKeys(fn (FaceplateBlock $block): array => [$block->firstPort->name => [$block->row_count, $block->numbering->value]])
            ->all();
    }

    // --- What is kept -----------------------------------------------------------------

    /**
     * The blocks given, then the settings stored.
     *
     * @return array<string, array{array<string, array{int, string}>, array<string, array{int, string}>}>
     */
    public static function arrangements(): array
    {
        return [
            'what the ports tell' => [
                ['1/0/1' => [2, 'columns'], '1/1/1' => [1, 'columns']],
                [],
            ],
            'a port cut apart' => [
                ['1/0/1' => [2, 'columns'], 'MGMT' => [1, 'columns'], '1/1/1' => [1, 'columns']],
                ['MGMT' => [1, 'columns']],
            ],
            'another numbering' => [
                ['1/0/1' => [2, 'rows'], '1/1/1' => [1, 'columns']],
                ['1/0/1' => [2, 'rows']],
            ],
            'one row for a long block' => [
                ['1/0/1' => [1, 'columns'], '1/1/1' => [1, 'columns']],
                ['1/0/1' => [1, 'columns']],
            ],
            'two rows for a short block' => [
                ['1/0/1' => [2, 'columns'], '1/1/1' => [2, 'columns']],
                ['1/1/1' => [2, 'columns']],
            ],
            'one row has no numbering of its own' => [
                ['1/0/1' => [2, 'columns'], '1/1/1' => [1, 'rows']],
                [],
            ],
            'a cut changes what is worked out before it' => [
                ['1/0/1' => [2, 'columns'], '1/0/13' => [2, 'columns'], '1/1/1' => [1, 'columns']],
                ['1/0/1' => [2, 'columns'], '1/0/13' => [2, 'columns']],
            ],
            'in any order' => [
                ['1/1/1' => [2, 'rows'], 'MGMT' => [1, 'columns'], '1/0/1' => [2, 'columns']],
                ['MGMT' => [1, 'columns'], '1/1/1' => [2, 'rows']],
            ],
        ];
    }

    /**
     * @param  array<string, array{int, string}>  $blocks
     * @param  array<string, array{int, string}>  $expected
     */
    #[DataProvider('arrangements')]
    public function test_only_what_differs_from_what_the_ports_tell_is_kept(array $blocks, array $expected): void
    {
        $this->save($blocks)->assertRedirect(route('devices.show', $this->switch))->assertSessionHasNoErrors();

        $this->assertSame($expected, $this->stored());
        $this->assertSame($expected === [] ? 0 : 1, $this->countEntries(ActivityEvent::DeviceMemberFaceplateArranged));

        // The page shows the blocks as they were given.
        $props = (array) $this->actingAs($this->editor)->get(route('devices.show', $this->switch))->inertiaProps();
        $shown = [];

        foreach ($props['faceplates'][0]['blocks'] as $block) {
            $shown[$block['ports'][0]['id']] = [$block['row_count'], $block['numbering']];
        }

        $asked = [];

        foreach ($blocks as $name => [$rows, $numbering]) {
            $asked[$this->named($name)->id] = [$rows, $rows === 1 ? 'columns' : $numbering];
        }

        ksort($asked);
        $this->assertSame($asked, $shown);
    }

    public function test_a_save_replaces_every_setting_of_the_member_and_of_no_other(): void
    {
        $second = DeviceMember::factory()->create(['device_id' => $this->switch->id, 'position' => 2]);
        $other = $this->port('2/0/1', member: $second);
        FaceplateBlock::query()->create(['device_member_id' => $second->id, 'first_port_id' => $other->id, 'row_count' => 2, 'numbering' => FaceplateNumbering::Rows]);

        $this->save(['1/0/1' => [2, 'rows'], 'MGMT' => [1, 'columns'], '1/1/1' => [1, 'columns']])->assertSessionHasNoErrors();
        $this->assertSame(['1/0/1' => [2, 'rows'], 'MGMT' => [1, 'columns'], '2/0/1' => [2, 'rows']], $this->stored());

        // Joined again, and numbered otherwise.
        $this->save(['1/0/1' => [2, 'columns'], '1/1/1' => [2, 'columns']])->assertSessionHasNoErrors();
        $this->assertSame(['1/1/1' => [2, 'columns'], '2/0/1' => [2, 'rows']], $this->stored());
    }

    public function test_the_settings_are_given_back_to_what_the_ports_tell(): void
    {
        $this->save(['1/0/1' => [2, 'rows'], 'MGMT' => [1, 'columns'], '1/1/1' => [1, 'columns']]);

        $this->actingAs($this->editor)
            ->delete(route('device-members.faceplate.destroy', $this->member))
            ->assertRedirect(route('devices.show', $this->switch))
            ->assertSessionHasNoErrors();

        $this->assertSame([], $this->stored());
        $this->assertSame(2, $this->countEntries(ActivityEvent::DeviceMemberFaceplateArranged));

        // Nothing left to take away: nothing to tell.
        $this->actingAs($this->editor)->delete(route('device-members.faceplate.destroy', $this->member))->assertSessionHasNoErrors();

        $this->assertSame(2, $this->countEntries(ActivityEvent::DeviceMemberFaceplateArranged));
    }

    // --- Activity log -----------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private static function changes(Activity $entry): array
    {
        return $entry->attribute_changes?->toArray() ?? [];
    }

    public function test_an_entry_tells_the_blocks_before_and_after(): void
    {
        $this->save(['1/0/1' => [2, 'rows'], 'MGMT' => [1, 'columns'], '1/1/1' => [1, 'columns']]);

        $entry = $this->lastEntry(ActivityEvent::DeviceMemberFaceplateArranged);
        $cages = ['first' => '1/1/1', 'last' => '1/1/4', 'ports' => 4, 'rows' => 1, 'numbering' => 'columns', 'deduced' => true];

        $this->assertSame('sw-etage-1 (Siège) › Membre 1', $entry->getProperty('label'));
        $this->assertTrue($entry->causer?->is($this->editor));
        $this->assertTrue($entry->subject?->is($this->member));
        $this->assertEquals([
            'old' => ['faceplate_blocks' => [
                ['first' => '1/0/1', 'last' => 'MGMT', 'ports' => 25, 'rows' => 2, 'numbering' => 'columns', 'deduced' => true],
                $cages,
            ]],
            'attributes' => ['faceplate_blocks' => [
                ['first' => '1/0/1', 'last' => '1/0/24', 'ports' => 24, 'rows' => 2, 'numbering' => 'rows', 'deduced' => false],
                ['first' => 'MGMT', 'last' => 'MGMT', 'ports' => 1, 'rows' => 1, 'numbering' => 'columns', 'deduced' => false],
                $cages,
            ]],
        ], self::changes($entry));

        // As the page of the log reads it.
        $shown = ActivityPresenter::entry($entry);

        $this->assertSame('Façade disposée', $shown['event_label']);
        $this->assertSame([[
            'field' => 'Blocs de la façade',
            'old' => '1/0/1 à MGMT · 25 ports · Deux rangées · En colonnes : 1 en haut, 2 en dessous · Déduit ; 1/1/1 à 1/1/4 · 4 ports · Une rangée · Déduit',
            'new' => '1/0/1 à 1/0/24 · 24 ports · Deux rangées · En rangées : la première moitié en haut · Réglé à la main ; MGMT · 1 port · Une rangée · Réglé à la main ; 1/1/1 à 1/1/4 · 4 ports · Une rangée · Déduit',
        ]], $shown['changes']);

        // And the log can be filtered on it.
        $page = (array) $this->actingAs($this->admin())
            ->get(route('activity-log.index', ['event' => ActivityEvent::DeviceMemberFaceplateArranged->value]))
            ->assertOk()
            ->inertiaProps();

        $this->assertContains(['value' => 'device_member.faceplate_arranged', 'label' => 'Façade disposée'], $page['events']);
        $this->assertSame(['Façade disposée'], array_column($page['entries']['data'], 'event_label'));
    }

    public function test_a_block_of_one_port_named_zero_is_named_in_the_log(): void
    {
        $this->member->ports()->delete();

        foreach (range(0, 3) as $number) {
            $this->port((string) $number);
        }

        $this->save(['0' => [1, 'columns'], '1' => [1, 'columns']])->assertSessionHasNoErrors();

        $this->assertSame(
            '0 · 1 port · Une rangée · Déduit ; 1 à 3 · 3 ports · Une rangée · Réglé à la main',
            ActivityPresenter::entry($this->lastEntry(ActivityEvent::DeviceMemberFaceplateArranged))['changes'][0]['new'],
        );
    }

    public function test_a_save_that_changes_nothing_writes_nothing(): void
    {
        $blocks = ['1/0/1' => [2, 'rows'], '1/1/1' => [1, 'columns']];

        $this->save($blocks);

        $kept = FaceplateBlock::query()->sole();

        $this->save($blocks)->assertSessionHasNoErrors();

        $this->assertTrue($kept->is(FaceplateBlock::query()->sole()));
        $this->assertSame(1, $this->countEntries(ActivityEvent::DeviceMemberFaceplateArranged));
    }

    public function test_the_entry_of_a_deleted_port_is_enough_for_the_setting_that_goes_with_it(): void
    {
        $this->save(['1/0/1' => [2, 'columns'], 'MGMT' => [1, 'columns'], '1/1/1' => [1, 'columns']]);

        $this->actingAs($this->editor)->delete(route('ports.destroy', $this->named('MGMT')))->assertSessionHasNoErrors();

        $this->assertSame([], $this->stored());
        $this->assertSame(1, $this->countEntries(ActivityEvent::DeviceMemberFaceplateArranged));
        $this->assertSame(1, $this->countEntries(ActivityEvent::PortDeleted));
    }

    // --- Refusals ---------------------------------------------------------------------

    /**
     * What happens between the opening of the window and the save.
     *
     * @return array<string, array{string}>
     */
    public static function meanwhile(): array
    {
        return array_map(fn (string $what): array => [$what], [
            'a port was added' => 'added',
            'a port was deleted' => 'deleted',
            'the very port of a block was deleted' => 'first deleted',
            'a port was moved' => 'moved',
            'a connector was changed' => 'connector',
            'the faceplate was arranged' => 'arranged',
        ]);
    }

    #[DataProvider('meanwhile')]
    public function test_a_window_opened_on_other_ports_or_settings_is_refused(string $what): void
    {
        $version = $this->version();
        $blocks = $this->given(['1/0/1' => [2, 'rows'], 'MGMT' => [1, 'columns'], '1/1/1' => [1, 'columns']]);

        match ($what) {
            'added' => $this->port('1/1/5', PortConnector::SfpPlus),
            'deleted' => $this->named('1/0/24')->delete(),
            'first deleted' => $this->named('MGMT')->delete(),
            'moved' => $this->named('1/0/24')->update(['position' => 90]),
            'connector' => $this->named('MGMT')->update(['connector' => PortConnector::Other]),
            default => FaceplateBlock::query()->create(['device_member_id' => $this->member->id, 'first_port_id' => $this->named('1/0/13')->id, 'row_count' => 1, 'numbering' => FaceplateNumbering::Columns]),
        };

        $before = $this->stored();

        $this->assertRefused(
            $this->actingAs($this->editor)->put(route('device-members.faceplate.update', $this->member), ['version' => $version, 'blocks' => $blocks]),
            'version',
            'Les ports ou la façade de ce membre ont changé entre-temps : rouvrez la fenêtre.',
        );

        $this->assertSame(['version'], $this->errorFields());
        $this->assertSame($before, $this->stored());
        $this->assertSame(0, $this->countEntries(ActivityEvent::DeviceMemberFaceplateArranged));
    }

    public function test_a_port_configured_meanwhile_does_not_refuse_the_save(): void
    {
        $version = $this->version();

        $this->named('1/0/3')->update(['enabled' => false, 'description' => 'Imprimante', 'name' => '1/0/33']);

        $this->save(['1/0/1' => [2, 'rows'], '1/1/1' => [1, 'columns']], $version)->assertSessionHasNoErrors();

        $this->assertSame(['1/0/1' => [2, 'rows']], $this->stored());
    }

    public function test_a_block_starts_at_a_port_of_the_member(): void
    {
        $second = DeviceMember::factory()->create(['device_id' => $this->switch->id, 'position' => 2]);
        $elsewhere = DeviceMember::factory()->primary()->create();

        foreach ([$this->port('2/0/1', member: $second)->id, $this->port('1', member: $elsewhere)->id, 999999] as $id) {
            $blocks = [
                ...$this->given(['1/0/1' => [2, 'columns'], '1/1/1' => [1, 'columns']]),
                ['first_port_id' => $id, 'row_count' => 1, 'numbering' => 'columns'],
            ];

            $this->assertRefused(
                $this->actingAs($this->editor)->put(route('device-members.faceplate.update', $this->member), ['version' => $this->version(), 'blocks' => $blocks]),
                'blocks.2.first_port_id',
                "Ce port n'est pas un port de ce membre.",
            );
        }

        $this->assertDatabaseCount('faceplate_blocks', 0);
    }

    public function test_a_block_cannot_go_over_two_connectors_nor_leave_the_first_port_out(): void
    {
        $this->assertRefused(
            $this->save(['1/0/1' => [2, 'columns']]),
            'blocks',
            "Un bloc commence toujours au port 1/1/1 : c'est le premier, ou son connecteur n'est pas celui du port précédent.",
        );
        $this->assertRefused(
            $this->save(['1/0/13' => [2, 'columns'], '1/1/1' => [1, 'columns']]),
            'blocks',
            "Un bloc commence toujours au port 1/0/1 : c'est le premier, ou son connecteur n'est pas celui du port précédent.",
        );

        $this->assertDatabaseCount('faceplate_blocks', 0);
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function malformed(): array
    {
        return [
            'no row' => [['row_count' => 0], 'blocks.0.row_count', 'Un bloc a une ou deux rangées.'],
            'three rows' => [['row_count' => 3], 'blocks.0.row_count', 'Un bloc a une ou deux rangées.'],
            'rows left out' => [['row_count' => null], 'blocks.0.row_count', 'Un bloc a une ou deux rangées.'],
            'an unknown numbering' => [['numbering' => 'spiral'], 'blocks.0.numbering', "Les rangées d'un bloc sont numérotées en colonnes ou en rangées."],
            'numbering left out' => [['numbering' => ''], 'blocks.0.numbering', "Les rangées d'un bloc sont numérotées en colonnes ou en rangées."],
            'a port that is no number' => [['first_port_id' => 'MGMT'], 'blocks.0.first_port_id', 'Un bloc commence à un port du membre.'],
            'an unknown field' => [['color' => 'red'], 'blocks.0', "La façade n'a pas pu être lue : rouvrez la fenêtre."],
        ];
    }

    /**
     * @param  array<string, mixed>  $change
     */
    #[DataProvider('malformed')]
    public function test_what_is_malformed_is_refused_on_its_field(array $change, string $field, string $message): void
    {
        $blocks = $this->given(['1/0/1' => [2, 'columns'], '1/1/1' => [1, 'columns']]);
        $blocks[0] = [...$blocks[0], ...$change];

        $this->assertRefused(
            $this->actingAs($this->editor)->put(route('device-members.faceplate.update', $this->member), ['version' => $this->version(), 'blocks' => $blocks]),
            $field,
            $message,
        );
        $this->assertDatabaseCount('faceplate_blocks', 0);
    }

    public function test_a_port_is_named_once_and_the_blocks_and_the_version_are_there(): void
    {
        $url = route('device-members.faceplate.update', $this->member);
        $version = $this->version();
        $blocks = $this->given(['1/0/1' => [2, 'columns'], '1/1/1' => [1, 'columns']]);
        $unreadable = "La façade n'a pas pu être lue : rouvrez la fenêtre.";

        $this->assertRefused($this->put($url, ['version' => $version, 'blocks' => [...$blocks, $blocks[0]]]), 'blocks.2.first_port_id', 'Deux blocs commencent à ce port.');
        $this->assertRefused($this->put($url, ['version' => $version, 'blocks' => []]), 'blocks', $unreadable);
        $this->assertRefused($this->put($url, ['version' => $version, 'blocks' => 'tout']), 'blocks', $unreadable);
        $this->assertRefused($this->put($url, ['version' => $version]), 'blocks', $unreadable);
        $this->assertRefused($this->put($url, ['blocks' => $blocks]), 'version', $unreadable);
        $this->assertRefused($this->put($url, ['version' => $version, 'blocks' => array_fill(0, 1025, $blocks[0])]), 'blocks', 'Trop de blocs sont donnés à la fois.');

        $this->assertDatabaseCount('faceplate_blocks', 0);
    }

    public function test_a_reader_arranges_nothing(): void
    {
        $this->save(['1/0/1' => [2, 'rows'], '1/1/1' => [1, 'columns']]);

        $reader = $this->reader();

        $this->save(['1/0/1' => [1, 'columns'], '1/1/1' => [1, 'columns']], user: $reader)->assertForbidden();
        $this->actingAs($reader)->delete(route('device-members.faceplate.destroy', $this->member))->assertForbidden();

        $this->assertSame(['1/0/1' => [2, 'rows']], $this->stored());

        // An administrator does.
        $this->actingAs($this->admin())->delete(route('device-members.faceplate.destroy', $this->member))->assertSessionHasNoErrors();

        $this->assertSame([], $this->stored());
    }

    // --- Writes at the same time ------------------------------------------------------

    public function test_the_member_then_its_ports_are_locked_before_anything_is_read(): void
    {
        $version = $this->version();
        $queries = [];

        DB::listen(function ($query) use (&$queries): void {
            if (preg_match('/^(?:select|delete|insert) .*?`(device_members|ports|faceplate_blocks)`/', $query->sql, $table) === 1) {
                $queries[] = strtok($query->sql, ' ').' '.$table[1].match (true) {
                    str_contains($query->sql, 'for update') => ' for update',
                    str_contains($query->sql, 'lock in share mode') => ' shared',
                    default => '',
                };
            }
        });

        $this->save(['1/0/1' => [2, 'rows'], '1/1/1' => [1, 'columns']], $version)->assertSessionHasNoErrors();

        $start = array_search('select device_members for update', $queries, true);

        $this->assertIsInt($start);
        $this->assertSame([
            'select device_members for update',
            'select ports shared',
            'select faceplate_blocks',
            'delete faceplate_blocks',
            'insert faceplate_blocks',
        ], array_slice($queries, $start, 5));
    }

    public function test_a_write_given_up_for_another_one_is_replayed_then_told(): void
    {
        $failures = 99;

        // The setting is the first row this save writes, the member having
        // none to delete: given up there, an attempt has written nothing.
        FaceplateBlock::creating(function () use (&$failures): void {
            if ($failures > 0) {
                $failures--;

                throw new QueryException('mariadb', 'insert into faceplate_blocks', [], new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
            }
        });

        try {
            // Given up every time: the user is told to try again.
            $this->assertRefused(
                $this->save(['1/0/1' => [2, 'rows'], '1/1/1' => [1, 'columns']]),
                'blocks',
                "L'enregistrement a croisé une autre modification : réessayez.",
            );
            $this->assertSame([], $this->stored());
            $this->assertSame(0, $this->countEntries(ActivityEvent::DeviceMemberFaceplateArranged));

            // Given up once: nobody notices.
            $failures = 1;

            $this->save(['1/0/1' => [2, 'rows'], '1/1/1' => [1, 'columns']])->assertSessionHasNoErrors();

            $this->assertSame(0, $failures);
            $this->assertSame(['1/0/1' => [2, 'rows']], $this->stored());
            $this->assertSame(1, $this->countEntries(ActivityEvent::DeviceMemberFaceplateArranged));
        } finally {
            FaceplateBlock::flushEventListeners();
        }
    }
}
