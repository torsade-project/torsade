<?php

// torsade/tests/Feature/Network/LongCabledPathTest.php

namespace Tests\Feature\Network;

use App\Enums\ActivityEvent;
use App\Enums\CableGrade;
use App\Enums\DeviceType;
use App\Enums\LinkMedium;
use App\Enums\PanelConnector;
use App\Enums\PortMode;
use App\Enums\Status;
use App\Models\Building;
use App\Models\Device;
use App\Models\DeviceMember;
use App\Models\Floor;
use App\Models\IpAddress;
use App\Models\Jack;
use App\Models\JackCord;
use App\Models\Link;
use App\Models\PatchCord;
use App\Models\PatchPanel;
use App\Models\PatchPanelPort;
use App\Models\Port;
use App\Models\PortAggregate;
use App\Models\PortVlan;
use App\Models\Room;
use App\Models\Site;
use App\Models\Trunk;
use App\Models\TrunkLink;
use App\Models\TrunkLinkEnd;
use App\Models\Vlan;
use App\Services\Network\CabledPath;
use App\Services\Network\CabledPaths;
use App\Services\Network\CablingMap;
use App\Services\Network\PhysicalDiagram;
use Database\Factories\JackCordFactory;
use Database\Factories\LinkFactory;
use Database\Factories\PanelCordFactory;
use Database\Factories\PatchCordFactory;
use Database\Factories\PortFactory;
use Database\Factories\TrunkFactory;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The cabled paths through several panels: trunks, cords between panels and
 * jacks, in any order. One table of cablings is laid element by element, as
 * it is written, and every state of a link is checked on each of them,
 * looked at from both of its ports.
 */
class LongCabledPathTest extends NetworkTestCase
{
    /**
     * The cablings that lead from one port of a device to another, each
     * element followed by the next one: "PB-A 3", the port of a panel,
     * "R-01", a trunk, "J.01", a jack, "sw-a 1", the port of a device. The
     * first port is the one the cabling is told from.
     *
     * @return array<string, array{0: list<string>}>
     */
    public static function cablings(): array
    {
        return [
            'a panel and its jack' => [['sw-a 1', 'PB-A 1', 'J.01', 'sw-b 1']],
            'a trunk' => [['sw-a 1', 'PB-A 3', 'R-01', 'PB-B 3', 'sw-b 1']],
            'two trunks joined by a cord in a room on the way' => [['sw-a 1', 'PB-A 3', 'R-01', 'PB-B 3', 'PB-C 7', 'R-02', 'PB-D 5', 'sw-b 1']],
            'two trunks that end on one panel, joined by a cord between two of its ports' => [['sw-a 1', 'PB-A 3', 'R-01', 'PB-B 3', 'PB-B 4', 'R-02', 'PB-D 4', 'sw-b 1']],
            'two jacks joined by a cord, a device plugged into each' => [['sw-a 1', 'J.01', 'PB-A 5', 'PB-A 6', 'J.02', 'sw-b 1']],
            'a trunk, then a jack' => [['sw-a 1', 'PB-A 2', 'R-01', 'PB-B 2', 'PB-B 8', 'J.08', 'sw-b 1']],
            'a cord, then a trunk laid the other way round' => [['sw-a 1', 'J.01', 'PB-D 1', 'PB-C 2', 'R-03', 'PB-A 2', 'PB-B 1', 'J.02', 'sw-b 1']],
            'three trunks' => [['sw-a 1', 'PB-A 1', 'R-01', 'PB-B 1', 'PB-B 2', 'R-02', 'PB-C 2', 'PB-C 3', 'R-03', 'PB-D 3', 'sw-b 1']],
        ];
    }

    private Site $office;

    private Floor $floor;

    private Room $rack;

    /**
     * @var array<string, PatchPanel>
     */
    private array $panels = [];

    /**
     * @var array<string, Jack>
     */
    private array $jacks = [];

    /**
     * @var array<string, Trunk>
     */
    private array $trunks = [];

    /**
     * The ports of the devices, "sw-a 1".
     *
     * @var array<string, Port>
     */
    private array $ports = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->office = Site::factory()->create(['name' => 'Siège']);

        $building = Building::factory()->create(['site_id' => $this->office->id, 'name' => 'Bâtiment principal']);
        $this->floor = Floor::factory()->create(['building_id' => $building->id, 'level' => 1, 'name' => '1er étage']);
        $this->rack = Room::factory()->technical()->create(['floor_id' => $this->floor->id, 'name' => 'Local technique']);

        foreach (['PB-A', 'PB-B', 'PB-C', 'PB-D'] as $name) {
            $this->panels[$name] = PatchPanel::factory()->create(['room_id' => $this->rack->id, 'name' => $name, 'port_count' => 8]);
        }

