<?php

// torsade/tests/Feature/Network/PanelCordTest.php

namespace Tests\Feature\Network;

use App\Enums\ActivityEvent;
use App\Enums\PanelConnector;
use App\Enums\Status;
use App\Models\Building;
use App\Models\Device;
use App\Models\DeviceMember;
use App\Models\Floor;
use App\Models\PanelCord;
use App\Models\PanelCordEnd;
use App\Models\PatchCord;
use App\Models\PatchPanel;
use App\Models\PatchPanelPort;
use App\Models\Port;
use App\Models\Room;
use App\Models\Site;
use App\Models\User;
use App\Services\Network\PanelCords;
use App\Services\Network\PatchCords;
use App\Support\Actor;
use Database\Factories\PanelCordFactory;
use Database\Factories\PatchCordFactory;
use Database\Factories\PortFactory;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpFoundation\Response;

/**
 * The cords between panels: laid one by one or as a series, changed, taken
 * away from either panel, kept to one per front with the patch cords, and
 * told as deviations when they cross two rooms or two kinds of connectors.
 */
class PanelCordTest extends NetworkTestCase
{
    private User $editor;

    private Site $office;

    private Room $rack;

    private Room $closet;

    /** In the technical room, 8 ports. */
    private PatchPanel $near;

    /** In the same room, 6 ports. */
    private PatchPanel $far;

    /**
     * The ports of a switch of the site, by name.
     *
     * @var array<string, Port>
     */
    private array $ports = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->editor = $this->editor();
        $this->office = Site::factory()->create(['name' => 'Siège']);

        $building = Building::factory()->create(['site_id' => $this->office->id, 'name' => 'Bâtiment principal']);
        $first = Floor::factory()->create(['building_id' => $building->id, 'level' => 1, 'name' => '1er étage']);
        $second = Floor::factory()->create(['building_id' => $building->id, 'level' => 2, 'name' => '2e étage']);
        $this->rack = Room::factory()->technical()->create(['floor_id' => $first->id, 'name' => 'Local technique']);
        $this->closet = Room::factory()->technical()->create(['floor_id' => $second->id, 'name' => 'Local technique']);

        $this->near = PatchPanel::factory()->create(['room_id' => $this->rack->id, 'name' => 'PB-B', 'port_count' => 8]);
        $this->far = PatchPanel::factory()->create(['room_id' => $this->rack->id, 'name' => 'PB-C', 'port_count' => 6]);

        $switch = Device::factory()->create(['site_id' => $this->office->id, 'name' => 'sw-etage-1']);

