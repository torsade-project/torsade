<?php

// torsade/tests/Feature/FaceplateUpgradeTest.php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * An installation that has devices, members and ports is upgraded to the
 * settings of the faceplates: the new table is there, empty, so that every
 * faceplate is worked out from its ports, and the index added to the ports
 * changes none of them. Going back loses only the settings.
 *
 * These tests change the schema, which no transaction can undo: each one
 * rebuilds the database before and after itself.
 */
class FaceplateUpgradeTest extends TestCase
{
    private const string MIGRATION = '2026_12_20_100000_create_faceplate_blocks_table';

    private const string INDEX = 'ports_id_device_member_id_unique';

    /**
     * @var list<string>
     */
    private const array TABLES = ['sites', 'devices', 'device_members', 'port_aggregates', 'ports', 'links', 'link_ends'];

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
     * Every row of the devices and of their ports, table by table.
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
     * @return list<string>
     */
    private function indexesOfThePorts(): array
    {
        return array_column(Schema::getIndexes('ports'), 'name');
    }

    /**
     * A stack of two members, each with three copper ports and a cage, two
     * ports in an aggregate, and a firewall linked to it.
     *
     * @return array{members: list<int>, ports: list<list<int>>}
     */
    private function documentTheDevices(): array
    {
        $stamps = ['created_at' => now(), 'updated_at' => now()];
        $insert = fn (string $table, array $values): int => (int) DB::table($table)->insertGetId([...$values, ...$stamps]);

        $site = $insert('sites', ['name' => 'Siège', 'status' => 'active']);
        $stack = $insert('devices', ['site_id' => $site, 'name' => 'sw-serveurs', 'type' => 'switch', 'status' => 'active']);
        $aggregate = $insert('port_aggregates', ['device_id' => $stack, 'name' => 'Po1', 'protocol' => 'lacp']);

        $port = fn (int $device, int $member, string $name, int $position, string $connector = 'rj45', ?int $aggregate = null): int => $insert('ports', [
            'device_member_id' => $member, 'device_id' => $device, 'name' => $name, 'position' => $position, 'connector' => $connector,
            'max_speed' => '1g', 'poe_type' => 'none', 'enabled' => $position !== 2, 'port_aggregate_id' => $aggregate,
        ]);

        $members = [];
        $ports = [];

        foreach ([1 => 'primary', 2 => 'secondary'] as $number => $role) {
            $members[] = $member = $insert('device_members', ['device_id' => $stack, 'position' => $number, 'role' => $role]);
            $ports[] = [
                $port($stack, $member, "{$number}/0/1", 1),
                $port($stack, $member, "{$number}/0/2", 2),
                $port($stack, $member, "{$number}/0/3", 3),
                $port($stack, $member, "{$number}/1/1", 4, 'sfp_plus', $aggregate),
            ];
        }

        $firewall = $insert('devices', ['site_id' => $site, 'name' => 'fw-siege', 'type' => 'firewall', 'status' => 'active']);
        $single = $insert('device_members', ['device_id' => $firewall, 'position' => 1, 'role' => 'primary']);
        $link = $insert('links', ['medium' => 'copper', 'status' => 'active']);
        $insert('link_ends', ['link_id' => $link, 'port_id' => $ports[0][0], 'end' => 1]);
        $insert('link_ends', ['link_id' => $link, 'port_id' => $port($firewall, $single, 'port1', 1), 'end' => 2]);

        return ['members' => $members, 'ports' => $ports];
    }

    public function test_the_upgrade_creates_no_setting_and_changes_no_port(): void
    {
        $this->documentTheDevices();

        $before = $this->everything();

        $this->assertFalse(Schema::hasTable('faceplate_blocks'));
        $this->assertNotContains(self::INDEX, $this->indexesOfThePorts());

        $this->artisan('migrate')->assertSuccessful();

        $this->assertSame($before, $this->everything());
        $this->assertSame(0, DB::table('faceplate_blocks')->count());
        $this->assertContains(self::INDEX, $this->indexesOfThePorts());
    }

    public function test_going_back_loses_only_the_settings(): void
    {
        $ids = $this->documentTheDevices();

        $before = $this->everything();
        $indexes = $this->indexesOfThePorts();

        $this->artisan('migrate')->assertSuccessful();

        DB::table('faceplate_blocks')->insert([
            'device_member_id' => $ids['members'][0], 'first_port_id' => $ids['ports'][0][1], 'row_count' => 2, 'numbering' => 'rows',
        ]);

        $this->rollBackToTheFormerVersion();

        $this->assertFalse(Schema::hasTable('faceplate_blocks'));
        $this->assertSame($before, $this->everything());
        $this->assertSame($indexes, $this->indexesOfThePorts());

        // And the upgrade can be run again.
        $this->artisan('migrate')->assertSuccessful();

        $this->assertSame($before, $this->everything());
        $this->assertSame(0, DB::table('faceplate_blocks')->count());
    }
}