        $this->device('sw-a');
        $this->device('sw-b');
        $this->device('sw-c');
    }

    // --- Laying a cabling as it is written ------------------------------------------

    private function device(string $name, DeviceType $type = DeviceType::Switch, ?Site $site = null, int $ports = 4): Device
    {
        $device = Device::factory()->create(['site_id' => ($site ?? $this->office)->id, 'name' => $name, 'type' => $type]);

        foreach (PortFactory::series(DeviceMember::factory()->primary()->create(['device_id' => $device->id]), $ports) as $index => $port) {
            $port->update(['name' => (string) ($index + 1)]);
            $this->ports[$name.' '.($index + 1)] = $port;
        }

        return $device;
    }

    private function panelPort(string $name): PatchPanelPort
    {
        [$panel, $number] = explode(' ', $name);

        return PatchPanelPort::query()->where('patch_panel_id', $this->panels[$panel]->id)->where('number', (int) $number)->sole();
    }

    private function jack(string $label): Jack
    {
        return $this->jacks[$label] ??= Jack::factory()->create(['floor_id' => $this->floor->id, 'label' => $label]);
    }

    /**
     * A link of a trunk between two ports of panels, the trunk made between
     * their panels the first time it is named.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function trunk(string $name, string $first, string $second, array $attributes = []): void
    {
        [$a, $b] = [$this->panelPort($first), $this->panelPort($second)];

        // A trunk laid from the second panel to the first one is read the
        // same: every other one is.
        if ($name === 'R-03') {
            [$a, $b] = [$b, $a];
        }

        $this->trunks[$name] ??= TrunkFactory::between($a->panel, $b->panel, ['name' => $name, ...$attributes]);

        $link = TrunkLink::query()->create(['trunk_id' => $this->trunks[$name]->id]);

        foreach ([1 => $a, 2 => $b] as $end => $port) {
            TrunkLinkEnd::query()->create(['trunk_link_id' => $link->id, 'patch_panel_port_id' => $port->id, 'end' => $end]);
        }
    }

    /**
     * Lay a cabling, each element joined to the next one by what can join
     * them.
     *
     * @param  list<string>  $elements
     */
    private function cable(array $elements): void
    {
        $kind = fn (string $name): string => match (true) {
            str_starts_with($name, 'PB-') => 'panel',
            str_starts_with($name, 'J.') => 'jack',
            str_starts_with($name, 'R-') => 'trunk',
            default => 'port',
        };

        foreach ($elements as $index => $name) {
            $next = $elements[$index + 1] ?? null;

            if ($next === null || $kind($name) === 'trunk') {
                continue;
            }

            match ($kind($name).' '.$kind($next)) {
                'port panel' => PatchCordFactory::between($this->panelPort($next), $this->ports[$name]),
                'panel port' => PatchCordFactory::between($this->panelPort($name), $this->ports[$next]),
                'port jack' => JackCordFactory::between($this->jack($next), $this->ports[$name]),
                'jack port' => JackCordFactory::between($this->jack($name), $this->ports[$next]),
                'panel jack' => $this->jack($next)->update(['patch_panel_port_id' => $this->panelPort($name)->id]),
                'jack panel' => $this->jack($name)->update(['patch_panel_port_id' => $this->panelPort($next)->id]),
                'panel panel' => PanelCordFactory::between($this->panelPort($name), $this->panelPort($next)),
                'panel trunk' => $this->trunk($next, $name, $elements[$index + 2]),
                default => $this->fail("Nothing joins {$name} to {$next}."),
            };
        }
    }

    /**
     * How a cabling is written in a page: without its two ports.
     *
     * @param  list<string>  $elements
     */
    private static function written(array $elements): string
    {
        return implode(' › ', array_slice($elements, 1, -1));
    }

    private function map(): CablingMap
    {
        return app(CabledPaths::class)->of([$this->office->id]);
    }

    private function link(Link $link): Link
    {
        return Link::query()->with('ends.port.device')->findOrFail($link->id);
    }

    private function port(string $name): Port
    {
        return Port::query()->with(['device', 'linkEnd'])->findOrFail($this->ports[$name]->id);
    }

    /**
     * @param  list<array{kind: string, reason: string, action?: array<string, int|string>}>  $deviations
     * @return list<string>
     */
    private static function reasons(array $deviations): array
    {
        return array_column($deviations, 'reason');
    }

    // --- The table: every state of a link on every cabling ------------------------------

    /**
     * @param  list<string>  $elements
     */
    #[DataProvider('cablings')]
    public function test_the_cabling_of_a_link_is_its_path_whichever_port_it_starts_from(array $elements): void
    {
        $this->cable($elements);

        foreach ([['sw-a 1', 'sw-b 1'], ['sw-b 1', 'sw-a 1']] as [$first, $second]) {
            foreach ([Status::Active, Status::Planned] as $status) {
                Link::query()->delete();
                $link = LinkFactory::between($this->ports[$first], $this->ports[$second], ['status' => $status]);

                $map = $this->map();

                $this->assertSame(self::written($elements), $map->throughOf($this->link($link)));
                $this->assertSame(array_slice($elements, 1, -1), array_column($map->paths()[$link->id]['steps'], 'name'));
                $this->assertSame($this->ports['sw-a 1']->id, $map->paths()[$link->id]['port_id']);

                // Nothing differs, wherever it is looked at from.
                $this->assertSame([], $map->ofLink($this->link($link)));
                $this->assertSame([], [...$map->ofPort($this->port('sw-a 1')), ...$map->ofPort($this->port('sw-b 1'))]);
                $this->assertSame([], array_merge(...array_map(fn (Jack $jack): array => $map->ofJack($jack), array_values($this->jacks))));
                $this->assertCount(1, $map->pairs());
            }
        }
    }

    /**
     * @param  list<string>  $elements
     */
    #[DataProvider('cablings')]
    public function test_a_cabling_without_a_link_is_told_on_both_ports_and_on_its_jacks_with_the_link_to_create(array $elements): void
    {
        $this->cable($elements);

        $expected = [[
            'kind' => 'cabling_without_link',
            'reason' => 'sw-a 1 et sw-b 1 sont câblés par '.self::written($elements).', sans liaison',
            'action' => [
                'type' => 'create_link',
                'device' => $this->ports['sw-a 1']->device_id, 'port' => $this->ports['sw-a 1']->id,
                'opposite_device' => $this->ports['sw-b 1']->device_id, 'opposite_port' => $this->ports['sw-b 1']->id,
            ],
        ]];

        $map = $this->map();

        $this->assertSame($expected, $map->ofPort($this->port('sw-a 1')));
        $this->assertSame($expected, $map->ofPort($this->port('sw-b 1')));

        foreach ($this->jacks as $jack) {
            $this->assertSame($expected, $map->ofJack($jack));
        }
    }

    /**
     * @param  list<string>  $elements
     */
    #[DataProvider('cablings')]
    public function test_a_retired_link_whose_cabling_is_still_there_is_a_deviation(array $elements): void
    {
        $this->cable($elements);
        $link = LinkFactory::between($this->ports['sw-b 1'], $this->ports['sw-a 1'], ['status' => Status::Retired]);

        $map = $this->map();

        $this->assertSame(['sw-a 1 et sw-b 1 sont encore câblés par '.self::written($elements).' ; leur liaison est retirée'], self::reasons($map->ofLink($this->link($link))));
        $this->assertNull($map->throughOf($this->link($link)));
        $this->assertSame([], $map->ofPort($this->port('sw-a 1')));
    }

    /**
     * @param  list<string>  $elements
     */
    #[DataProvider('cablings')]
    public function test_a_link_to_another_port_than_the_one_cabled_is_contradicted(array $elements): void
    {
        $this->cable($elements);
        $link = LinkFactory::between($this->ports['sw-c 1'], $this->ports['sw-a 1']);

        $map = $this->map();

        $this->assertSame(['Le câblage de sw-a 1 mène à sw-b 1 ; la liaison, à sw-c 1'], self::reasons($map->ofLink($this->link($link))));
        $this->assertSame([], $map->paths());
        $this->assertSame([], $map->ofPort($this->port('sw-b 1')));
    }

    /**
     * @param  list<string>  $elements
     */
    #[DataProvider('cablings')]
    public function test_anything_retired_on_the_way_cuts_the_path_for_both_ports(array $elements): void
    {
        $this->cable($elements);
        $link = LinkFactory::between($this->ports['sw-a 1'], $this->ports['sw-b 1']);

        $models = [$this->ports['sw-a 1']->device, $this->ports['sw-b 1']->device];

        foreach ($elements as $name) {
            if (isset($this->trunks[$name]) || isset($this->jacks[$name])) {
                $models[] = $this->trunks[$name] ?? $this->jacks[$name];
            } elseif (str_starts_with($name, 'PB-')) {
                $models[] = $this->panels[explode(' ', $name)[0]];
            }
        }

        foreach ($models as $model) {
            $model->refresh()->update(['status' => Status::Retired]);

            $map = $this->map();

            // Neither a path, nor anything expected of a jack or of a panel
            // before it: it is cut, not stopped.
            $this->assertSame([], $map->pairs(), $model::class);
            $this->assertNull($map->throughOf($this->link($link)));
            $this->assertSame([], $map->ofLink($this->link($link)));

            $model->update(['status' => Status::Planned]);
        }

        // Planned, they are all in the path.
        $this->assertSame(self::written($elements), $this->map()->throughOf($this->link($link)));
    }

    // --- A path that stops at the front of a panel --------------------------------------

    public function test_a_trunk_that_is_not_patched_at_its_other_end_is_a_deviation_of_a_linked_port_only(): void
    {
        $this->cable(['sw-a 1', 'PB-A 3', 'R-01', 'PB-B 3']);

        // Without a link, a port of a trunk that is not patched is a normal
        // state.
        $map = $this->map();

        $this->assertSame([[], [], []], [$map->unpatched(), $map->ofPort($this->port('sw-a 1')), $map->ofPanelPort($this->panelPort('PB-B 3'))]);

        $link = LinkFactory::between($this->ports['sw-b 1'], $this->ports['sw-a 1']);

        $expected = [[
            'kind' => 'linked_without_patch',
            'reason' => "sw-a 1 est relié à sw-b 1 ; son câblage s'arrête à PB-B 3, non brassé",
            'action' => [
                'type' => 'patch', 'panel' => $this->panels['PB-B']->id, 'panel_port' => $this->panelPort('PB-B 3')->id,
                'device' => $this->ports['sw-b 1']->device_id, 'port' => $this->ports['sw-b 1']->id,
            ],
        ]];

        $map = $this->map();

        // On the port, on the link and on the port of the panel where it
        // stops; not on the port in front, which is patched nowhere.
        $this->assertSame($expected, $map->ofPort($this->port('sw-a 1')));
        $this->assertSame($expected, $map->ofLink($this->link($link)));
        $this->assertSame($expected, $map->ofPanelPort($this->panelPort('PB-B 3')));
        $this->assertSame([], [...$map->ofPort($this->port('sw-b 1')), ...$map->ofPanelPort($this->panelPort('PB-A 3'))]);

        // A retired link expects nothing.
        $link->update(['status' => Status::Retired]);

        $this->assertSame([], $this->map()->unpatched());
    }

    public function test_the_port_in_front_is_offered_to_be_patched_only_when_it_can(): void
    {
        $this->cable(['sw-a 1', 'PB-A 3', 'R-01', 'PB-B 3']);

        $action = function (string $opposite): ?string {
            Link::query()->delete();
            LinkFactory::between($this->ports['sw-a 1'], $this->ports[$opposite]);

            $found = $this->map()->ofPort($this->port('sw-a 1'));

            // The deviation is there whatever can be done about it.
            $this->assertSame(['linked_without_patch'], array_column($found, 'kind'));

            return $found[0]['action']['type'] ?? null;
        };

        $this->assertSame('patch', $action('sw-b 1'));

        // On another site, on a device that is retired, or with a connector
        // already: patched, or plugged into a jack.
        $this->device('sw-ailleurs', site: Site::factory()->create(['name' => 'Atelier']));
        $this->device('sw-ancien')->update(['status' => Status::Retired]);
        $this->cable(['sw-b 2', 'PB-D 8']);
        $this->cable(['J.07', 'sw-b 3']);

        foreach (['sw-ailleurs 1', 'sw-ancien 1', 'sw-b 2', 'sw-b 3'] as $name) {
            $this->assertNull($action($name), $name);
        }
    }

    public function test_patch_from_the_deviation_lays_the_cord_and_the_deviation_is_gone(): void
    {
        $this->cable(['sw-a 1', 'PB-A 3', 'R-01', 'PB-B 3']);
        $link = LinkFactory::between($this->ports['sw-a 1'], $this->ports['sw-b 1']);

        $action = $this->map()->ofLink($this->link($link))[0]['action'] ?? [];
        $payload = ['panel_port_ids' => [$action['panel_port'] ?? null], 'device_id' => $action['device'] ?? null, 'port_id' => $action['port'] ?? null];

        $this->actingAs($this->reader())->post(route('patch-cords.store', $action['panel'] ?? 0), $payload)->assertForbidden();

        $this->actingAs($this->editor())
            ->post(route('patch-cords.store', $action['panel'] ?? 0), $payload)
            ->assertSessionHasNoErrors();

        $this->assertSame(1, $this->countEntries(ActivityEvent::PatchCordCreated));
        $this->assertSame([], $this->map()->ofLink($this->link($link)));
        $this->assertSame('PB-A 3 › R-01 › PB-B 3', $this->map()->throughOf($this->link($link)));

        // Asked again from a page left open: the server checks, and refuses.
        $this->assertRefused($this->actingAs($this->editor())->post(route('patch-cords.store', $action['panel'] ?? 0), $payload), 'panel_port_ids', "PB-B 3 est brassé vers sw-b 1 : débrassez-le d'abord.");
    }

    public function test_a_port_plugged_into_a_jack_whose_panel_is_not_patched_is_told_the_same_way(): void
    {
        $this->cable(['sw-a 1', 'J.01', 'PB-A 1']);
        LinkFactory::between($this->ports['sw-a 1'], $this->ports['sw-b 1']);

        $this->assertSame(["sw-a 1 est relié à sw-b 1 ; son câblage s'arrête à PB-A 1, non brassé"], self::reasons($this->map()->ofPort($this->port('sw-a 1'))));
    }

    // --- A path that stops elsewhere --------------------------------------------------------

    public function test_a_path_that_stops_at_a_jack_at_the_end_of_a_trunk_offers_to_plug_the_port_in_front(): void
    {
        $this->cable(['sw-a 1', 'PB-A 2', 'R-01', 'PB-B 2', 'PB-B 8', 'J.08']);
        $link = LinkFactory::between($this->ports['sw-a 1'], $this->ports['sw-b 1']);

        $expected = [[
            'kind' => 'linked_without_plug',
            'reason' => "sw-a 1 est relié à sw-b 1 et brassé vers J.08, où rien n'est branché",
            'action' => ['type' => 'plug', 'jack' => $this->jacks['J.08']->id, 'port' => $this->ports['sw-b 1']->id],
        ]];

        $map = $this->map();

        $this->assertSame($expected, $map->ofPort($this->port('sw-a 1')));
        $this->assertSame($expected, $map->ofJack($this->jacks['J.08']));
        $this->assertSame($expected, $map->ofLink($this->link($link)));

        // Without a link, what is plugged there by its address is cabled to
        // the port.
        $link->delete();
        $printer = Device::factory()->create(['site_id' => $this->office->id, 'name' => 'imp-1', 'type' => DeviceType::Printer]);
        IpAddress::factory()->create(['subnet_id' => $this->subnet('10.10.10.0/24')->id, 'address' => '10.10.10.9', 'jack_id' => $this->jacks['J.08']->id, 'device_id' => $printer->id]);

        $addressed = $this->map()->addressed();

        $this->assertSame([[$this->ports['sw-a 1']->id, 'PB-A 2 › R-01 › PB-B 2 › PB-B 8 › J.08', ['imp-1']]], array_map(
            fn (array $one): array => [$one['port']->id, $one['path']->through(), array_map(fn (Device $device): string => $device->name, $one['devices'])],
            $addressed,
        ));
    }

    public function test_a_path_that_stops_at_the_back_of_a_panel_tells_nothing(): void
    {
        $this->cable(['sw-a 1', 'PB-A 3', 'R-01', 'PB-B 3', 'PB-C 3']);
        LinkFactory::between($this->ports['sw-a 1'], $this->ports['sw-b 1']);

        $map = $this->map();

        $this->assertSame([CabledPath::BACK, 'PB-A 3 › R-01 › PB-B 3 › PB-C 3'], [$map->fromPort($this->port('sw-a 1'))?->end, $map->fromPort($this->port('sw-a 1'))?->through()]);
        $this->assertSame([[], [], [], []], [$map->pairs(), $map->unplugged(), $map->unpatched(), $map->ofPort($this->port('sw-a 1'))]);
    }

    // --- Loops -------------------------------------------------------------------------------

    public function test_trunks_and_cords_that_come_back_on_themselves_are_a_loop_and_no_cabling(): void
    {
        $this->cable(['PB-B 3', 'R-01', 'PB-C 7']);
        PanelCordFactory::between($this->panelPort('PB-C 7'), $this->panelPort('PB-B 3'));

        $map = $this->map();
        $expected = [['kind' => 'cabling_loop', 'reason' => 'Le câblage de PB-B 3 revient sur lui-même par R-01 et PB-C 7']];

        // The same words on the two panels and on the trunk.
        $this->assertCount(1, $map->loops());
        $this->assertSame($expected, $map->ofPanelPort($this->panelPort('PB-B 3')));
        $this->assertSame($expected, $map->ofPanelPort($this->panelPort('PB-C 7')));
        $this->assertSame($expected, $map->ofTrunkLink($this->trunks['R-01']->links()->sole()));
        $this->assertSame([[], [], []], [$map->pairs(), $map->unpatched(), $map->ofPanelPort($this->panelPort('PB-B 4'))]);

        // On the pages of both.
        $this->actingAs($this->reader())->get(route('trunks.show', $this->trunks['R-01']))->assertInertia(fn (Assert $page) => $page->where('links.0.deviations', $expected));
        $this->actingAs($this->reader())->get(route('patch-panels.show', $this->panels['PB-C']))->assertInertia(fn (Assert $page) => $page->where('ports.6.deviations', $expected));

        // What is retired opens it.
        $this->trunks['R-01']->update(['status' => Status::Retired]);

        $this->assertSame([], $this->map()->loops());
    }

    public function test_a_loop_of_several_trunks_is_told_once_beside_the_paths_that_are_not(): void
    {
        // PB-A and PB-B joined by two links of R-01, the ports of each
        // joined to each other; and a path that goes through the same trunk.
        $this->cable(['PB-A 1', 'R-01', 'PB-B 1', 'PB-B 2', 'R-01', 'PB-A 2']);
        PanelCordFactory::between($this->panelPort('PB-A 2'), $this->panelPort('PB-A 1'));
        $this->cable(['sw-a 1', 'PB-A 5', 'R-01', 'PB-B 5', 'sw-b 1']);

        $map = $this->map();

        $this->assertSame(['PB-A 1 › R-01 › PB-B 1 › PB-B 2 › R-01 › PB-A 2'], array_map(fn (CabledPath $loop): string => $loop->through(), $map->loops()));
        $this->assertSame(['Le câblage de PB-A 1 revient sur lui-même par R-01, PB-B 1, PB-B 2, R-01 et PB-A 2'], self::reasons($map->ofPanelPort($this->panelPort('PB-B 2'))));
        $this->assertCount(1, $map->pairs());
        $this->assertSame([], $map->ofPanelPort($this->panelPort('PB-A 5')));
    }

    // --- The medium of a link and of its trunks -------------------------------------------------

    public function test_a_link_that_goes_through_a_trunk_of_another_medium_is_a_deviation_one_per_trunk(): void
    {
        $this->cable(['sw-a 1', 'PB-A 3', 'R-01', 'PB-B 3', 'PB-B 4', 'R-02', 'PB-D 4', 'sw-b 1']);
        $link = LinkFactory::between($this->ports['sw-a 1'], $this->ports['sw-b 1']);

        $told = function (?LinkMedium $medium, LinkMedium $first, LinkMedium $second) use ($link): array {
            $link->update(['medium' => $medium, 'grade' => null]);
            $this->trunks['R-01']->update(['medium' => $first, 'grade' => null]);
            $this->trunks['R-02']->update(['medium' => $second, 'grade' => null]);

            $map = $this->map();
            $found = $map->ofLink($this->link($link));

            // Each trunk tells the one that is about it.
            $this->assertSame($found, [
                ...$map->ofTrunkLink($this->trunks['R-01']->links()->sole()),
                ...$map->ofTrunkLink($this->trunks['R-02']->links()->sole()),
            ]);

            return self::reasons($found);
        };

        [$copper, $multi, $single] = [LinkMedium::Copper, LinkMedium::FiberMultimode, LinkMedium::FiberSinglemode];

        // The same medium all along, or one that is not known.
        foreach ([$copper, $multi, $single] as $medium) {
            $this->assertSame([], $told($medium, $medium, $medium));
        }

        $this->assertSame([], $told(null, $copper, $single));
        $this->assertSame([], $told(LinkMedium::Other, $copper, $single));

        // Copper through a fibre, one kind of fibre through the other.
        $this->assertSame(['Liaison en cuivre, rocade R-01 en fibre multimode'], $told($copper, $multi, $copper));
        $this->assertSame(['Liaison en fibre monomode, rocade R-01 en fibre multimode'], $told($single, $multi, $single));
        $this->assertSame(['Liaison en fibre multimode, rocade R-02 en fibre monomode'], $told($multi, $multi, $single));
        $this->assertSame(['Liaison en fibre multimode, rocade R-01 en cuivre', 'Liaison en fibre multimode, rocade R-02 en fibre monomode'], $told($multi, $copper, $single));

        // A DAC or an AOC goes through no trunk, whatever it is made of.
        $this->assertSame(['Liaison DAC par la rocade R-01', 'Liaison DAC par la rocade R-02'], $told(LinkMedium::Dac, $copper, $multi));
        $this->assertSame(['Liaison AOC par la rocade R-01', 'Liaison AOC par la rocade R-02'], $told(LinkMedium::Aoc, $multi, $multi));
    }

    public function test_the_same_trunk_crossed_twice_is_told_once_and_another_grade_is_no_deviation(): void
    {
        $this->cable(['sw-a 1', 'PB-A 3', 'R-01', 'PB-B 3', 'PB-B 4', 'R-01', 'PB-A 4', 'sw-b 1']);
        $link = LinkFactory::between($this->ports['sw-a 1'], $this->ports['sw-b 1'], ['medium' => LinkMedium::FiberMultimode, 'grade' => CableGrade::Om4]);

        $this->assertSame(['Liaison en fibre multimode, rocade R-01 en cuivre'], self::reasons($this->map()->ofLink($this->link($link))));

        // The grade of the trunk is shown with the path, and compared with
        // nothing.
        $this->trunks['R-01']->update(['medium' => LinkMedium::FiberMultimode, 'grade' => CableGrade::Om2]);

        $map = $this->map();

        $this->assertSame([], $map->ofLink($this->link($link)));
        $this->assertSame('Fibre multimode OM2', $map->paths()[$link->id]['steps'][1]['medium'] ?? null);
    }

    // --- An aggregated link -------------------------------------------------------------------------

    public function test_each_link_of_an_aggregated_link_has_its_own_path(): void
    {
        $near = PortAggregate::factory()->create(['device_id' => $this->ports['sw-a 1']->device_id, 'name' => 'Po1']);
        $far = PortAggregate::factory()->create(['device_id' => $this->ports['sw-b 1']->device_id, 'name' => 'Po1']);
        $links = [];

        foreach ([1, 2] as $number) {
            $this->ports["sw-a {$number}"]->update(['port_aggregate_id' => $near->id]);
            $this->ports["sw-b {$number}"]->update(['port_aggregate_id' => $far->id]);
            $this->cable(["sw-a {$number}", "PB-A {$number}", 'R-01', "PB-B {$number}", "sw-b {$number}"]);
            $links[$number] = LinkFactory::between($this->ports["sw-a {$number}"], $this->ports["sw-b {$number}"])->id;
        }

        $map = $this->map();

        $this->assertSame(
            [$links[1] => ['PB-A 1', 'R-01', 'PB-B 1'], $links[2] => ['PB-A 2', 'R-01', 'PB-B 2']],
            array_map(fn (array $path): array => array_column($path['steps'], 'name'), $map->paths()),
        );
    }

    // --- The addresses plugged into a jack ---------------------------------------------------------------

    public function test_the_address_of_a_jack_is_compared_with_the_port_at_the_end_of_its_whole_path(): void
    {
        $offices = Vlan::factory()->create(['site_id' => $this->office->id, 'vid' => 10]);
        $voice = Vlan::factory()->create(['site_id' => $this->office->id, 'vid' => 30]);
        $subnet = $this->subnet('10.10.10.0/24', ['site_id' => $this->office->id, 'vlan_id' => $offices->id]);

        $this->cable(['sw-a 1', 'PB-A 2', 'R-01', 'PB-B 2', 'PB-B 8', 'J.08']);
        IpAddress::factory()->create(['subnet_id' => $subnet->id, 'address' => '10.10.10.53', 'jack_id' => $this->jacks['J.08']->id]);

        $port = $this->ports['sw-a 1'];
        $port->update(['mode' => PortMode::Access]);
        $carried = PortVlan::factory()->create(['port_id' => $port->id, 'vlan_id' => $voice->id, 'tagged' => false]);

        // What each page tells of the jack: its list, the subnet of the
        // address, the panel of the jack, the device of the port.
        $told = function () use ($subnet, $port): array {
            $found = [];

            foreach ([
                'jacks' => [route('jacks.index'), fn (array $props): array => $props['jacks'][0]['deviations']],
                'subnet' => [route('subnets.show', $subnet), fn (array $props): array => $props['addresses'][0]['deviations']],
                'panel' => [route('patch-panels.show', $this->panels['PB-B']), fn (array $props): array => $props['ports'][7]['deviations']],
                'device' => [route('devices.show', $port->device_id), fn (array $props): array => $props['ports'][0]['deviations']],
            ] as $name => [$url, $read]) {
                $this->actingAs($this->reader())->get($url)->assertOk()->assertInertia(function (Assert $page) use (&$found, $name, $read): void {
                    $found[$name] = self::reasons($read($page->toArray()['props']));
                });
            }

            return $found;
        };

        $reason = 'sw-a 1 en accès VLAN 30, adresse 10.10.10.53 du VLAN 10';

        $this->assertSame(['jacks' => [$reason], 'subnet' => [$reason], 'panel' => [$reason], 'device' => [$reason]], $told());

        // On the right VLAN, nothing differs: the jack is patched, at the
        // end of a trunk.
        $carried->update(['vlan_id' => $offices->id]);

        $this->assertSame(['jacks' => [], 'subnet' => [], 'panel' => [], 'device' => []], $told());

        // Cut before it reaches a port, the jack is not patched any more.
        $this->trunks['R-01']->update(['status' => Status::Retired]);

        $this->assertSame(['jacks' => ['Prise J.08 non brassée'], 'subnet' => ['Prise J.08 non brassée'], 'panel' => ['Prise J.08 non brassée'], 'device' => []], $told());
    }

    public function test_the_path_of_a_jack_goes_on_through_the_panels_and_says_where_it_stops(): void
    {
        $path = function (string $label): array {
            $found = [];

            $this->actingAs($this->reader())->get(route('jacks.index'))->assertInertia(function (Assert $page) use (&$found, $label): void {
                $found = array_column($page->toArray()['props']['jacks'], 'path', 'label')[$label];
            });

            return $found;
        };

        $this->cable(['sw-a 1', 'PB-A 2', 'R-01', 'PB-B 2', 'PB-B 8', 'J.08']);

        $whole = $path('J.08');

        $this->assertSame(['PB-B 8', ['PB-B 2', 'R-01', 'PB-A 2'], 'sw-a', '1', null], [
            $whole['panel_port']['name'], array_column($whole['via'] ?? [], 'name'), $whole['device']['name'], $whole['port']['name'], $whole['stop'] ?? null,
        ]);
        $this->assertSame('Bâtiment principal › 1er étage › Local technique', $whole['via'][0]['place']);

        // Where it stops: the front of the last port, without more words;
        // the back of a panel; another jack; something retired.
        PatchCord::query()->delete();
        $this->assertSame([null, null], [$path('J.08')['device'], $path('J.08')['stop'] ?? null]);

        $this->cable(['J.01', 'PB-C 1', 'PB-D 1']);
        $this->assertSame(['reason' => 'back', 'name' => null], $path('J.01')['stop'] ?? null);

        $this->cable(['PB-D 1', 'J.02']);
        $this->assertSame(['reason' => 'jack', 'name' => null], $path('J.01')['stop'] ?? null);

        $this->trunks['R-01']->update(['status' => Status::Retired]);
        $this->assertSame(['reason' => 'retired', 'name' => 'R-01'], $path('J.08')['stop'] ?? null);
    }

    // --- Pages ----------------------------------------------------------------------------------------------

    public function test_the_pages_show_the_whole_path_with_each_of_its_steps(): void
    {
        $this->cable(['sw-a 1', 'PB-A 3', 'R-01', 'PB-B 3', 'sw-b 1']);
        $link = LinkFactory::between($this->ports['sw-b 1'], $this->ports['sw-a 1']);
        $place = 'Bâtiment principal › 1er étage › Local technique';

        $steps = [
            ['type' => 'panel_port', 'id' => $this->panelPort('PB-A 3')->id, 'name' => 'PB-A 3', 'panel_id' => $this->panels['PB-A']->id, 'place' => $place],
            ['type' => 'trunk', 'id' => $this->trunks['R-01']->id, 'name' => 'R-01', 'medium' => 'Cuivre', 'places' => [$place, $place]],
            ['type' => 'panel_port', 'id' => $this->panelPort('PB-B 3')->id, 'name' => 'PB-B 3', 'panel_id' => $this->panels['PB-B']->id, 'place' => $place],
        ];

        $this->actingAs($this->reader())
            ->get(route('links.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('links.0.links.0.id', $link->id)
                ->where('links.0.links.0.path.jack', null)
                ->where('links.0.links.0.path.steps', $steps));

        $this->actingAs($this->reader())
            ->get(route('devices.show', $this->ports['sw-a 1']->device_id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('links.0.links.0.path.steps', $steps)
                ->where('ports.0.path', $steps)
                ->missing('ports.1.path'));

        $this->actingAs($this->reader())
            ->get(route('trunks.show', $this->trunks['R-01']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('links.0.path.from', ['device' => ['id' => $this->ports['sw-a 1']->device_id, 'name' => 'sw-a'], 'port' => ['id' => $this->ports['sw-a 1']->id, 'name' => '1']])
                ->where('links.0.path.steps', $steps)
                ->where('links.0.path.to.device.name', 'sw-b')
                ->where('links.0.deviations', []));
    }

    // --- The physical diagram -----------------------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function diagram(): array
    {
        return app(PhysicalDiagram::class)->of($this->office);
    }

    /**
     * A connection read back from the lines drawn, as a cabling is written:
     * from a port, each line by what names it, each panel by its port.
     *
     * @param  array<string, mixed>  $diagram
     * @return array{0: list<string>, 1: list<string>, 2: bool} The elements, the kinds of the lines, and whether every line is read from this port on.
     */
    private function readBack(array $diagram, string $connection, string $from): array
    {
        $lines = array_filter($diagram['links'], fn (array $line): bool => $line['connection'] === $connection);
        $names = [];

        foreach ($diagram['panels'] as $panel) {
            foreach ($panel['ports'] as $port) {
                $names[$port['key']] = $panel['name'].' '.$port['name'];
            }
        }

        foreach ($this->ports as $name => $port) {
            $names['port-'.$port->id] = $name;
        }

        $elements = [$from];
        $kinds = [];
        $downwards = true;
        $at = 'port-'.$this->ports[$from]->id;

        while ($lines !== []) {
            $index = array_find_key($lines, fn (array $line): bool => in_array($at, [$line['source_port'], $line['target_port']], true));

            $this->assertNotNull($index, "No line goes on from {$names[$at]}.");

            $line = $lines[$index];
            unset($lines[$index]);

            $downwards = $downwards && $line['source_port'] === $at;
            $at = $line['source_port'] === $at ? $line['target_port'] : $line['source_port'];
            $kinds[] = $line['segment'];
            $name = $line['trunk']['name'] ?? $line['jack'];

            // The jack is named before or after its panel, as it is gone
            // through.
            array_push($elements, ...($name === null ? [] : [$name]), ...[$names[$at]]);
        }

        return [$elements, $kinds, $downwards];
    }

    /**
     * @param  list<string>  $elements
     */
    #[DataProvider('cablings')]
    public function test_the_diagram_draws_one_line_per_element_of_the_path_and_every_panel_it_goes_through(array $elements): void
    {
        $this->cable($elements);
        $link = LinkFactory::between($this->ports['sw-b 1'], $this->ports['sw-a 1']);

        $diagram = $this->diagram();
        [$read, $kinds, $downwards] = $this->readBack($diagram, 'link-'.$link->id, 'sw-a 1');

        // Read back, the lines are the cabling, from top to bottom.
        $this->assertSame($elements, $read);
        $this->assertTrue($downwards);
        $this->assertCount(count($kinds), $diagram['links']);
        $this->assertSame(count(array_unique(array_column($diagram['links'], 'key'))), count($diagram['links']));

        // Every panel it goes through, with the ports used alone, in the
        // frame of its room.
        $ports = [];

        foreach ($elements as $element) {
            if (str_starts_with($element, 'PB-')) {
                [$panel, $number] = explode(' ', $element);
                $ports[$panel][] = $number;
            }
        }

        foreach ($ports as &$numbers) {
            sort($numbers);
        }

        ksort($ports);

        $this->assertSame($ports, array_map(fn (array $panel): array => array_column($panel['ports'], 'name'), array_column($diagram['panels'], null, 'name')));
        $this->assertSame(['room-'.$this->rack->id], array_values(array_unique(array_column($diagram['panels'], 'place'))));

        // One link, nothing that differs, and each line tells the whole
        // path.
        $this->assertSame([1, 0], [$diagram['summary']['links'], $diagram['summary']['deviations']]);
        $this->assertSame([self::written($elements)], array_values(array_unique(array_column($diagram['links'], 'through'))));

        // From a device that stands higher, it is read the other way.
        Device::query()->whereKey($this->ports['sw-b 1']->device_id)->update(['type' => DeviceType::Firewall->value]);

        [$read, $reversed, $downwards] = $this->readBack($this->diagram(), 'link-'.$link->id, 'sw-b 1');

        $this->assertSame(array_reverse($elements), $read);
        $this->assertSame(array_reverse($kinds), $reversed);
        $this->assertTrue($downwards);
    }

    public function test_the_line_of_a_trunk_tells_its_name_and_its_cable_whatever_the_link(): void
    {
        $this->cable(['sw-a 1', 'PB-A 3', 'R-01', 'PB-B 3', 'PB-C 7', 'R-02', 'PB-D 5', 'sw-b 1']);
        $link = LinkFactory::between($this->ports['sw-a 1'], $this->ports['sw-b 1'], ['medium' => null]);

        PatchPanel::query()->whereKey([$this->panels['PB-A']->id, $this->panels['PB-B']->id])->update(['connector' => PanelConnector::Other->value]);
        $this->trunks['R-01']->update(['medium' => LinkMedium::FiberMultimode, 'grade' => CableGrade::Om4, 'status' => Status::Planned]);

        $lines = array_column($this->diagram()['links'], null, 'key');
        $key = 'link-'.$link->id;
        $trunks = array_values(array_filter($lines, fn (array $line): bool => $line['segment'] === 'trunk'));
        $cord = array_find($lines, fn (array $line): bool => $line['segment'] === 'panel_cord');

        $this->assertSame([
            [['id' => $this->trunks['R-01']->id, 'name' => 'R-01', 'medium_label' => 'Fibre multimode OM4'], true, true],
            [['id' => $this->trunks['R-02']->id, 'name' => 'R-02', 'medium_label' => 'Cuivre'], false, false],
        ], array_map(fn (array $line): array => [$line['trunk'], $line['fibre'], $line['planned']], $trunks));

        // The cords are drawn as the link is, and name nothing.
        foreach ([$lines[$key.'-rack'], $lines[$key.'-rack-2'], $cord] as $line) {
            $this->assertSame([false, false, null, false], [$line['fibre'], $line['planned'], $line['jack'], isset($line['trunk'])]);
        }
    }

    public function test_each_deviation_of_a_path_is_drawn_on_what_it_is_about(): void
    {
        $other = Room::factory()->technical()->create(['floor_id' => $this->floor->id, 'name' => 'Placard']);
        $this->panels['PB-C']->update(['room_id' => $other->id]);

        $this->cable(['sw-a 1', 'PB-A 3', 'R-01', 'PB-B 3', 'PB-C 7', 'R-02', 'PB-D 5', 'sw-b 1']);
        $this->trunks['R-02']->update(['medium' => LinkMedium::FiberMultimode]);
        $link = LinkFactory::between($this->ports['sw-a 1'], $this->ports['sw-b 1'], ['medium' => LinkMedium::Copper]);

        $diagram = $this->diagram();
        $told = [];

        foreach ($diagram['links'] as $line) {
            $told[$line['trunk']['name'] ?? $line['segment']] = [...$told[$line['trunk']['name'] ?? $line['segment']] ?? [], ...self::reasons($line['deviations'])];
        }

        $this->assertSame([], $told['rack']);
        $this->assertSame([], $told['R-01']);
        $this->assertSame(['PB-B dans Local technique, PB-C dans Placard'], $told['panel_cord']);
        $this->assertSame([
            'R-02 en fibre multimode, PB-C en RJ45',
            'R-02 en fibre multimode, PB-D en RJ45',
            'Liaison en cuivre, rocade R-02 en fibre multimode',
        ], $told['R-02']);
        $this->assertSame(4, $diagram['summary']['deviations']);

        // A second link through the same trunk: what the trunk tells of its
        // panels is drawn on both lines, and counted once.
        $this->cable(['sw-a 2', 'PB-C 8', 'R-02', 'PB-D 6', 'sw-b 2']);
        LinkFactory::between($this->ports['sw-a 2'], $this->ports['sw-b 2']);

        $diagram = $this->diagram();

        $this->assertCount(2, array_filter($diagram['links'], fn (array $line): bool => in_array('R-02 en fibre multimode, PB-C en RJ45', self::reasons($line['deviations']), true)));
        $this->assertSame(4, $diagram['summary']['deviations']);

        // Without the link, its cabling: on the first cord, with the link to
        // create.
        $link->delete();

        $lines = array_column($this->diagram()['links'], null, 'key');
        $key = 'cabling-port-'.$this->panelPort('PB-A 3')->id;

        $this->assertSame(['sw-a 1 et sw-b 1 sont câblés par PB-A 3 › R-01 › PB-B 3 › PB-C 7 › R-02 › PB-D 5, sans liaison'], self::reasons($lines[$key.'-rack']['deviations']));
        $this->assertSame([], $lines[$key.'-rack-2']['deviations']);
    }

    public function test_the_cabling_of_two_jacks_tells_its_deviation_on_the_cord_that_joins_them(): void
    {
        $this->cable(['sw-a 1', 'J.01', 'PB-A 5', 'PB-A 6', 'J.02', 'sw-b 1']);

        $lines = $this->diagram()['links'];

        $this->assertSame(['office', 'office', 'panel_cord'], collect($lines)->pluck('segment')->sort()->values()->all());

        foreach ($lines as $line) {
            $this->assertSame($line['segment'] === 'panel_cord' ? ['cabling_without_link'] : [], array_column($line['deviations'], 'kind'));
        }
    }

    public function test_a_link_contradicted_through_a_trunk_keeps_its_direct_line_and_what_stops_is_not_drawn(): void
    {
        $this->cable(['sw-a 1', 'PB-A 3', 'R-01', 'PB-B 3', 'sw-b 1']);
        $link = LinkFactory::between($this->ports['sw-a 1'], $this->ports['sw-c 1']);

        $diagram = $this->diagram();
        $direct = collect($diagram['links'])->firstWhere('key', 'link-'.$link->id);

        $this->assertSame('direct', $direct['segment'] ?? null);
        $this->assertSame(['sw-a 1', 'PB-A 3', 'R-01', 'PB-B 3', 'sw-b 1'], $this->readBack($diagram, 'cabling-port-'.$this->panelPort('PB-A 3')->id, 'sw-a 1')[0]);
        $this->assertSame(1, $diagram['summary']['deviations']);

        // Not patched at its other end: the link alone, which says so.
        PatchCord::query()->where('port_id', $this->ports['sw-b 1']->id)->delete();

        $diagram = $this->diagram();

        $this->assertSame(['direct'], array_column($diagram['links'], 'segment'));
        $this->assertSame(['linked_without_patch'], array_column($diagram['links'][0]['deviations'], 'kind'));
        $this->assertSame([], $diagram['panels']);

        // Retired, the trunk cuts the path: nothing to tell.
        $this->trunks['R-01']->update(['status' => Status::Retired]);

        $diagram = $this->diagram();

        $this->assertSame([['direct'], [], 0], [array_column($diagram['links'], 'segment'), $diagram['panels'], $diagram['summary']['deviations']]);
    }

    public function test_the_devices_cabled_by_their_address_at_the_end_of_a_trunk_are_drawn_at_its_end(): void
    {
        $this->cable(['sw-a 1', 'PB-A 2', 'R-01', 'PB-B 2', 'PB-B 8', 'J.08']);

        $subnet = $this->subnet('10.10.10.0/24', ['site_id' => $this->office->id]);
        $printers = [];

        foreach (['imp-1', 'imp-2'] as $index => $name) {
            $printers[$name] = Device::factory()->create(['site_id' => $this->office->id, 'name' => $name, 'type' => DeviceType::Printer]);
            IpAddress::factory()->create(['subnet_id' => $subnet->id, 'address' => '10.10.10.'.(20 + $index), 'jack_id' => $this->jacks['J.08']->id, 'device_id' => $printers[$name]->id]);
        }

        $lines = array_column($this->diagram()['links'], null, 'key');
        $key = 'addressed-'.$this->jacks['J.08']->id;

        $this->assertSame(['office' => 2, 'panel_cord' => 1, 'rack' => 1, 'trunk' => 1], collect($lines)->countBy('segment')->sortKeys()->all());

        foreach ($printers as $printer) {
            $this->assertSame(
                ['panel-port-'.$this->panelPort('PB-B 8')->id, 'device-'.$printer->id, null, 'J.08'],
                array_values(collect($lines[$key.'-office-'.$printer->id])->only(['source_port', 'target', 'target_port', 'jack'])->all()),
            );
        }
    }

    public function test_a_loop_is_told_on_the_panels_drawn_it_goes_through_and_counted_once(): void
    {
        // Between two panels, then beside a path that goes through both.
        $this->cable(['PB-A 7', 'R-01', 'PB-B 7']);
        PanelCordFactory::between($this->panelPort('PB-B 7'), $this->panelPort('PB-A 7'));

        $this->assertSame([], $this->diagram()['panels']);
        $this->assertSame(0, $this->diagram()['summary']['deviations']);

        $this->cable(['sw-a 1', 'PB-A 3', 'R-01', 'PB-B 3', 'sw-b 1']);
        LinkFactory::between($this->ports['sw-a 1'], $this->ports['sw-b 1']);

        $diagram = $this->diagram();

        $this->assertSame(['3'], array_column($diagram['panels'][0]['ports'], 'name'));
        $this->assertSame(
            array_fill(0, 2, ['Le câblage de PB-A 7 revient sur lui-même par R-01 et PB-B 7']),
            array_map(fn (array $panel): array => self::reasons($panel['deviations'] ?? []), $diagram['panels']),
        );
        $this->assertSame(1, $diagram['summary']['deviations']);
    }

    // --- The path through a link of a trunk ------------------------------------------------------------------------

    public function test_the_page_of_a_trunk_shows_the_whole_path_through_each_link_whatever_it_reaches(): void
    {
        // As the page writes it: the device at its start, the steps, the
        // device at its end.
        $path = function (string $trunk): ?string {
            $found = [];

            $this->actingAs($this->reader())->get(route('trunks.show', $this->trunks[$trunk]))->assertOk()->assertInertia(function (Assert $page) use (&$found): void {
                $found = $page->toArray()['props']['links'][0]['path'];
            });

            return $found === null ? null : implode(' › ', array_filter([
                isset($found['from']) ? $found['from']['device']['name'].' '.$found['from']['port']['name'] : null,
                ...array_column($found['steps'], 'name'),
                isset($found['to']) ? $found['to']['device']['name'].' '.$found['to']['port']['name'] : null,
            ]));
        };

        // Nothing patched at either end.
        $this->trunk('R-01', 'PB-A 3', 'PB-B 3');
        $this->assertNull($path('R-01'));

        // Two trunks joined by a cord, no device yet: the same path on both.
        $this->cable(['PB-B 3', 'PB-C 7', 'R-02', 'PB-D 7']);
        $this->assertSame(['PB-A 3 › R-01 › PB-B 3 › PB-C 7 › R-02 › PB-D 7', 'PB-C 7 › R-02 › PB-D 7'], [$path('R-01'), substr((string) $path('R-02'), -strlen('PB-C 7 › R-02 › PB-D 7'))]);

        // A jack at one end: the path starts from it.
        $this->cable(['PB-D 7', 'PB-D 8', 'J.08']);
        $this->assertSame('J.08 › PB-D 8 › PB-D 7 › R-02 › PB-C 7 › PB-B 3 › R-01 › PB-A 3', $path('R-01'));

        // A device at the other: from the device. Retired, it cuts the path,
        // which still tells the rest; so does a retired trunk.
        $this->cable(['sw-a 1', 'PB-A 3']);
        $this->assertSame('sw-a 1 › PB-A 3 › R-01 › PB-B 3 › PB-C 7 › R-02 › PB-D 7 › PB-D 8 › J.08', $path('R-01'));

        Device::query()->whereKey($this->ports['sw-a 1']->device_id)->update(['status' => Status::Retired->value]);
        $this->assertSame('J.08 › PB-D 8 › PB-D 7 › R-02 › PB-C 7 › PB-B 3 › R-01 › PB-A 3', $path('R-01'));

        $this->trunks['R-02']->update(['status' => Status::Retired]);
        $this->assertSame(['PB-A 3 › R-01 › PB-B 3 › PB-C 7 › R-02', 'J.08 › PB-D 8 › PB-D 7 › R-02'], [$path('R-01'), $path('R-02')]);

        // In a ring, the ring.
        $this->cable(['PB-A 5', 'R-03', 'PB-B 5']);
        PanelCordFactory::between($this->panelPort('PB-B 5'), $this->panelPort('PB-A 5'));
        $this->assertSame('PB-A 5 › R-03 › PB-B 5', $path('R-03'));
    }

    public function test_a_retired_device_starts_no_path_whichever_cord_was_laid_first(): void
    {
        // The cord of the retired device first.
        $this->cable(['sw-a 1', 'PB-A 3', 'R-01', 'PB-B 3', 'sw-b 1']);
        Device::query()->whereKey($this->ports['sw-a 1']->device_id)->update(['status' => Status::Retired->value]);

        $map = $this->map();
        $through = $map->throughTrunkLink($this->trunks['R-01']->links()->sole());

        $this->assertSame([], $map->fromPort($this->port('sw-a 1'))?->elements);
        $this->assertSame(['sw-b', 'PB-B 3 › R-01 › PB-A 3', null], [$through?->from?->device->name, $through?->through(), $through?->to]);

        // Nothing is compared between its VLANs and the addresses behind it,
        // which its jack does not reach any more either.
        $this->cable(['sw-c 1', 'PB-C 1', 'J.01']);
        $this->cable(['sw-c 2', 'PB-C 2', 'R-02', 'PB-D 2', 'PB-D 8', 'J.02']);

        $offices = Vlan::factory()->create(['site_id' => $this->office->id, 'vid' => 10]);
        $voice = Vlan::factory()->create(['site_id' => $this->office->id, 'vid' => 30]);
        $subnet = $this->subnet('10.10.10.0/24', ['site_id' => $this->office->id, 'vlan_id' => $offices->id]);

        foreach ([1, 2] as $number) {
            $this->ports["sw-c {$number}"]->update(['mode' => PortMode::Access]);
            PortVlan::factory()->create(['port_id' => $this->ports["sw-c {$number}"]->id, 'vlan_id' => $voice->id, 'tagged' => false]);
            IpAddress::factory()->create(['subnet_id' => $subnet->id, 'address' => "10.10.10.5{$number}", 'jack_id' => $this->jacks["J.0{$number}"]->id]);
        }

        $told = function (): array {
            $found = [];

            $this->actingAs($this->reader())->get(route('devices.show', $this->ports['sw-c 1']->device_id))->assertInertia(function (Assert $page) use (&$found): void {
                $found['device'] = array_merge(...array_map(fn (array $port): array => array_column($port['deviations'], 'kind'), $page->toArray()['props']['ports']));
            });
            $this->actingAs($this->reader())->get(route('jacks.index'))->assertInertia(function (Assert $page) use (&$found): void {
                $found['jacks'] = array_merge(...array_map(fn (array $jack): array => array_column($jack['deviations'], 'kind'), $page->toArray()['props']['jacks']));
            });

            return $found;
        };

        $this->assertSame(['device' => array_fill(0, 2, 'address_vlan_not_carried'), 'jacks' => array_fill(0, 2, 'address_vlan_not_carried')], $told());

        Device::query()->whereKey($this->ports['sw-c 1']->device_id)->update(['status' => Status::Retired->value]);

        $this->assertSame(['device' => [], 'jacks' => array_fill(0, 2, 'address_on_unpatched_jack')], $told());
    }

    // --- Two ports of one device ------------------------------------------------------------------------------

    /**
     * Cable two ports of "sw-a" to each other: the second one is on a member
     * of its own, or on the member of the first.
     *
     * @param  list<string>  $elements
     * @return list<string>
     */
    private function cableOneDevice(array $elements, bool $otherMember): array
    {
        if ($otherMember) {
            $member = DeviceMember::factory()->secondary()->create(['device_id' => $this->ports['sw-a 1']->device_id, 'position' => 2]);
            $this->ports['sw-a 5'] = Port::factory()->create(['device_member_id' => $member->id, 'name' => '5', 'position' => 1]);
        }

        $elements = [...array_slice($elements, 0, -1), $otherMember ? 'sw-a 5' : 'sw-a 2'];

        $this->cable($elements);

        return $elements;
    }

    /**
     * What the pages tell of the cabling of "sw-a": on its ports, in its
     * list of deviations, and on the jacks.
     *
     * @return array{ports: array<string, list<array<string, mixed>>>, list: array<string, list<array<string, mixed>>>, jacks: array<string, list<array<string, mixed>>>}
     */
    private function toldOnPages(): array
    {
        $reader = $this->reader();
        $told = fn (array $items, string $by): array => array_filter(array_column($items, 'deviations', $by), fn (array $deviations): bool => $deviations !== []);

        $device = (array) $this->actingAs($reader)->get(route('devices.show', $this->ports['sw-a 1']->device_id))->assertOk()->inertiaProps();
        $jacks = (array) $this->actingAs($reader)->get(route('jacks.index'))->assertOk()->inertiaProps('jacks');

        return ['ports' => $told($device['ports'], 'name'), 'list' => $told($device['linkDeviations'], 'label'), 'jacks' => $told($jacks, 'label')];
    }

    /**
     * @param  list<string>  $elements
     */
    #[DataProvider('cablings')]
    public function test_two_members_of_one_device_cabled_to_each_other_tell_nothing_and_show_their_path(array $elements): void
    {
        $elements = $this->cableOneDevice($elements, otherMember: true);
        $map = $this->map();

        $this->assertCount(1, $map->pairs());
        $this->assertSame([], $map->ofPair($map->pairs()[0]));

        // The path is the one of any cabling, read from either port.
        $this->assertSame(self::written($elements), $map->fromPort($this->port('sw-a 1'))?->through());
        $this->assertSame(self::written(array_reverse($elements)), $map->fromPort($this->port('sw-a 5'))?->through());

        $this->assertSame(['ports' => [], 'list' => [], 'jacks' => []], $this->toldOnPages());

        // Drawn whole, from the device back to itself, and nothing differs.
        $diagram = $this->diagram();
        $connections = array_values(array_unique(array_column($diagram['links'], 'connection')));

        $this->assertCount(1, $connections);
        $this->assertSame($elements, $this->readBack($diagram, $connections[0], 'sw-a 1')[0]);
        $this->assertSame([], array_merge(...array_column($diagram['links'], 'deviations')));
        $this->assertSame([0, 0], [$diagram['summary']['links'], $diagram['summary']['deviations']]);
    }

    /**
     * @param  list<string>  $elements
     */
    #[DataProvider('cablings')]
    public function test_two_ports_of_one_member_cabled_to_each_other_are_a_loop_without_an_action(array $elements): void
    {
        $elements = $this->cableOneDevice($elements, otherMember: false);
        $expected = [['kind' => 'member_loop', 'reason' => "sw-a : 1 et 2 sont câblés l'un à l'autre, sur le même membre"]];

        // On both ports, in the list of the device, and on each jack.
        $this->assertSame([
            'ports' => ['1' => $expected, '2' => $expected],
            'list' => ['1' => $expected, '2' => $expected],
            'jacks' => array_map(fn (): array => $expected, $this->jacks),
        ], $this->toldOnPages());

        // On the diagram, on the first cord of the cabling, and once.
        $diagram = $this->diagram();
        $telling = array_values(array_filter($diagram['links'], fn (array $line): bool => $line['deviations'] !== []));

        $this->assertCount(1, $telling);
        $this->assertContains($telling[0]['segment'], ['rack', 'panel_cord']);
        $this->assertSame($expected, $telling[0]['deviations']);
        $this->assertSame($elements, $this->readBack($diagram, $telling[0]['connection'], 'sw-a 1')[0]);
        $this->assertSame([0, 1], [$diagram['summary']['links'], $diagram['summary']['deviations']]);
    }

    public function test_the_link_of_a_port_cabled_to_its_own_device_is_still_contradicted(): void
    {
        foreach ([true, false] as $otherMember) {
            PatchCord::query()->delete();
            $set = $otherMember ? ['sw-a 1', 'PB-A 3', 'R-01', 'PB-B 3', ''] : ['sw-a 1', 'PB-A 4', 'R-01', 'PB-B 4', ''];
            $second = $this->cableOneDevice($set, $otherMember)[4];

            $link = LinkFactory::between($this->ports['sw-a 1'], $this->ports['sw-c 1']);

            // The link is told, once, and not the loop: which of the two is
            // wrong is not known.
            $this->assertSame(["Le câblage de sw-a 1 mène à {$second} ; la liaison, à sw-c 1"], self::reasons($this->map()->ofLink($this->link($link))));
            $this->assertSame([[], []], [$this->map()->ofPort($this->port('sw-a 1')), $this->map()->ofPort($this->port($second))]);

            $link->delete();
        }
    }

    // --- Volume -----------------------------------------------------------------------------------------------

    public function test_the_number_of_queries_does_not_depend_on_the_number_of_ports_cords_jacks_nor_trunks(): void
    {
        $count = function (?callable $read = null): int {
            DB::flushQueryLog();
            DB::enableQueryLog();

            $read === null ? $this->map()->paths() : $read();

            $queries = count(DB::getQueryLog());

            DB::disableQueryLog();

            return $queries;
        };

        // One of each: a path through two trunks, a port that stops at a
        // trunk not patched, an address at the end of a trunk, a loop.
        $vlan = Vlan::factory()->create(['site_id' => $this->office->id, 'vid' => 10]);
        $subnet = $this->subnet('10.20.0.0/16', ['site_id' => $this->office->id, 'vlan_id' => $vlan->id]);
        $address = 1;

        $lay = function (string $set, int $base) use ($subnet, $vlan, &$address): void {
            [$a, $b, $c, $d] = ["PB-{$set}A", "PB-{$set}B", "PB-{$set}C", "PB-{$set}D"];
            $at = fn (int $offset): int => $base + $offset;

            $this->cable(["sw-{$set} ".$at(1), "{$a} ".$at(1), "R-{$set}1", "{$b} ".$at(1), "{$b} ".$at(2), "R-{$set}2", "{$c} ".$at(2), "{$c} ".$at(6), "J.{$set}".$at(1), "sw-{$set} ".$at(2)]);
            LinkFactory::between($this->ports["sw-{$set} ".$at(1)], $this->ports['sw-a 1']->linkEnd()->exists() ? $this->ports["sw-{$set} ".$at(5)] : $this->ports['sw-a 1']);
            $this->cable(["sw-{$set} ".$at(3), "{$a} ".$at(3), "R-{$set}1", "{$b} ".$at(3)]);
            LinkFactory::between($this->ports["sw-{$set} ".$at(3)], $this->ports["sw-{$set} ".$at(6)]);
            $this->cable(["sw-{$set} ".$at(4), "{$a} ".$at(4), "R-{$set}1", "{$b} ".$at(4), "{$c} ".$at(4), "J.{$set}".$at(2)]);
            PortVlan::factory()->create(['port_id' => $this->ports["sw-{$set} ".$at(4)]->id, 'vlan_id' => $vlan->id, 'tagged' => false]);
            IpAddress::factory()->create(['subnet_id' => $subnet->id, 'address' => '10.20.'.intdiv($address, 200).'.'.($address % 200 + 1), 'jack_id' => $this->jacks["J.{$set}".$at(2)]->id, 'device_id' => Device::factory()->create(['site_id' => $this->office->id, 'type' => DeviceType::Printer])->id]);
            $address++;

            // A loop between the two last panels.
            $this->cable(["{$c} ".$at(5), "R-{$set}4", "{$d} ".$at(5)]);
            PanelCordFactory::between($this->panelPort("{$d} ".$at(5)), $this->panelPort("{$c} ".$at(5)));
        };

        $set = function (string $name, int $ports): void {
            foreach (['A', 'B', 'C', 'D'] as $letter) {
                $this->panels["PB-{$name}{$letter}"] = PatchPanel::factory()->create(['room_id' => $this->rack->id, 'name' => "PB-{$name}{$letter}", 'port_count' => $ports]);
            }

            $this->device("sw-{$name}", ports: $ports);
        };

        $set('0', 6);
        $lay('0', 0);

        $small = $count();
        $drawn = $count(fn () => $this->diagram());

        $this->assertGreaterThan(20, $small);
        $this->assertLessThan(45, $small);

        // Then twelve more of each, on other panels and other trunks.
        foreach (['1', '2', '3'] as $name) {
            $set($name, 24);

            foreach ([0, 6, 12, 18] as $base) {
                $lay($name, $base);
            }
        }

        // The diagram, drawn from these paths, queries no more either.
        $this->assertSame($drawn, $count(fn () => $this->diagram()));

        $map = $this->map();

        $this->assertCount(13, $map->pairs());
        $this->assertCount(13, $map->unpatched());
        $this->assertCount(13, $map->addressed());
        $this->assertCount(13, $map->loops());
        $this->assertSame([39, 13], [PatchCord::query()->count(), JackCord::query()->count()]);
        $this->assertSame($small, $count());
    }
}