        foreach (PortFactory::series(DeviceMember::factory()->primary()->create(['device_id' => $switch->id]), 4) as $port) {
            $this->ports[$port->name] = $port;
        }
    }

    private function port(PatchPanel $panel, int $number): PatchPanelPort
    {
        return PatchPanelPort::query()->where('patch_panel_id', $panel->id)->where('number', $number)->sole();
    }

    /**
     * What the window "Patch to a panel" sends.
     *
     * @param  list<int>  $numbers  The ports of the first panel.
     * @param  array<string, mixed>  $overrides
     * @return TestResponse<Response>
     */
    private function lay(array $numbers, int $firstPort, ?PatchPanel $opposite = null, array $overrides = []): TestResponse
    {
        return $this->actingAs($this->editor)->post(route('panel-cords.store', $this->near), [
            'panel_port_ids' => array_map(fn (int $number): int => $this->port($this->near, $number)->id, $numbers),
            'opposite_panel_id' => ($opposite ?? $this->far)->id,
            'first_port' => $firstPort,
            'color' => '',
            'description' => '',
            ...$overrides,
        ]);
    }

    /**
     * Every cord between panels by its two ends, "PB-B 1 ↔ PB-C 1".
     *
     * @return list<string>
     */
    private function cords(): array
    {
        return array_values(PanelCord::query()->with('ends.panelPort.panel')->orderBy('id')->get()
            ->map(fn (PanelCord $cord): string => $cord->portAt(1)->name().' ↔ '.$cord->portAt(2)->name())
            ->all());
    }

    // --- Laying ------------------------------------------------------------------

    public function test_ports_are_joined_to_consecutive_ports_of_a_panel_one_entry_per_cord(): void
    {
        $this->lay([2, 1, 3], 4, overrides: ['color' => ' Jaune ', 'description' => 'Vers le 2e étage'])
            ->assertRedirect(route('patch-panels.show', $this->near))
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.message', '3 ports brassés.');

        $this->assertSame(['PB-B 1 ↔ PB-C 4', 'PB-B 2 ↔ PB-C 5', 'PB-B 3 ↔ PB-C 6'], $this->cords());
        $this->assertSame([['Jaune', 'Vers le 2e étage']], PanelCord::query()->get()->map(fn (PanelCord $cord): array => [$cord->color, $cord->description])->unique()->values()->all());
        $this->assertSame(3, $this->countEntries(ActivityEvent::PanelCordCreated));

        $entry = $this->lastEntry(ActivityEvent::PanelCordCreated);

        $this->assertSame('Bâtiment principal › 1er étage › Local technique › PB-B 3 ↔ Bâtiment principal › 1er étage › Local technique › PB-C 6', $entry->getProperty('label'));
        $this->assertSame(
            [
                'panel_port_1' => 'Bâtiment principal › 1er étage › Local technique › PB-B 3',
                'panel_port_2' => 'Bâtiment principal › 1er étage › Local technique › PB-C 6',
                'color' => 'Jaune', 'description' => 'Vers le 2e étage',
            ],
            $entry->attribute_changes?->toArray()['attributes'],
        );
    }

    public function test_two_ports_of_one_panel_are_joined_but_never_a_port_to_itself(): void
    {
        $this->lay([1, 2], 5, $this->near)->assertSessionHasNoErrors();

        $this->assertSame(['PB-B 1 ↔ PB-B 5', 'PB-B 2 ↔ PB-B 6'], $this->cords());

        $this->assertRefused($this->lay([3, 4], 4, $this->near), 'first_port', 'Un cordon relie deux ports différents : choisissez des ports de PB-B qui ne sont pas ceux cochés.');
        $this->assertCount(2, $this->cords());
    }

    public function test_the_shape_of_a_cord_is_checked(): void
    {
        foreach ([
            ['panel_port_ids', ['panel_port_ids' => []]],
            ['panel_port_ids.0', ['panel_port_ids' => ['un']]],
            ['opposite_panel_id', ['opposite_panel_id' => '']],
            ['first_port', ['first_port' => 0]],
            ['first_port', ['first_port' => '']],
            ['color', ['color' => str_repeat('a', 33)]],
            ['description', ['description' => str_repeat('a', 256)]],
        ] as [$field, $overrides]) {
            $this->assertRefused($this->lay([1], 1, overrides: $overrides), $field);
        }

        $this->assertDatabaseCount('panel_cords', 0);
        $this->assertDatabaseCount('panel_cord_ends', 0);
    }

    public function test_the_ports_follow_one_another_and_the_panel_in_front_is_of_the_site_and_in_use(): void
    {
        $workshop = Site::factory()->create(['name' => 'Atelier']);
        $room = Room::factory()->create(['floor_id' => Floor::factory()->create(['building_id' => Building::factory()->create(['site_id' => $workshop->id])->id])->id]);
        $elsewhere = PatchPanel::factory()->create(['room_id' => $room->id, 'name' => 'PB-AT']);

        $this->assertRefused($this->lay([1, 3], 1), 'panel_port_ids', 'Les ports du panneau brassés en une fois se suivent : choisissez des ports consécutifs.');
        $this->assertRefused($this->lay([1], 1, overrides: ['panel_port_ids' => [$this->port($this->far, 1)->id]]), 'panel_port_ids', 'Certains de ces ports ne sont plus des ports de PB-B : rechargez la page.');
        $this->assertRefused($this->lay([1, 2], 6), 'first_port', 'La série finirait sur le port 7 de PB-C, au-delà de son dernier port, le 6.');
        $this->assertRefused($this->lay([1], 1, $elsewhere), 'opposite_panel_id', 'Le panneau PB-AT est sur le site Atelier, le panneau PB-B sur le site Siège : un cordon ne relie pas deux sites.');
        $this->assertRefused($this->lay([1], 1, overrides: ['opposite_panel_id' => 999999]), 'opposite_panel_id', "Ce panneau de brassage n'existe plus.");

        $this->far->update(['status' => Status::Retired]);

        $this->assertRefused($this->lay([1], 1), 'opposite_panel_id', 'Le panneau PB-C est retiré : choisissez-en un autre.');
        $this->assertSame([], $this->cords());
    }

    // --- One cord per front --------------------------------------------------------

    public function test_the_front_of_a_port_takes_one_cord_towards_a_device_or_a_panel(): void
    {
        PatchCordFactory::between($this->port($this->near, 2), $this->ports['1/0/1']);
        PanelCordFactory::between($this->port($this->near, 8), $this->port($this->far, 3));

        // A cord between panels: refused where a cord of either kind is, on
        // either side, all or none.
        $this->assertRefused($this->lay([1, 2], 1), 'panel_port_ids', "PB-B 2 est brassé vers sw-etage-1 1/0/1 : débrassez-le d'abord.");
        $this->assertRefused($this->lay([4, 5], 2), 'first_port', "PB-C 3 est brassé vers PB-B 8 : débrassez-le d'abord.");
        $this->assertCount(1, $this->cords());

        // A patch cord: refused where a cord between panels is.
        $this->assertRefused(
            $this->actingAs($this->editor)->post(route('patch-cords.store', $this->far), [
                'panel_port_ids' => [$this->port($this->far, 3)->id], 'device_id' => $this->ports['1/0/2']->device_id, 'port_id' => $this->ports['1/0/2']->id,
            ]),
            'panel_port_ids',
            "PB-C 3 est brassé vers PB-B 8 : débrassez-le d'abord.",
        );
        $this->assertSame(1, PatchCord::query()->count());

        // Whichever service comes second sees what the first one wrote.
        $actor = Actor::console();
        app(PanelCords::class)->create($this->near, [$this->port($this->near, 1)->id], $this->far->id, 1, [], $actor);

        $this->assertThrows(fn () => app(PatchCords::class)->create($this->far, [$this->port($this->far, 1)->id], $this->ports['1/0/2']->device_id, $this->ports['1/0/2']->id, [], $actor), ValidationException::class);

        app(PatchCords::class)->create($this->far, [$this->port($this->far, 5)->id], $this->ports['1/0/2']->device_id, $this->ports['1/0/2']->id, [], $actor);

        $this->assertThrows(fn () => app(PanelCords::class)->create($this->near, [$this->port($this->near, 3)->id], $this->far->id, 5, [], $actor), ValidationException::class);
    }

    public function test_the_database_keeps_the_rules_it_can(): void
    {
        $cord = PanelCordFactory::between($this->port($this->near, 1), $this->port($this->far, 1));
        $other = PanelCord::factory()->create();

        foreach ([
            fn () => PanelCordEnd::query()->create(['panel_cord_id' => $other->id, 'patch_panel_port_id' => $this->port($this->near, 2)->id, 'end' => 3]),
            fn () => PanelCordEnd::query()->create(['panel_cord_id' => $cord->id, 'patch_panel_port_id' => $this->port($this->near, 2)->id, 'end' => 1]),
            fn () => PanelCordEnd::query()->create(['panel_cord_id' => $other->id, 'patch_panel_port_id' => $this->port($this->near, 1)->id, 'end' => 1]),
            fn () => $this->port($this->near, 1)->delete(),
            fn () => $this->far->delete(),
        ] as $index => $write) {
            try {
                DB::transaction($write);
                $this->fail("Attempt {$index} was accepted by the database.");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // --- Update and removal -----------------------------------------------------------

    public function test_the_colour_and_the_description_change_and_the_two_ends_do_not(): void
    {
        $cord = PanelCordFactory::between($this->port($this->near, 1), $this->port($this->far, 1), ['color' => 'Bleu']);

        $this->actingAs($this->editor)
            ->from(route('patch-panels.show', $this->far))
            ->put(route('panel-cords.update', $cord), ['color' => 'Vert', 'description' => '', 'first_port' => 5])
            ->assertRedirect(route('patch-panels.show', $this->far))
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.message', 'Cordon modifié.');

        $this->assertSame('Vert', $cord->refresh()->color);
        $this->assertSame(['PB-B 1 ↔ PB-C 1'], $this->cords());
        $this->assertSame(['old' => ['color' => 'Bleu'], 'attributes' => ['color' => 'Vert']], $this->lastEntry(ActivityEvent::PanelCordUpdated)->attribute_changes?->toArray());

        $cord->delete();

        $this->assertRefused($this->actingAs($this->editor)->put(route('panel-cords.update', $cord->id), ['color' => 'Noir']), 'cord', 'Ce cordon a été débrassé entre-temps : rechargez la page.');
    }

    public function test_a_cord_is_taken_away_from_either_panel_and_several_at_once_with_the_patch_cords(): void
    {
        $cord = PanelCordFactory::between($this->port($this->near, 1), $this->port($this->far, 1));

        $this->actingAs($this->editor)
            ->from(route('patch-panels.show', $this->far))
            ->delete(route('panel-cords.destroy', $cord))
            ->assertRedirect(route('patch-panels.show', $this->far))
            ->assertInertiaFlash('toast.message', 'Port débrassé.');

        $this->assertSame([0, 0, 14], [PanelCord::query()->count(), PanelCordEnd::query()->count(), PatchPanelPort::query()->count()]);
        $this->assertSame(1, $this->countEntries(ActivityEvent::PanelCordDeleted));

        // Taken away in the meantime: nothing is left to do.
        $this->actingAs($this->editor)->delete(route('panel-cords.destroy', $cord->id))->assertSessionHasNoErrors();

        // The ports 1 and 2 joined to each other, the port 3 to the panel in
        // front, the port 4 to a device, the port 5 to nothing: three cords.
        PanelCordFactory::between($this->port($this->near, 1), $this->port($this->near, 2));
        PanelCordFactory::between($this->port($this->far, 3), $this->port($this->near, 3));
        PatchCordFactory::between($this->port($this->near, 4), $this->ports['1/0/1']);
        PanelCordFactory::between($this->port($this->near, 8), $this->port($this->far, 6));

        $unpatch = fn (array $numbers): TestResponse => $this->actingAs($this->editor)->delete(route('patch-cords.destroy-many', $this->near), [
            'panel_port_ids' => array_map(fn (int $number): int => $this->port($this->near, $number)->id, $numbers),
        ]);

        $unpatch([1, 2, 3, 4, 5])->assertSessionHasNoErrors()->assertInertiaFlash('toast.message', '3 cordons supprimés.');

        $this->assertSame(['PB-B 8 ↔ PB-C 6'], $this->cords());
        $this->assertSame(0, PatchCord::query()->count());
        $this->assertSame([3, 1], [$this->countEntries(ActivityEvent::PanelCordDeleted), $this->countEntries(ActivityEvent::PatchCordDeleted)]);

        $this->assertRefused($unpatch([1, 2]), 'panel_port_ids', "Aucun de ces ports n'est plus brassé : rechargez la page.");
    }

    public function test_a_panel_or_a_port_that_has_a_cord_between_panels_is_not_taken_away(): void
    {
        PanelCordFactory::between($this->port($this->near, 8), $this->port($this->far, 1));

        foreach ([$this->near, $this->far] as $panel) {
            $this->actingAs($this->editor)->delete(route('patch-panels.destroy', $panel))->assertSessionHasErrors('panel');
        }

        $this->assertRefused(
            $this->actingAs($this->editor)->put(route('patch-panels.update', $this->near), ['name' => 'PB-B', 'port_count' => 7, 'connector' => 'rj45', 'status' => 'active']),
            'port_count',
            "Le port 8 a une prise ou un cordon : il n'est pas retiré. Détachez la prise et retirez le cordon d'abord, ou gardez plus de ports.",
        );
        $this->assertSame(14, PatchPanelPort::query()->count());
    }

    // --- Pages ---------------------------------------------------------------------------

    public function test_the_page_of_each_panel_shows_the_port_at_the_other_end_and_the_window_the_fronts_taken(): void
    {
        $cord = PanelCordFactory::between($this->port($this->near, 1), $this->port($this->far, 4), ['color' => 'Jaune']);
        PatchCordFactory::between($this->port($this->far, 2), $this->ports['1/0/3']);

        $this->actingAs($this->reader())
            ->get(route('patch-panels.show', ['patchPanel' => $this->near, 'opposite' => $this->far->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('panel.occupied', 1)
                ->where('ports.0.cord', null)
                ->where('ports.0.panel_cord', [
                    'id' => $cord->id, 'color' => 'Jaune', 'description' => null,
                    'opposite' => ['id' => $this->port($this->far, 4)->id, 'name' => 'PB-C 4', 'panel_id' => $this->far->id, 'place' => 'Bâtiment principal › 1er étage › Local technique'],
                ])
                ->missing('ports.1.panel_cord')
                ->missing('oppositeFronts')
                ->reloadOnly('oppositeFronts', fn (Assert $reload) => $reload->where('oppositeFronts', [
                    ['number' => 1, 'cord' => null],
                    ['number' => 2, 'cord' => 'sw-etage-1 1/0/3'],
                    ['number' => 3, 'cord' => null],
                    ['number' => 4, 'cord' => 'PB-B 1'],
                    ['number' => 5, 'cord' => null],
                    ['number' => 6, 'cord' => null],
                ])));

        $this->actingAs($this->reader())
            ->get(route('patch-panels.show', $this->far))
            ->assertInertia(fn (Assert $page) => $page->where('ports.3.panel_cord.opposite.name', 'PB-B 1'));
    }

    // --- Deviations ------------------------------------------------------------------------

    public function test_a_cord_across_two_rooms_or_between_copper_and_fibre_is_a_deviation_on_both_panels(): void
    {
        $upstairs = PatchPanel::factory()->create(['room_id' => $this->closet->id, 'name' => 'PB-E', 'port_count' => 4]);
        $fibre = PatchPanel::factory()->create(['room_id' => $this->rack->id, 'name' => 'ODF-1', 'port_count' => 4, 'connector' => PanelConnector::Lc]);
        $other = PatchPanel::factory()->create(['room_id' => $this->rack->id, 'name' => 'PB-X', 'port_count' => 4, 'connector' => PanelConnector::Other]);

        PanelCordFactory::between($this->port($this->near, 1), $this->port($this->far, 1));
        PanelCordFactory::between($this->port($this->near, 2), $this->port($upstairs, 1));
        PanelCordFactory::between($this->port($this->near, 3), $this->port($fibre, 1));
        PanelCordFactory::between($this->port($this->near, 4), $this->port($other, 1));

        $deviations = function (PatchPanel $panel, int $port): array {
            $found = [];

            $this->actingAs($this->reader())->get(route('patch-panels.show', $panel))->assertInertia(function (Assert $page) use (&$found, $port): void {
                $found = $page->toArray()['props']['ports'][$port - 1]['deviations'];
            });

            return $found;
        };

        $rooms = [['kind' => 'panel_cord_across_rooms', 'reason' => 'PB-B dans 1er étage › Local technique, PB-E dans 2e étage › Local technique']];
        $connectors = [['kind' => 'panel_cord_connectors', 'reason' => 'PB-B en RJ45, ODF-1 en fibre LC']];

        $this->assertSame([], $deviations($this->near, 1));
        $this->assertSame($rooms, $deviations($this->near, 2));
        $this->assertSame($rooms, $deviations($upstairs, 1));
        $this->assertSame($connectors, $deviations($this->near, 3));
        $this->assertSame($connectors, $deviations($fibre, 1));
        $this->assertSame([], $deviations($this->near, 4));
    }
}
