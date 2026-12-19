<?php

// torsade/tests/Feature/Network/TrunkTest.php

namespace Tests\Feature\Network;

use App\Enums\ActivityEvent;
use App\Enums\CableGrade;
use App\Enums\DeviceType;
use App\Enums\LinkMedium;
use App\Enums\PanelConnector;
use App\Enums\Status;
use App\Models\Building;
use App\Models\Device;
use App\Models\DeviceMember;
use App\Models\Floor;
use App\Models\Jack;
use App\Models\PatchPanel;
use App\Models\PatchPanelPort;
use App\Models\Room;
use App\Models\Site;
use App\Models\Trunk;
use App\Models\TrunkLink;
use App\Models\TrunkLinkEnd;
use App\Models\User;
use App\Services\Network\Jacks;
use App\Services\Network\Trunks;
use App\Support\Actor;
use Database\Factories\PatchCordFactory;
use Database\Factories\PortFactory;
use Database\Factories\TrunkFactory;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpFoundation\Response;

/**
 * The trunks between the patch panels of a site: created, changed and
 * deleted, their links added and taken away as a series, what they keep
 * from being deleted or cabled, and the pages that show them.
 */
class TrunkTest extends NetworkTestCase
{
    private User $editor;

    private Site $office;

    private Floor $ground;

    private Floor $first;

    private Room $groundRack;

    private Room $firstRack;

    /** On the ground floor, 12 ports. */
    private PatchPanel $near;

    /** On the first floor, 6 ports. */
    private PatchPanel $far;

    protected function setUp(): void
    {
        parent::setUp();

        $this->editor = $this->editor();
        $this->office = Site::factory()->create(['name' => 'Siège']);

        $building = Building::factory()->create(['site_id' => $this->office->id, 'name' => 'Bâtiment principal']);

        $this->ground = Floor::factory()->create(['building_id' => $building->id, 'level' => 0, 'name' => 'Rez-de-chaussée']);
        $this->first = Floor::factory()->create(['building_id' => $building->id, 'level' => 1, 'name' => '1er étage']);
        $this->groundRack = Room::factory()->technical()->create(['floor_id' => $this->ground->id, 'name' => 'Local technique']);
        $this->firstRack = Room::factory()->technical()->create(['floor_id' => $this->first->id, 'name' => 'Placard technique']);

        $this->near = PatchPanel::factory()->create(['room_id' => $this->groundRack->id, 'name' => 'PB-A', 'port_count' => 12]);
        $this->far = PatchPanel::factory()->create(['room_id' => $this->firstRack->id, 'name' => 'PB-B', 'port_count' => 6]);
    }

    private function port(PatchPanel $panel, int $number): PatchPanelPort
    {
        return PatchPanelPort::query()->where('patch_panel_id', $panel->id)->where('number', $number)->sole();
    }

    /**
     * A panel of another site.
     */
    private function elsewhere(): PatchPanel
    {
        $site = Site::factory()->create(['name' => 'Atelier']);
        $floor = Floor::factory()->create(['building_id' => Building::factory()->create(['site_id' => $site->id])->id]);

        return PatchPanel::factory()->create(['room_id' => Room::factory()->create(['floor_id' => $floor->id])->id, 'name' => 'PB-AT']);
    }

