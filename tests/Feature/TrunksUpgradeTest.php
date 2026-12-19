<?php

// torsade/tests/Feature/TrunksUpgradeTest.php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * An installation that knows the patch panels, the jacks and their cords is
 * upgraded to the trunks and to the cords between panels: the new tables
 * are there, empty, and nothing of
 * the cabling already recorded changes. Going back loses only what the
 * upgrade adds.
 *
 * These tests change the schema, which no transaction can undo: each one
 * rebuilds the database before and after itself.
 */
class TrunksUpgradeTest extends TestCase
{
    /**
     * The first migration of the trunks: everything from it on is rolled
     * back to get the schema of the former version.
     */
    private const string FIRST_MIGRATION = '2026_12_19_200100_create_trunks_table';

    /**
     * What the upgrade adds.
     *
     * @var list<string>
     */
    private const array NEW_TABLES = ['trunks', 'trunk_links', 'trunk_link_ends', 'panel_cords', 'panel_cord_ends'];

    /**
     * The tables of the cabling of the former version, and those it stands
     * on.
     *
     * @var list<string>
     */
    private const array TABLES = [
        'sites', 'buildings', 'floors', 'rooms', 'devices', 'device_members', 'ports',
        'patch_panels', 'patch_panel_ports', 'jacks', 'patch_cords', 'jack_cords', 'links', 'link_ends',
    ];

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
        while (DB::table('migrations')->where('migration', self::FIRST_MIGRATION)->exists()) {
            $this->artisan('migrate:rollback', ['--step' => 1])->assertSuccessful();
        }
    }

    /**
     * Every row of the cabling, table by table.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function everything(): array
    {
        $tables = [];

        foreach (self::TABLES as $table) {
            $tables[$table] = DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
        }

        return $tables;
    }

    /**
     * A switch patched to a jack an access point is plugged into, linked to
     * it, through a panel whose second port is free; and a second panel.
     *
     * @return array{site: int, panels: array{0: int, 1: int}, ports: array<string, int>}
     */
    private function documentTheCabling(): array
    {
        $stamps = ['created_at' => now(), 'updated_at' => now()];
        $insert = fn (string $table, array $values): int => (int) DB::table($table)->insertGetId([...$values, ...$stamps]);

        $site = $insert('sites', ['name' => 'Siège', 'status' => 'active']);
        $building = $insert('buildings', ['site_id' => $site, 'name' => 'Bâtiment principal']);
        $floor = $insert('floors', ['building_id' => $building, 'level' => 0, 'name' => 'Rez-de-chaussée']);
        $room = $insert('rooms', ['floor_id' => $floor, 'name' => 'Local technique', 'is_technical' => true]);

        $ports = [];
        $panels = [];

        foreach (['PB-A', 'PB-B'] as $name) {
            $panels[] = $panel = $insert('patch_panels', ['room_id' => $room, 'name' => $name, 'port_count' => 2, 'connector' => 'rj45', 'status' => 'active']);

            foreach ([1, 2] as $number) {
                $ports[$name.' '.$number] = $insert('patch_panel_ports', ['patch_panel_id' => $panel, 'number' => $number]);
            }
        }

        foreach (['sw-coeur-01' => 'switch', 'ap-accueil' => 'access_point'] as $name => $type) {
            $device = $insert('devices', ['site_id' => $site, 'name' => $name, 'type' => $type, 'status' => 'active']);
            $member = $insert('device_members', ['device_id' => $device, 'position' => 1, 'role' => 'primary']);
            $ports[$name] = $insert('ports', [
                'device_member_id' => $member, 'device_id' => $device, 'name' => '1/0/1', 'position' => 1, 'connector' => 'rj45', 'max_speed' => '1g', 'poe_type' => 'none', 'enabled' => true,
            ]);
        }

        $jack = $insert('jacks', ['floor_id' => $floor, 'label' => 'A.01', 'patch_panel_port_id' => $ports['PB-A 1'], 'status' => 'active']);
        $insert('patch_cords', ['patch_panel_port_id' => $ports['PB-A 1'], 'port_id' => $ports['sw-coeur-01'], 'color' => 'Bleu']);
        $insert('jack_cords', ['jack_id' => $jack, 'port_id' => $ports['ap-accueil']]);

        $link = $insert('links', ['medium' => 'copper', 'status' => 'active']);
        $insert('link_ends', ['link_id' => $link, 'port_id' => $ports['sw-coeur-01'], 'end' => 1]);
        $insert('link_ends', ['link_id' => $link, 'port_id' => $ports['ap-accueil'], 'end' => 2]);

        return ['site' => $site, 'panels' => [$panels[0], $panels[1]], 'ports' => $ports];
    }

    public function test_the_upgrade_adds_no_trunk_and_changes_nothing_of_the_cabling(): void
    {
        $this->documentTheCabling();

        $before = $this->everything();

        $this->artisan('migrate')->assertSuccessful();

        $this->assertSame($before, $this->everything());

        foreach (self::NEW_TABLES as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
    }

    public function test_going_back_loses_only_what_the_upgrade_adds(): void
    {
        $ids = $this->documentTheCabling();

        $before = $this->everything();

        $this->artisan('migrate')->assertSuccessful();

        $trunk = DB::table('trunks')->insertGetId(['site_id' => $ids['site'], 'name' => 'R-01', 'panel_a_id' => $ids['panels'][0], 'panel_b_id' => $ids['panels'][1], 'medium' => 'copper']);
        $link = DB::table('trunk_links')->insertGetId(['trunk_id' => $trunk]);
        DB::table('trunk_link_ends')->insert([
            ['trunk_link_id' => $link, 'patch_panel_port_id' => $ids['ports']['PB-A 2'], 'end' => 1],
            ['trunk_link_id' => $link, 'patch_panel_port_id' => $ids['ports']['PB-B 1'], 'end' => 2],
        ]);
        $cord = DB::table('panel_cords')->insertGetId(['color' => 'Jaune']);
        DB::table('panel_cord_ends')->insert([
            ['panel_cord_id' => $cord, 'patch_panel_port_id' => $ids['ports']['PB-A 2'], 'end' => 1],
            ['panel_cord_id' => $cord, 'patch_panel_port_id' => $ids['ports']['PB-B 2'], 'end' => 2],
        ]);

        // Left out, the status is the one of a trunk in use.
        $this->assertSame('active', DB::table('trunks')->value('status'));

        $this->rollBackToTheFormerVersion();

        foreach (self::NEW_TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), $table);
        }

        $this->assertSame($before, $this->everything());

        // And the upgrade can be run again.
        $this->artisan('migrate')->assertSuccessful();

        $this->assertSame($before, $this->everything());
    }
}
