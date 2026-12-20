<?php

// torsade/tests/Feature/Network/FaceplateTest.php

namespace Tests\Feature\Network;

use App\Enums\DeviceType;
use App\Enums\FaceplateNumbering;
use App\Enums\PortConnector;
use App\Enums\PortMode;
use App\Enums\Status;
use App\Models\Building;
use App\Models\Device;
use App\Models\DeviceMember;
use App\Models\DeviceTemplate;
use App\Models\FaceplateBlock;
use App\Models\Floor;
use App\Models\Jack;
use App\Models\PatchPanel;
use App\Models\PatchPanelPort;
use App\Models\Port;
use App\Models\PortAggregate;
use App\Models\PortVlan;
use App\Models\Room;
use App\Models\Site;
use App\Models\Vlan;
use Database\Factories\JackCordFactory;
use Database\Factories\LinkFactory;
use Database\Factories\PatchCordFactory;
use Database\Factories\TrunkFactory;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The faceplate of each member of a device, as its page receives it: the
 * blocks of its ports with the settings stored, what uses each port, what it
 * carries, its aggregates, and what is counted of them. Where the ports go
 * in their blocks is checked on a table of cases in
 * Tests\Unit\FaceplateLayoutTest.
 */
class FaceplateTest extends NetworkTestCase
{
    private Site $office;

    private Floor $floor;

    private Room $rack;

    private Device $switch;