    /**
     * What the window of a trunk sends.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'name' => 'R-01',
            'panel_a_id' => $this->near->id,
            'panel_b_id' => $this->far->id,
            'medium' => 'copper',
            'grade' => '',
            'capacity' => '',
            'length_m' => '',
            'status' => 'active',
            'description' => '',
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return TestResponse<Response>
     */
    private function create(array $overrides = []): TestResponse
    {
        return $this->actingAs($this->editor)->post(route('trunks.store'), $this->payload($overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return TestResponse<Response>
     */
    private function update(Trunk $trunk, array $overrides = []): TestResponse
    {
        return $this->actingAs($this->editor)->put(route('trunks.update', $trunk), $this->payload($overrides));
    }

    /**
     * @return TestResponse<Response>
     */
    private function addLinks(Trunk $trunk, int $first, int $second, int $quantity): TestResponse
    {
        return $this->actingAs($this->editor)->post(route('trunks.links.store', $trunk), ['first_port_a' => $first, 'first_port_b' => $second, 'quantity' => $quantity]);
    }

    /**
     * The links of a trunk, "1-4": the number of the port of the first
     * panel, then of the second.
     *
     * @return list<string>
     */
    private function links(Trunk $trunk): array
    {
        return array_values($trunk->links()->with('ends.panelPort')->get()
            ->map(function (TrunkLink $link) use ($trunk): string {
                $this->assertSame([$trunk->panel_a_id, $trunk->panel_b_id], [$link->portAt(1)->patch_panel_id, $link->portAt(2)->patch_panel_id]);

                return $link->portAt(1)->number.'-'.$link->portAt(2)->number;
            })
            ->sort(SORT_NATURAL)
            ->all());
    }

    // --- Creation ---------------------------------------------------------------

    public function test_an_editor_lays_a_trunk_between_two_panels_of_a_site(): void
    {
        $response = $this->create(['medium' => 'fiber_multimode', 'grade' => 'om4', 'capacity' => '12', 'length_m' => '45', 'status' => 'planned', 'description' => 'Gaine est']);

        $trunk = Trunk::query()->sole();

        $response->assertRedirect(route('trunks.show', $trunk))->assertSessionHasNoErrors()->assertInertiaFlash('toast.message', 'Rocade créée.');

        $this->assertSame(
            ['R-01', $this->office->id, $this->near->id, $this->far->id, LinkMedium::FiberMultimode, CableGrade::Om4, 12, 45, Status::Planned, 'Gaine est'],
            [$trunk->name, $trunk->site_id, $trunk->panel_a_id, $trunk->panel_b_id, $trunk->medium, $trunk->grade, $trunk->capacity, $trunk->length_m, $trunk->status, $trunk->description],
        );

        $entry = $this->lastEntry(ActivityEvent::TrunkCreated);

        $this->assertSame('R-01 (Siège)', $entry->getProperty('label'));
        $this->assertSame(
            [
                'name' => 'R-01',
                'panel_1' => 'Bâtiment principal › Rez-de-chaussée › Local technique › PB-A',
                'panel_2' => 'Bâtiment principal › 1er étage › Placard technique › PB-B',
                'cable' => 'fiber_multimode', 'grade' => 'om4', 'capacity' => 12, 'length_m' => 45, 'status' => 'planned', 'description' => 'Gaine est',
            ],
            $entry->attribute_changes?->toArray()['attributes'],
        );

        // The least a trunk needs: a site is never given, it is the one of
        // the panels.
        $this->actingAs($this->editor)
            ->post(route('trunks.store'), ['name' => 'R-02', 'panel_a_id' => $this->far->id, 'panel_b_id' => $this->near->id, 'medium' => 'copper', 'status' => 'active', 'site_id' => $this->elsewhere()->siteId()])
            ->assertSessionHasNoErrors();

        $this->assertSame($this->office->id, Trunk::query()->where('name', 'R-02')->value('site_id'));
    }

    public function test_the_shape_of_a_trunk_is_checked(): void
    {
        foreach ([
            ['name', ['name' => '']],
            ['name', ['name' => str_repeat('a', 65)]],
            ['panel_a_id', ['panel_a_id' => '']],
            ['panel_b_id', ['panel_b_id' => 'PB-B']],
            ['medium', ['medium' => '']],
            // What is not laid in a wall.
            ['medium', ['medium' => 'dac']],
            ['medium', ['medium' => 'aoc']],
            ['medium', ['medium' => 'other']],
            ['grade', ['medium' => 'copper', 'grade' => 'om4']],
            ['capacity', ['capacity' => 0]],
            ['capacity', ['capacity' => 1000]],
            ['length_m', ['length_m' => 0]],
            ['length_m', ['length_m' => 100000]],
            ['status', ['status' => 'broken']],
            ['description', ['description' => str_repeat('a', 1001)]],
        ] as [$field, $overrides]) {
            $this->assertRefused($this->create($overrides), $field);
        }

        $this->assertDatabaseCount('trunks', 0);

        $this->create(['name' => str_repeat('a', 64), 'capacity' => 999, 'length_m' => 99999, 'description' => str_repeat('b', 1000)])->assertSessionHasNoErrors();
    }

    public function test_the_two_panels_of_a_trunk_are_different_of_one_site_and_not_retired(): void
    {
        $this->assertRefused($this->create(['panel_b_id' => $this->near->id]), 'panel_b_id', 'Une rocade joint deux panneaux différents : choisissez un autre panneau que PB-A.');
        $this->assertRefused(
            $this->create(['panel_b_id' => $this->elsewhere()->id]),
            'panel_b_id',
            'Le panneau PB-A est sur le site Siège, le panneau PB-AT sur le site Atelier : une rocade ne relie pas deux sites.',
        );
        $this->assertRefused($this->create(['panel_a_id' => 999999]), 'panel_a_id', "Ce panneau de brassage n'existe plus.");

        $this->far->update(['status' => Status::Retired]);

        $this->assertRefused($this->create(), 'panel_b_id', 'Le panneau PB-B est retiré : choisissez-en un autre.');

        $this->assertDatabaseCount('trunks', 0);
        $this->assertSame(0, $this->countEntries(ActivityEvent::TrunkCreated));
    }

    public function test_the_name_of_a_trunk_is_unique_within_its_site_whatever_its_case(): void
    {
        $this->create()->assertSessionHasNoErrors();

        $this->assertRefused($this->create(['name' => 'r-01']), 'name', 'Le site a déjà une rocade nommée r-01.');

        // Another site has its own names.
        $one = $this->elsewhere();
        $other = PatchPanel::factory()->create(['room_id' => $one->room_id, 'name' => 'PB-AT-2']);

        $this->create(['panel_a_id' => $one->id, 'panel_b_id' => $other->id])->assertSessionHasNoErrors();

        $this->assertDatabaseCount('trunks', 2);
    }

    // --- Update -------------------------------------------------------------------

    public function test_a_trunk_is_changed_and_its_panels_only_while_it_has_no_link(): void
    {
        $trunk = TrunkFactory::between($this->near, $this->far, ['name' => 'R-01', 'medium' => LinkMedium::FiberMultimode, 'grade' => CableGrade::Om3]);
        $third = PatchPanel::factory()->create(['room_id' => $this->firstRack->id, 'name' => 'PB-C']);

        $this->update($trunk, ['name' => 'R-01 bis', 'panel_b_id' => $third->id, 'medium' => 'fiber_multimode', 'grade' => 'om3'])
            ->assertRedirect(route('trunks.show', $trunk))
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.message', 'Rocade modifiée.');

        $this->assertSame(['R-01 bis', $third->id], [$trunk->refresh()->name, $trunk->panel_b_id]);
        $this->assertSame(
            ['name', 'panel_2'],
            array_keys((array) ($this->lastEntry(ActivityEvent::TrunkUpdated)->attribute_changes?->toArray()['attributes'] ?? [])),
        );

        // Changing the type of cable erases a grade that is not sent.
        $this->actingAs($this->editor)
            ->put(route('trunks.update', $trunk), ['name' => 'R-01 bis', 'panel_a_id' => $this->near->id, 'panel_b_id' => $third->id, 'medium' => 'copper', 'status' => 'active'])
            ->assertSessionHasNoErrors();

        $this->assertSame([LinkMedium::Copper, null], [$trunk->refresh()->medium, $trunk->grade]);

        // With a link, the panels stay, and the rest still changes.
        $this->addLinks($trunk, 1, 1, 1)->assertSessionHasNoErrors();

        $this->assertRefused(
            $this->update($trunk, ['panel_b_id' => $this->far->id]),
            'panel_a_id',
            'La rocade R-01 bis a des liens : ses deux panneaux ne changent plus. Retirez d\'abord ses liens.',
        );
        $this->update($trunk, ['name' => 'R-09', 'panel_b_id' => $third->id, 'status' => 'retired'])->assertSessionHasNoErrors();

        $this->assertSame(['R-09', Status::Retired, $third->id], [$trunk->refresh()->name, $trunk->status, $trunk->panel_b_id]);
    }

    // --- Links -----------------------------------------------------------------------

    public function test_links_are_added_as_a_series_and_told_in_one_entry(): void
    {
        $trunk = TrunkFactory::between($this->near, $this->far, ['name' => 'R-01']);

        $this->addLinks($trunk, 3, 1, 4)
            ->assertRedirect(route('trunks.show', $trunk))
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.message', '4 liens ajoutés à la rocade.');

        $this->assertSame(['3-1', '4-2', '5-3', '6-4'], $this->links($trunk));
        $this->assertSame(1, $this->countEntries(ActivityEvent::TrunkLinksAdded));

        $entry = $this->lastEntry(ActivityEvent::TrunkLinksAdded);

        $this->assertSame('R-01 (Siège)', $entry->getProperty('label'));
        $this->assertSame(
            ['trunk_links_count' => 4, 'trunk_links' => 'PB-A 3 ↔ PB-B 1, PB-A 4 ↔ PB-B 2, PB-A 5 ↔ PB-B 3, PB-A 6 ↔ PB-B 4'],
            $entry->attribute_changes?->toArray()['attributes'],
        );

        // Past the last port of a panel, or a shape that is not one.
        $this->assertRefused($this->addLinks($trunk, 7, 5, 3), 'first_port_b', 'La série finirait sur le port 7 de PB-B, au-delà de son dernier port, le 6.');
        $this->assertRefused($this->addLinks($trunk, 0, 5, 1), 'first_port_a');
        $this->assertRefused($this->addLinks($trunk, 1, 5, 97), 'quantity');

        $this->assertSame(4, $trunk->links()->count());
    }

    public function test_a_port_already_taken_at_its_back_refuses_the_whole_series_by_its_name(): void
    {
        $trunk = TrunkFactory::between($this->near, $this->far, ['name' => 'R-01']);
        $other = TrunkFactory::between($this->near, PatchPanel::factory()->create(['room_id' => $this->firstRack->id]), ['name' => 'R-02'], [4 => 1]);
        Jack::factory()->create(['floor_id' => $this->ground->id, 'label' => 'A.03', 'patch_panel_port_id' => $this->port($this->near, 3)->id]);

        $this->assertRefused(
            $this->addLinks($trunk, 2, 1, 4),
            'first_port_a',
            "PB-A 3 (prise A.03), PB-A 4 (rocade R-02) : l'arrière d'un port ne reçoit qu'un câble, choisissez d'autres ports.",
        );

        Jack::factory()->create(['floor_id' => $this->first->id, 'label' => 'B.02', 'patch_panel_port_id' => $this->port($this->far, 2)->id]);

        $this->assertRefused($this->addLinks($trunk, 5, 1, 2), 'first_port_b', "PB-B 2 (prise B.02) : l'arrière d'un port ne reçoit qu'un câble, choisissez d'autres ports.");

        $this->assertSame([], $this->links($trunk));
        $this->assertSame(['4-1'], $this->links($other));
        $this->assertSame(0, $this->countEntries(ActivityEvent::TrunkLinksAdded));
    }

    public function test_links_are_taken_away_and_their_ports_stay(): void
    {
        $trunk = TrunkFactory::between($this->near, $this->far, ['name' => 'R-01'], [1 => 1, 2 => 2, 3 => 3]);
        $other = TrunkFactory::between($this->near, $this->far, ['name' => 'R-02'], [9 => 5]);
        $ids = $trunk->links()->pluck('id')->all();

        $remove = fn (array $links): TestResponse => $this->actingAs($this->editor)->delete(route('trunks.links.destroy-many', $trunk), ['link_ids' => $links]);

        // A link of another trunk: nothing is taken away.
        $this->assertRefused($remove([$ids[0], $other->links()->value('id')]), 'link_ids', 'Certains de ces liens ne sont plus des liens de R-01 : rechargez la page.');
        $this->assertRefused($remove([]), 'link_ids');

        $remove([$ids[2], $ids[0]])->assertSessionHasNoErrors()->assertInertiaFlash('toast.message', '2 liens retirés de la rocade.');

        $this->assertSame(['2-2'], $this->links($trunk));
        $this->assertSame(['9-5'], $this->links($other));
        $this->assertSame(18, PatchPanelPort::query()->count());
        $this->assertSame(1, $this->countEntries(ActivityEvent::TrunkLinksRemoved));
        $this->assertSame(
            ['trunk_links_count' => 2, 'trunk_links' => 'PB-A 1 ↔ PB-B 1, PB-A 3 ↔ PB-B 3'],
            $this->lastEntry(ActivityEvent::TrunkLinksRemoved)->attribute_changes?->toArray()['old'],
        );
    }

    // --- Deletion -------------------------------------------------------------------

    public function test_a_trunk_is_deleted_with_its_links_and_the_ports_stay(): void
    {
        $trunk = TrunkFactory::between($this->near, $this->far, ['name' => 'R-01'], [1 => 1, 2 => 2]);

        $this->actingAs($this->editor)->delete(route('trunks.destroy', $trunk))->assertRedirect(route('trunks.index'))->assertInertiaFlash('toast.message', 'Rocade supprimée.');

        $this->assertSame([0, 0, 0, 18], [Trunk::query()->count(), TrunkLink::query()->count(), TrunkLinkEnd::query()->count(), PatchPanelPort::query()->count()]);

        $entry = $this->lastEntry(ActivityEvent::TrunkDeleted);
        $old = $entry->attribute_changes?->toArray()['old'] ?? [];

        $this->assertSame('R-01 (Siège)', $entry->getProperty('label'));
        $this->assertSame(
            ['Bâtiment principal › Rez-de-chaussée › Local technique › PB-A', 'Bâtiment principal › 1er étage › Placard technique › PB-B', 2],
            [$old['panel_1'] ?? null, $old['panel_2'] ?? null, $old['trunk_links_count'] ?? null],
        );
    }

    // --- What a trunk keeps from being done ------------------------------------------

    public function test_a_panel_a_trunk_ends_on_is_not_deleted_nor_its_linked_ports_taken_away(): void
    {
        $trunk = TrunkFactory::between($this->near, $this->far, ['name' => 'R-01'], [10 => 1, 11 => 2]);

        $resize = fn (int $count): TestResponse => $this->actingAs($this->editor)->put(route('patch-panels.update', $this->near), [
            'name' => 'PB-A', 'port_count' => $count, 'connector' => 'rj45', 'status' => 'active',
        ]);

        $this->assertRefused(
            $resize(9),
            'port_count',
            "Les ports 10 (R-01), 11 (R-01) portent des liens de rocade : ils ne sont pas retirés. Retirez d'abord ces liens de leurs rocades, ou gardez plus de ports.",
        );
        $resize(11)->assertSessionHasNoErrors();

        $delete = fn (): TestResponse => $this->actingAs($this->editor)->delete(route('patch-panels.destroy', $this->far));

        $this->assertRefused($delete(), 'panel', "La rocade R-01 aboutit à ce panneau : supprimez-la d'abord, ou donnez-lui un autre panneau.");

        // Without a link too: the trunk still ends there.
        $trunk->links()->delete();

        $this->assertRefused($delete(), 'panel');

        $trunk->delete();
        $delete()->assertSessionHasNoErrors();

        $this->assertModelMissing($this->far);
    }

    public function test_a_port_in_use_tells_its_cord_and_its_trunk_at_once(): void
    {
        TrunkFactory::between($this->near, $this->far, ['name' => 'R-01'], [10 => 1]);

        $device = Device::factory()->create(['site_id' => $this->office->id, 'name' => 'sw-01']);
        $ports = PortFactory::series(DeviceMember::factory()->primary()->create(['device_id' => $device->id]), 2);

        PatchCordFactory::between($this->port($this->near, 10), $ports[0]);
        PatchCordFactory::between($this->port($this->near, 12), $ports[1]);

        $this->assertRefused(
            $this->actingAs($this->editor)->put(route('patch-panels.update', $this->near), ['name' => 'PB-A', 'port_count' => 9, 'connector' => 'rj45', 'status' => 'active']),
            'port_count',
            "Les ports 10, 12 ont une prise ou un cordon : ils ne sont pas retirés. Détachez les prises et retirez les cordons d'abord, ou gardez plus de ports. Le port 10 (R-01) porte un lien de rocade : il n'est pas retiré. Retirez d'abord ce lien de sa rocade, ou gardez plus de ports.",
        );
        $this->assertRefused(
            $this->actingAs($this->editor)->delete(route('patch-panels.destroy', $this->near)),
            'panel',
            "Les ports 10, 12 de ce panneau ont une prise ou un cordon : détachez les prises et retirez les cordons d'abord. La rocade R-01 aboutit à ce panneau : supprimez-la d'abord, ou donnez-lui un autre panneau.",
        );

        $this->assertModelExists($this->near);
    }

    public function test_a_panel_that_loses_ports_while_a_series_is_being_written_refuses_the_whole_series(): void
    {
        $trunk = TrunkFactory::between($this->near, $this->far, ['name' => 'R-01']);

        // Once the trunk is read with its first panel, that panel goes from
        // 12 ports to 8, as another editor would do it.
        $shrunk = false;

        Building::retrieved(function () use (&$shrunk): void {
            if (! $shrunk) {
                $shrunk = true;

                PatchPanelPort::query()->where('patch_panel_id', $this->near->id)->where('number', '>', 8)->delete();
                PatchPanel::query()->whereKey($this->near->id)->update(['port_count' => 8]);
            }
        });

        try {
            app(Trunks::class)->addLinks($trunk, 6, 1, 5, Actor::console());
            $this->fail('The series was written.');
        } catch (ValidationException $exception) {
            $this->assertSame(['first_port_a' => ['La série finirait sur le port 10 de PB-A, au-delà de son dernier port, le 8.']], $exception->errors());
        }

        $this->assertTrue($shrunk);
        $this->assertSame(0, TrunkLink::query()->count());
    }

    public function test_a_jack_is_not_cabled_to_a_port_that_has_a_link_of_a_trunk(): void
    {
        TrunkFactory::between($this->near, $this->far, ['name' => 'R-01'], [5 => 1, 6 => 2]);

        $refusal = "Le port PB-A 5 porte un lien de la rocade R-01 : l'arrière d'un port ne reçoit qu'un câble.";
        $jack = Jack::factory()->create(['floor_id' => $this->ground->id, 'label' => 'A.01']);

        $this->assertRefused($this->actingAs($this->editor)->put(route('patch-panel-ports.jack.update', $this->port($this->near, 5)), ['jack_id' => $jack->id]), 'jack_id', $refusal);
        $this->assertRefused(
            $this->actingAs($this->editor)->put(route('jacks.update', $jack), ['label' => 'A.01', 'status' => 'active', 'patch_panel_port_id' => $this->port($this->near, 5)->id]),
            'patch_panel_port_id',
            $refusal,
        );
        $this->assertRefused(
            $this->actingAs($this->editor)->post(route('jacks.series.store', $this->ground), [
                'prefix' => 'A.', 'first_number' => 4, 'last_number' => 7, 'digits' => 2, 'patch_panel_id' => $this->near->id, 'first_port' => 4, 'status' => 'active',
            ]),
            'first_port',
            "Les ports 5 (R-01), 6 (R-01) de PB-A portent des liens de rocade : l'arrière d'un port ne reçoit qu'un câble.",
        );

        $this->assertNull($jack->refresh()->patch_panel_port_id);
        $this->assertDatabaseCount('jacks', 1);

        // Nor is it offered: the windows of jacks list the ports free at
        // their back.
        $this->actingAs($this->editor)
            ->get(route('jacks.index', ['panels' => $this->office->id]))
            ->assertInertia(fn (Assert $page) => $page->reloadOnly('panelChoices', function (Assert $reload): void {
                /** @var array<string, list<array{id: int, number: int}>> $free */
                $free = array_column($reload->toArray()['props']['panelChoices'], 'free', 'name');

                $this->assertSame([1, 2, 3, 4, 7, 8, 9, 10, 11, 12], array_column($free['PB-A'], 'number'));
                $this->assertSame([3, 4, 5, 6], array_column($free['PB-B'], 'number'));
            }));
    }

    public function test_the_back_of_a_port_is_looked_at_again_when_it_is_written(): void
    {
        // Both services read what is at the back of a port as it is stored
        // then: whichever comes second is refused.
        $trunk = TrunkFactory::between($this->near, $this->far, ['name' => 'R-01']);
        $jack = Jack::factory()->create(['floor_id' => $this->ground->id, 'label' => 'A.01']);
        $actor = Actor::console();

        app(Jacks::class)->attach($this->port($this->near, 1), $jack->id, $actor);

        $this->assertThrows(fn () => app(Trunks::class)->addLinks($trunk, 1, 1, 1, $actor), ValidationException::class);

        app(Trunks::class)->addLinks($trunk, 2, 1, 1, $actor);
        app(Jacks::class)->detach($this->port($this->near, 1), $actor);

        $this->assertThrows(fn () => app(Jacks::class)->attach($this->port($this->near, 2), $jack->id, $actor), ValidationException::class);
    }

    public function test_the_database_keeps_the_rules_it_can(): void
    {
        $trunk = TrunkFactory::between($this->near, $this->far, ['name' => 'R-01'], [1 => 1]);
        $link = $trunk->links()->value('id');
        $stamps = ['created_at' => now(), 'updated_at' => now()];

        foreach ([
            // The same panel twice, and a name taken on the site.
            fn () => DB::table('trunks')->insert(['site_id' => $this->office->id, 'name' => 'R-02', 'panel_a_id' => $this->near->id, 'panel_b_id' => $this->near->id, 'medium' => 'copper', ...$stamps]),
            fn () => DB::table('trunks')->insert(['site_id' => $this->office->id, 'name' => 'R-01', 'panel_a_id' => $this->near->id, 'panel_b_id' => $this->far->id, 'medium' => 'copper', ...$stamps]),
            // A third end, a second end 1, and a port in a second link.
            fn () => DB::table('trunk_link_ends')->insert(['trunk_link_id' => $link, 'patch_panel_port_id' => $this->port($this->near, 2)->id, 'end' => 3, ...$stamps]),
            fn () => DB::table('trunk_link_ends')->insert(['trunk_link_id' => $link, 'patch_panel_port_id' => $this->port($this->near, 2)->id, 'end' => 1, ...$stamps]),
            fn () => DB::table('trunk_link_ends')->insert(['trunk_link_id' => TrunkLink::query()->create(['trunk_id' => $trunk->id])->id, 'patch_panel_port_id' => $this->port($this->near, 1)->id, 'end' => 1, ...$stamps]),
            // A port that has a link, a panel and a site that have a trunk.
            fn () => $this->port($this->near, 1)->delete(),
            fn () => $this->near->delete(),
            fn () => DB::table('sites')->where('id', $this->office->id)->delete(),
        ] as $index => $write) {
            try {
                DB::transaction($write);
                $this->fail("Attempt {$index} was accepted by the database.");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // --- Pages ----------------------------------------------------------------------

    public function test_the_list_shows_each_trunk_with_its_panels_and_is_filtered_by_site_and_by_status(): void
    {
        TrunkFactory::between($this->near, $this->far, ['name' => 'R-10', 'status' => Status::Retired]);
        TrunkFactory::between($this->near, $this->far, ['name' => 'R-2', 'medium' => LinkMedium::FiberSinglemode, 'grade' => CableGrade::Os2], [1 => 1, 2 => 2]);
        $one = $this->elsewhere();
        TrunkFactory::between($one, PatchPanel::factory()->create(['room_id' => $one->room_id]), ['name' => 'R-01']);

        $names = function (array $filters): array {
            $found = [];

            $this->actingAs($this->reader())->get(route('trunks.index', $filters))->assertOk()->assertInertia(function (Assert $page) use (&$found): void {
                $page->component('trunks/Index')->where('total', 3);
                $found = array_column($page->toArray()['props']['trunks'], 'name');
            });

            return $found;
        };

        // By site, then by name, a number read as a number.
        $this->assertSame(['R-01', 'R-2', 'R-10'], $names([]));
        $this->assertSame(['R-2', 'R-10'], $names(['site' => $this->office->id]));
        $this->assertSame(['R-10'], $names(['status' => 'retired']));

        $this->actingAs($this->reader())
            ->get(route('trunks.index', ['site' => $this->office->id, 'status' => 'active']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('trunks.0.medium_label', 'Fibre monomode OS2')
                ->where('trunks.0.links_count', 2)
                ->where('trunks.0.site.name', 'Siège')
                ->where('trunks.0.status_label', 'Active')
                ->where('trunks.0.panels.0', ['id' => $this->near->id, 'name' => 'PB-A', 'place' => 'Bâtiment principal › Rez-de-chaussée › Local technique', 'port_count' => 12, 'connector_label' => 'RJ45'])
                ->where('trunks.0.panels.1.place', 'Bâtiment principal › 1er étage › Placard technique'));
    }

    public function test_the_window_lists_the_panels_of_the_site_that_are_not_retired_by_room(): void
    {
        PatchPanel::factory()->create(['room_id' => $this->groundRack->id, 'name' => 'PB-OLD', 'status' => Status::Retired]);
        PatchPanel::factory()->create(['room_id' => $this->groundRack->id, 'name' => 'ODF-1', 'connector' => PanelConnector::Lc]);
        $this->elsewhere();

        $this->actingAs($this->editor)
            ->get(route('trunks.index', ['panels' => $this->office->id]))
            ->assertInertia(fn (Assert $page) => $page
                // Nothing is looked for until the window asks.
                ->missing('sitePanels')
                ->has('trunkMedia', 3)
                ->reloadOnly('sitePanels', fn (Assert $reload) => $reload->where('sitePanels', [
                    ['room' => $this->groundRack->id, 'place' => 'Bâtiment principal › Rez-de-chaussée › Local technique', 'panels' => [
                        ['id' => PatchPanel::query()->where('name', 'ODF-1')->value('id'), 'name' => 'ODF-1', 'port_count' => 24, 'connector_label' => 'Fibre LC'],
                        ['id' => $this->near->id, 'name' => 'PB-A', 'port_count' => 12, 'connector_label' => 'RJ45'],
                    ]],
                    ['room' => $this->firstRack->id, 'place' => 'Bâtiment principal › 1er étage › Placard technique', 'panels' => [
                        ['id' => $this->far->id, 'name' => 'PB-B', 'port_count' => 6, 'connector_label' => 'RJ45'],
                    ]],
                ])));
    }

    public function test_the_page_of_a_trunk_shows_its_links_face_to_face_and_the_panel_where_its_ports_lead(): void
    {
        $trunk = TrunkFactory::between($this->near, $this->far, ['name' => 'R-01'], [4 => 2, 3 => 1]);
        $switch = Device::factory()->create(['site_id' => $this->office->id, 'name' => 'sw-coeur-01', 'type' => DeviceType::Switch]);
        $port = PortFactory::series(DeviceMember::factory()->primary()->create(['device_id' => $switch->id]), 1)[0];
        PatchCordFactory::between($this->port($this->near, 3), $port);

        $this->actingAs($this->reader())
            ->get(route('trunks.show', $trunk))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('trunks/Show')
                ->where('trunk.name', 'R-01')
                ->where('links.0.ends.0.name', 'PB-A 3')
                ->where('links.0.ends.0.front', ['device' => ['id' => $switch->id, 'name' => 'sw-coeur-01'], 'port' => ['id' => $port->id, 'name' => '1/0/1']])
                ->where('links.0.ends.1.name', 'PB-B 1')
                ->where('links.0.ends.1.front', null)
                ->where('links.1.ends.0.name', 'PB-A 4')
                ->where('backs.0.2', ['number' => 3, 'cable' => 'R-01'])
                ->where('backs.0.4', ['number' => 5, 'cable' => null])
                ->has('backs.1', 6)
                ->where('deviations', []));

        // On the page of the panel, the port at the other end with its room.
        $this->actingAs($this->reader())
            ->get(route('patch-panels.show', $this->far))
            ->assertInertia(fn (Assert $page) => $page
                ->where('panel.occupied', 2)
                ->where('ports.0.jack', null)
                ->where('ports.0.trunk_link.trunk', ['id' => $trunk->id, 'name' => 'R-01'])
                ->where('ports.0.trunk_link.opposite.name', 'PB-A 3')
                ->where('ports.0.trunk_link.opposite.place', 'Bâtiment principal › Rez-de-chaussée › Local technique')
                ->missing('ports.2.trunk_link'));
    }

    // --- The connector of its panels --------------------------------------------------

    public function test_a_trunk_that_is_not_what_the_connector_of_a_panel_takes_is_a_deviation_on_both_pages(): void
    {
        $shown = function (string $url): array {
            $found = [];

            $this->actingAs($this->reader())->get($url)->assertInertia(function (Assert $page) use (&$found): void {
                $found = $page->toArray()['props']['deviations'];
            });

            return $found;
        };

        $trunk = TrunkFactory::between($this->near, $this->far, ['name' => 'R-01', 'medium' => LinkMedium::FiberMultimode, 'grade' => CableGrade::Om4]);
        $this->near->update(['connector' => PanelConnector::Lc]);

        // Fibre on an RJ45 panel: told on the trunk and on that panel only.
        $expected = [['kind' => 'trunk_connector', 'reason' => 'R-01 en fibre multimode, PB-B en RJ45']];

        $this->assertSame($expected, $shown(route('trunks.show', $trunk)));
        $this->assertSame($expected, $shown(route('patch-panels.show', $this->far)));
        $this->assertSame([], $shown(route('patch-panels.show', $this->near)));

        // Copper on each fibre connector.
        $trunk->update(['medium' => LinkMedium::Copper, 'grade' => null]);

        foreach (['lc' => 'fibre LC', 'sc' => 'fibre SC', 'st' => 'fibre ST', 'mpo' => 'fibre MPO'] as $connector => $name) {
            $this->near->update(['connector' => $connector]);

            $this->assertSame([['kind' => 'trunk_connector', 'reason' => 'R-01 en cuivre, PB-A en '.$name]], $shown(route('patch-panels.show', $this->near)));
        }

        // Nothing is known of another connector; a retired trunk is only
        // kept for the record.
        $this->near->update(['connector' => PanelConnector::Other]);

        $this->assertSame([], $shown(route('trunks.show', $trunk)));

        $this->near->update(['connector' => PanelConnector::Lc]);
        $trunk->update(['status' => Status::Retired]);

        $this->assertSame([], $shown(route('trunks.show', $trunk)));
    }

    public function test_the_activity_log_shows_the_events_of_a_trunk_in_words(): void
    {
        $this->create(['medium' => 'fiber_singlemode', 'grade' => 'os2', 'capacity' => 24, 'length_m' => 120])->assertSessionHasNoErrors();
        $trunk = Trunk::query()->sole();
        $this->addLinks($trunk, 1, 1, 1)->assertSessionHasNoErrors();

        $this->actingAs($this->admin())
            ->get(route('activity-log.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('entries.data.0.event_label', 'Liens de rocade ajoutés')
                ->where('entries.data.0.changes', [
                    ['field' => 'Nombre de liens', 'old' => null, 'new' => '1'],
                    ['field' => 'Liens', 'old' => null, 'new' => 'PB-A 1 ↔ PB-B 1'],
                ])
                ->where('entries.data.1.event_label', 'Rocade créée')
                ->where('entries.data.1.subject.title', 'R-01 (Siège)')
                ->where('entries.data.1.changes.3', ['field' => 'Type de câble', 'old' => null, 'new' => 'Fibre monomode'])
                ->where('entries.data.1.changes.4', ['field' => 'Catégorie', 'old' => null, 'new' => 'OS2'])
                // A trunk is feminine: its status agrees with it.
                ->where('entries.data.1.changes.7', ['field' => 'Statut', 'old' => null, 'new' => 'Active']));
    }
}