    private DeviceMember $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->office = Site::factory()->create(['name' => 'Siège']);
        $building = Building::factory()->create(['site_id' => $this->office->id, 'name' => 'Bâtiment principal']);
        $this->floor = Floor::factory()->create(['building_id' => $building->id, 'level' => 0, 'name' => 'Rez-de-chaussée']);
        $this->rack = Room::factory()->technical()->create(['floor_id' => $this->floor->id, 'name' => 'Local technique']);
        $this->switch = Device::factory()->create(['site_id' => $this->office->id, 'room_id' => $this->rack->id, 'name' => 'sw-etage-1', 'type' => DeviceType::Switch]);
        $this->member = DeviceMember::factory()->primary()->create(['device_id' => $this->switch->id]);
    }

    /**
     * Ports added after those of the member, named "<prefix>1" onwards.
     */
    private function ports(string $prefix, int $count, PortConnector $connector = PortConnector::Rj45, ?DeviceMember $member = null): void
    {
        foreach (range(1, $count) as $number) {
            $this->port($prefix.$number, $connector, $member);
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

    private function arrange(string $first, int $rows, FaceplateNumbering $numbering = FaceplateNumbering::Columns): void
    {
        $port = $this->named($first);

        FaceplateBlock::query()->create(['device_member_id' => $port->device_member_id, 'first_port_id' => $port->id, 'row_count' => $rows, 'numbering' => $numbering]);
    }

    /**
     * The only port of another switch of the site.
     */
    private function elsewhere(string $device): Port
    {
        $other = Device::factory()->create(['site_id' => $this->office->id, 'name' => $device, 'type' => DeviceType::Switch]);

        return $this->port('1', member: DeviceMember::factory()->primary()->create(['device_id' => $other->id]));
    }

    /**
     * @param  list<int>  $tagged
     */
    private function carry(Port|PortAggregate $holder, ?PortMode $mode, ?int $untagged = null, array $tagged = []): void
    {
        $holder->mode = $mode;
        $holder->save();

        if ($untagged !== null) {
            $this->carryOne($holder, $untagged, false);
        }

        foreach ($tagged as $vid) {
            $this->carryOne($holder, $vid, true);
        }
    }

    private function carryOne(Port|PortAggregate $holder, int $vid, bool $tagged): void
    {
        $vlan = Vlan::query()->where('site_id', $this->office->id)->where('vid', $vid)->first()
            ?? Vlan::factory()->create(['site_id' => $this->office->id, 'vid' => $vid, 'name' => 'VLAN '.$vid]);

        PortVlan::factory()->create([
            $holder instanceof Port ? 'port_id' : 'port_aggregate_id' => $holder->id,
            'vlan_id' => $vlan->id,
            'tagged' => $tagged,
        ]);
    }

    private function panel(string $name, int $ports = 4): PatchPanel
    {
        return PatchPanel::factory()->create(['room_id' => $this->rack->id, 'name' => $name, 'port_count' => $ports]);
    }

    private function panelPort(PatchPanel $panel, int $number): PatchPanelPort
    {
        return PatchPanelPort::query()->where('patch_panel_id', $panel->id)->where('number', $number)->sole();
    }

    private function jack(string $label, ?PatchPanelPort $cabled = null): Jack
    {
        return Jack::factory()->create(['floor_id' => $this->floor->id, 'label' => $label, 'patch_panel_port_id' => $cabled?->id]);
    }

    /**
     * @return array<string, mixed>
     */
    private function page(?Device $device = null): array
    {
        return (array) $this->actingAs($this->reader())
            ->get(route('devices.show', $device ?? $this->switch))
            ->assertOk()
            ->inertiaProps();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function faceplates(): array
    {
        return $this->page()['faceplates'];
    }

    /**
     * The cell of a port on the faceplate of its member.
     *
     * @return array<string, mixed>
     */
    private function cell(Port $port): array
    {
        foreach ($this->faceplates() as $faceplate) {
            foreach ($faceplate['blocks'] as $block) {
                foreach ($block['ports'] as $cell) {
                    if ($cell['id'] === $port->id) {
                        return $cell;
                    }
                }
            }
        }

        $this->fail('The port is on no faceplate.');
    }

    /**
     * Each block of a faceplate in short: its first and last marks, its
     * number of ports, its rows, their numbering, and whether it is set.
     *
     * @param  array<string, mixed>  $faceplate
     * @return list<array{string, string, int, int, string, bool}>
     */
    private static function blocks(array $faceplate): array
    {
        return array_map(fn (array $block): array => [
            $block['ports'][0]['mark'],
            $block['ports'][count($block['ports']) - 1]['mark'],
            count($block['ports']),
            $block['row_count'],
            $block['numbering'],
            $block['arranged'],
        ], $faceplate['blocks']);
    }

    // --- Blocks and places ------------------------------------------------------------

    public function test_a_switch_of_24_ports_and_4_cages_has_two_blocks(): void
    {
        $this->ports('1/0/', 24);
        $this->ports('1/1/', 4, PortConnector::SfpPlus);

        [$faceplate] = $this->faceplates();

        $this->assertSame($this->member->id, $faceplate['member_id']);
        $this->assertSame([['1', '24', 24, 2, 'columns', false], ['1', '4', 4, 1, 'columns', false]], self::blocks($faceplate));
        $this->assertSame(['rj45', 'sfp_plus'], array_column($faceplate['blocks'], 'connector'));
        $this->assertSame(['RJ45', 'SFP+'], array_column($faceplate['blocks'], 'connector_label'));
        $this->assertSame([12, 4], array_column($faceplate['blocks'], 'columns'));

        $place = fn (string $name): array => array_intersect_key($this->cell($this->named($name)), ['row' => 0, 'column' => 0, 'mark' => 0]);

        $this->assertSame(['row' => 1, 'column' => 1, 'mark' => '1'], $place('1/0/1'));
        $this->assertSame(['row' => 2, 'column' => 1, 'mark' => '2'], $place('1/0/2'));
        $this->assertSame(['row' => 2, 'column' => 12, 'mark' => '24'], $place('1/0/24'));
        $this->assertSame(['row' => 1, 'column' => 4, 'mark' => '4'], $place('1/1/4'));
        $this->assertSame(['ports' => 28, 'occupied' => 0, 'disabled' => 0, 'deviations' => 0], $faceplate['counts']);
    }

    public function test_the_ports_are_in_the_order_of_the_table(): void
    {
        // Two ports of the same place are in the order they were created.
        foreach (['a3' => 3, 'a1' => 1, 'b2' => 2, 'a2' => 2] as $name => $position) {
            Port::factory()->create(['device_member_id' => $this->member->id, 'name' => $name, 'position' => $position]);
        }

        $page = $this->page();

        $this->assertSame(['a1', 'b2', 'a2', 'a3'], array_column($page['ports'], 'name'));
        $this->assertSame(array_column($page['ports'], 'id'), array_column($page['faceplates'][0]['blocks'][0]['ports'], 'id'));
    }

    public function test_a_stack_has_one_faceplate_per_member_in_their_order(): void
    {
        $third = DeviceMember::factory()->secondary()->create(['device_id' => $this->switch->id, 'position' => 3]);
        $second = DeviceMember::factory()->create(['device_id' => $this->switch->id, 'position' => 2]);

        $this->ports('3/0/', 2, member: $third);
        $this->ports('1/0/', 13);
        $this->ports('2/0/', 8, member: $second);

        $faceplates = $this->faceplates();

        $this->assertSame([$this->member->id, $second->id, $third->id], array_column($faceplates, 'member_id'));
        $this->assertSame([13, 8, 2], array_map(fn (array $faceplate): int => $faceplate['counts']['ports'], $faceplates));
        $this->assertSame([2, 1, 1], array_map(fn (array $faceplate): int => $faceplate['blocks'][0]['row_count'], $faceplates));
    }

    public function test_a_member_without_a_port_has_an_empty_faceplate_and_a_device_without_a_member_has_none(): void
    {
        $this->assertSame([], $this->faceplates()[0]['blocks']);
        $this->assertSame([], $this->page(Device::factory()->create(['site_id' => $this->office->id]))['faceplates']);
    }

    public function test_the_template_and_the_place_of_a_member_are_told_when_they_say_something(): void
    {
        $apart = Room::factory()->create(['floor_id' => $this->floor->id, 'name' => 'Bureaux']);
        $this->member->update(['device_template_id' => DeviceTemplate::factory()->create(['name' => 'Switch 8 ports'])->id]);
        DeviceMember::factory()->create(['device_id' => $this->switch->id, 'position' => 2, 'room_id' => $apart->id]);
        // Said to be where its device is: nothing to tell.
        DeviceMember::factory()->create(['device_id' => $this->switch->id, 'position' => 3, 'room_id' => $this->rack->id]);

        $faceplates = $this->faceplates();

        $this->assertSame(['Switch 8 ports', null, null], array_column($faceplates, 'template'));
        $this->assertSame([null, 'Bâtiment principal › Rez-de-chaussée › Bureaux', null], array_column($faceplates, 'place'));
    }

    // --- Settings ---------------------------------------------------------------------

    public function test_a_setting_changes_the_rows_of_a_block_or_cuts_it(): void
    {
        $this->ports('1/0/', 24);
        $this->port('MGMT');

        $this->assertSame([['1', 'MGMT', 25, 2, 'columns', false]], self::blocks($this->faceplates()[0]));

        $this->arrange('MGMT', 1);
        $this->arrange('1/0/1', 2, FaceplateNumbering::Rows);

        [$faceplate] = $this->faceplates();

        $this->assertSame([['1', '24', 24, 2, 'rows', true], ['MGMT', 'MGMT', 1, 1, 'columns', true]], self::blocks($faceplate));
        $this->assertSame([false, true], array_column($faceplate['blocks'], 'cut'));

        $cell = $this->cell($this->named('1/0/13'));

        $this->assertSame([2, 1], [$cell['row'], $cell['column']]);
    }

    public function test_deleting_the_first_port_of_a_block_set_by_hand_gives_its_ports_back_to_the_block_before(): void
    {
        $this->ports('1/0/', 16);
        $this->ports('1/1/', 2, PortConnector::Sfp);
        $this->arrange('1/0/9', 2, FaceplateNumbering::Rows);
        $this->arrange('1/1/1', 2);

        $this->assertSame(
            [['1', '8', 8, 1, 'columns', false], ['9', '16', 8, 2, 'rows', true], ['1', '2', 2, 2, 'columns', true]],
            self::blocks($this->faceplates()[0]),
        );

        $editor = $this->editor();

        foreach (['1/0/9', '1/1/1'] as $name) {
            $this->actingAs($editor)->delete(route('ports.destroy', $this->named($name)))->assertSessionHasNoErrors();
        }

        $this->assertDatabaseCount('faceplate_blocks', 0);

        // The connector still parts the cage left from the other ports.
        $this->assertSame([['1', '16', 15, 2, 'columns', false], ['2', '2', 1, 1, 'columns', false]], self::blocks($this->faceplates()[0]));
    }

    public function test_a_port_that_changes_its_place_takes_its_setting_along(): void
    {
        $this->ports('', 6);
        $this->arrange('3', 2);

        $this->assertSame([['1', '2', 2, 1, 'columns', false], ['3', '6', 4, 2, 'columns', true]], self::blocks($this->faceplates()[0]));

        foreach (['3' => 5, '5' => 6, '6' => 7] as $name => $position) {
            $this->named((string) $name)->update(['position' => $position]);
        }

        $this->assertSame([['1', '4', 3, 1, 'columns', false], ['3', '6', 3, 2, 'columns', true]], self::blocks($this->faceplates()[0]));
    }

    // --- What uses a port -------------------------------------------------------------

    /**
     * @return array<string, array{list<string>, string, string|null}>
     */
    public static function connections(): array
    {
        return [
            'nothing' => [[], 'free', null],
            'a patch cord' => [['patch cord'], 'occupied', null],
            'a jack cord' => [['jack cord'], 'occupied', null],
            'an active link' => [['active'], 'occupied', null],
            'a planned link alone' => [['planned'], 'planned', 'Prévue'],
            'a retired link alone' => [['retired'], 'free', 'Retirée'],
            'a planned link and a patch cord' => [['planned', 'patch cord'], 'occupied', 'Prévue'],
            'a retired link and a jack cord' => [['retired', 'jack cord'], 'occupied', 'Retirée'],
        ];
    }

    /**
     * @param  list<string>  $uses
     */
    #[DataProvider('connections')]
    public function test_a_port_is_occupied_planned_or_free(array $uses, string $connection, ?string $linkStatus): void
    {
        $port = $this->port('1/0/1');
        // Another port of the same switch, in use: not to be mixed up.
        LinkFactory::between($this->port('1/0/2'), $this->elsewhere('sw-voisin'));

        foreach ($uses as $use) {
            match ($use) {
                'patch cord' => PatchCordFactory::between($this->panelPort($this->panel('PB-A'), 3), $port),
                'jack cord' => JackCordFactory::between($this->jack('A.01'), $port),
                default => LinkFactory::between($port, $this->elsewhere('sw-en-face'), ['status' => Status::from($use)]),
            };
        }

        $cell = $this->cell($port);

        $this->assertSame([$connection, $linkStatus, true], [$cell['connection'], $cell['link_status'], $cell['enabled']]);
        $this->assertSame($connection === 'occupied' ? 2 : 1, $this->faceplates()[0]['counts']['occupied']);

        // Shut down, the port keeps its state.
        $port->update(['enabled' => false]);

        $cell = $this->cell($port);

        $this->assertSame([$connection, false], [$cell['connection'], $cell['enabled']]);
        $this->assertSame(1, $this->faceplates()[0]['counts']['disabled']);
    }

    public function test_the_path_of_a_port_is_the_one_its_cabling_tells(): void
    {
        [$a, $b] = [$this->panel('PB-A'), $this->panel('PB-B')];
        TrunkFactory::between($a, $b, ['name' => 'R-01'], [3 => 3]);
        $this->jack('A.04', $this->panelPort($a, 4));

        // Through a trunk; to a port of a panel and its jack; straight into
        // a jack; into a jack that leads to a panel; and without a cord.
        PatchCordFactory::between($this->panelPort($a, 3), $trunk = $this->port('1'));
        PatchCordFactory::between($this->panelPort($a, 4), $patched = $this->port('2'));
        JackCordFactory::between($this->jack('A.01'), $plugged = $this->port('3'));
        JackCordFactory::between($this->jack('A.02', $this->panelPort($a, 2)), $served = $this->port('4'));
        $bare = $this->port('5');

        $this->assertSame(
            ['PB-A 3 › R-01 › PB-B 3', 'PB-A 4 › A.04', null, 'A.02 › PB-A 2', null],
            array_map(fn (Port $port): ?string => $this->cell($port)['path'], [$trunk, $patched, $plugged, $served, $bare]),
        );

        // A retired device cuts its own paths: its cord still goes to the
        // port of the panel.
        $this->switch->update(['status' => Status::Retired]);

        $this->assertSame('PB-A 3', $this->cell($trunk)['path']);
    }

    public function test_the_deviations_counted_are_those_of_the_lines_of_the_table(): void
    {
        $this->ports('1/0/', 3);

        // Two ports of one member cabled to each other: told on both.
        $panelPort = $this->panelPort($this->panel('PB-A'), 1);
        PatchCordFactory::between($panelPort, $this->named('1/0/1'));
        JackCordFactory::between($this->jack('A.01', $panelPort), $this->named('1/0/2'));

        $page = $this->page();

        $this->assertSame([1, 1, 0], array_map(fn (array $port): int => count($port['deviations']), $page['ports']));
        $this->assertSame(['ports' => 3, 'occupied' => 2, 'disabled' => 0, 'deviations' => 2], $page['faceplates'][0]['counts']);
    }

    // --- What a port carries ----------------------------------------------------------

    public function test_a_cell_holds_the_vlan_of_an_access_port_and_a_letter_for_a_trunk(): void
    {
        $this->carry($this->port('1'), PortMode::Access, 10);
        $this->carry($this->port('2'), PortMode::Access, 20, [30]);
        $this->carry($this->port('3'), PortMode::Trunk, 99, [10, 20]);
        $this->carry($this->port('4'), PortMode::Trunk);
        $this->port('5');

        $this->assertSame(['10', '20', 'T', 'T', null], array_column($this->faceplates()[0]['blocks'][0]['ports'], 'content'));
    }

    public function test_a_port_of_an_aggregate_shows_what_the_aggregate_carries(): void
    {
        $this->ports('1/0/', 5);

        foreach ([['Po1', PortMode::Trunk, 99, ['1/0/1', '1/0/2']], ['Po2', PortMode::Access, 40, ['1/0/3']], ['Po3', null, null, ['1/0/4']]] as [$name, $mode, $vid, $ports]) {
            $aggregate = PortAggregate::factory()->create(['device_id' => $this->switch->id, 'name' => $name]);
            $this->carry($aggregate, $mode, $vid);

            foreach ($ports as $port) {
                $this->named($port)->update(['port_aggregate_id' => $aggregate->id]);
            }
        }

        $this->assertSame(['T', 'T', '40', null, null], array_column($this->faceplates()[0]['blocks'][0]['ports'], 'content'));
    }

    public function test_the_aggregates_are_named_under_the_columns_of_their_ports_on_each_member(): void
    {
        $second = DeviceMember::factory()->secondary()->create(['device_id' => $this->switch->id, 'position' => 2]);

        $this->ports('1/0/', 16);
        $this->ports('2/0/', 4, member: $second);

        $ids = [];

        // Po1 goes over the two members; on the first one, three of its
        // ports follow each other and one does not. Po2 shares a column.
        foreach (['Po1' => ['1/0/1', '1/0/2', '1/0/3', '1/0/9', '2/0/2'], 'Po2' => ['1/0/4']] as $name => $ports) {
            $ids[$name] = PortAggregate::factory()->create(['device_id' => $this->switch->id, 'name' => $name])->id;

            foreach ($ports as $port) {
                $this->named($port)->update(['port_aggregate_id' => $ids[$name]]);
            }
        }

        $faceplates = $this->faceplates();

        $this->assertSame([
            ['id' => $ids['Po1'], 'name' => 'Po1', 'from' => 1, 'to' => 2, 'line' => 1],
            ['id' => $ids['Po2'], 'name' => 'Po2', 'from' => 2, 'to' => 2, 'line' => 2],
            ['id' => $ids['Po1'], 'name' => 'Po1', 'from' => 5, 'to' => 5, 'line' => 1],
        ], $faceplates[0]['blocks'][0]['aggregates']);
        $this->assertSame([
            ['id' => $ids['Po1'], 'name' => 'Po1', 'from' => 2, 'to' => 2, 'line' => 1],
        ], $faceplates[1]['blocks'][0]['aggregates']);
    }

    // --- Version and volume -----------------------------------------------------------

    public function test_the_version_changes_with_the_ports_and_the_settings_and_with_nothing_else(): void
    {
        $this->ports('1/0/', 4);

        $version = fn (): string => $this->faceplates()[0]['version'];
        $seen = [$version()];

        // Nothing of the layout: what a port carries, its state, its
        // description, its name.
        $this->carry($this->named('1/0/1'), PortMode::Access, 10);
        $this->named('1/0/2')->update(['enabled' => false, 'description' => 'Imprimante', 'name' => '1/0/22']);

        $this->assertSame($seen[0], $version());

        $steps = [
            'a port added' => fn () => $this->port('1/0/5'),
            'a port deleted' => fn () => $this->named('1/0/4')->delete(),
            'a port moved' => fn () => $this->named('1/0/1')->update(['position' => 9]),
            'another connector' => fn () => $this->named('1/0/1')->update(['connector' => PortConnector::Sfp]),
            'a setting added' => fn () => $this->arrange('1/0/3', 1),
            'its rows changed' => fn () => FaceplateBlock::query()->sole()->update(['row_count' => 2]),
            'its numbering changed' => fn () => FaceplateBlock::query()->sole()->update(['numbering' => FaceplateNumbering::Rows]),
        ];

        foreach ($steps as $name => $step) {
            $step();

            $now = $version();

            $this->assertNotContains($now, $seen, $name);
            $seen[] = $now;
        }
    }

    /**
     * Members with a port of each sort: linked, patched, plugged, in an
     * aggregate, with a VLAN; and settings on the first of them.
     */
    private function fill(Device $device, int $members, int $ports, int $settings): void
    {
        $aggregate = PortAggregate::factory()->create(['device_id' => $device->id, 'name' => 'Po1']);
        $this->carry($aggregate, PortMode::Trunk, 99, [10]);

        foreach (range(1, $members) as $position) {
            $member = $device->members()->where('position', $position)->first()
                ?? DeviceMember::factory()->create(['device_id' => $device->id, 'position' => $position]);
            $panel = $this->panel("PB-{$device->id}-{$position}", $ports);

            foreach (range(1, $ports) as $number) {
                $port = $this->port("{$position}/0/{$number}", member: $member);

                match ($number % 5) {
                    1 => LinkFactory::between($port, $this->elsewhere("sw-{$device->id}-{$position}-{$number}")),
                    2 => PatchCordFactory::between($this->panelPort($panel, $number), $port),
                    3 => JackCordFactory::between($this->jack("J-{$device->id}-{$position}-{$number}"), $port),
                    4 => $port->update(['port_aggregate_id' => $aggregate->id]),
                    default => $this->carry($port, PortMode::Access, 10),
                };

                if ($number <= $settings) {
                    FaceplateBlock::query()->create(['device_member_id' => $member->id, 'first_port_id' => $port->id, 'row_count' => 2, 'numbering' => FaceplateNumbering::Rows]);
                }
            }
        }
    }

    public function test_the_page_costs_the_same_whatever_the_number_of_members_of_ports_and_of_settings(): void
    {
        $reader = $this->reader();

        $queries = function (Device $device) use ($reader): int {
            $count = 0;

            DB::listen(function () use (&$count): void {
                $count++;
            });

            $this->actingAs($reader)->get(route('devices.show', $device))->assertOk();

            // What is listened to from here on no longer counts.
            DB::getEventDispatcher()->forget('Illuminate\Database\Events\QueryExecuted');

            return $count;
        };

        $this->fill($this->switch, 1, 5, 1);
        $few = $queries($this->switch);

        $large = Device::factory()->create(['site_id' => $this->office->id, 'room_id' => $this->rack->id, 'name' => 'pile', 'type' => DeviceType::Switch]);
        $this->fill($large, 4, 20, 12);

        $faceplates = $this->page($large)['faceplates'];

        // The volume was really there.
        $this->assertSame([20, 20, 20, 20], array_map(fn (array $faceplate): int => $faceplate['counts']['ports'], $faceplates));
        $this->assertSame([12, 12, 12, 12], array_map(fn (array $faceplate): int => count($faceplate['blocks']), $faceplates));
        $this->assertSame([12, 12, 12, 12], array_map(fn (array $faceplate): int => $faceplate['counts']['occupied'], $faceplates));

        $this->assertGreaterThan(10, $few);
        $this->assertSame($few, $queries($large));
    }
}
