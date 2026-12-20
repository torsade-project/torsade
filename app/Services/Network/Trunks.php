<?php

// torsade/app/Services/Network/Trunks.php

namespace App\Services\Network;

use App\Enums\ActivityEvent;
use App\Enums\CableGrade;
use App\Enums\Status;
use App\Models\PatchPanel;
use App\Models\PatchPanelPort;
use App\Models\Trunk;
use App\Models\TrunkLink;
use App\Models\TrunkLinkEnd;
use App\Services\Network\Concerns\PhrasesMessages;
use App\Services\Network\Concerns\RetriesCrossedWrites;
use App\Services\Network\Concerns\TranslatesUniqueViolations;
use App\Support\Actor;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Every change to the trunks and to their links goes through this class,
 * whether it comes from the interface or from a command: the rules are
 * enforced here and each change is written to the activity log.
 *
 * A trunk joins two different patch panels of one site, which is its own.
 * Once it has a link, its panels do not change. Its links join each a port
 * of the first panel to a port of the second, one for one; they are added
 * as a series, consecutive ports on each side, all of them or none, and
 * taken away one or several at a time: one entry of the activity log, on
 * the trunk, for each series.
 *
 * The back of a port of a panel takes one cable, the horizontal cable of a
 * jack or a link of a trunk. The rows of the ports are locked, and what is
 * at their back is read again as it is stored then. A write the database
 * gives up for a crossing one is replayed.
 *
 * @phpstan-type TrunkData array{name: string, panel_a_id: int, panel_b_id: int, medium: string, grade?: string|null, capacity?: int|null, length_m?: int|null, status: string, description?: string|null}
 */
final class Trunks
{
    use PhrasesMessages;
    use RetriesCrossedWrites;
    use TranslatesUniqueViolations;

    /**
     * What a trunk is read with to be told in the activity log: its site,
     * and where its two panels are.
     *
     * @var list<string>
     */
    private const array LOGGED = ['site', 'panelA.room.floor.building', 'panelB.room.floor.building'];

    public function __construct(
        private readonly ChangeLog $log,
        private readonly PanelPortCables $cables,
    ) {}

    /**
     * A trunk between two panels, without a link yet.
     *
     * @param  TrunkData  $data
     *
     * @throws ValidationException Messages are keyed by field.
     */
    public function create(array $data, Actor $actor): Trunk
    {
        return $this->replayingCrossedWrites(function () use ($data, $actor): Trunk {
            $trunk = new Trunk;

            $this->joinPanels($trunk, $data['panel_a_id'], $data['panel_b_id']);
            $trunk->fill($this->values($data));
            $this->save($trunk);

            $this->log->created(ActivityEvent::TrunkCreated, $trunk, $actor);

            return $trunk;
        }, 'name');
    }

    /**
     * Change a trunk. Its two panels change as long as it has no link.
     *
     * A grade goes with its type of cable: left out of what is given, the
     * one the trunk has is kept as long as it is a grade of that type, and
     * erased with the change of type otherwise.
     *
     * @param  TrunkData  $data
     *
     * @throws ValidationException Messages are keyed by field.
     */
    public function update(Trunk $trunk, array $data, Actor $actor): void
    {
        $this->replayingCrossedWrites(function () use ($trunk, $data, $actor): void {
            $trunk = Trunk::query()->with(self::LOGGED)->whereKey($trunk->getKey())->lockForUpdate()->firstOrFail();

            $before = $trunk->auditValues();

            if ([$data['panel_a_id'], $data['panel_b_id']] !== [$trunk->panel_a_id, $trunk->panel_b_id]) {
                if ($trunk->links()->lockForUpdate()->exists()) {
                    throw ValidationException::withMessages([
                        'panel_a_id' => __('The trunk :trunk has links: its two panels no longer change. Take its links away first.', ['trunk' => $trunk->name]),
                    ]);
                }

                $this->joinPanels($trunk, $data['panel_a_id'], $data['panel_b_id']);
            }

            $trunk->fill($this->values([...$data, 'grade' => array_key_exists('grade', $data) ? $data['grade'] : $trunk->grade?->value]));
            $this->save($trunk);

            $this->log->updated(ActivityEvent::TrunkUpdated, $trunk, $before, $actor);
        }, 'name');
    }

    /**
     * Delete a trunk with its links: the ports of its panels stay, free at
     * their back. One entry of the activity log, with how many links it
     * had.
     */
    public function delete(Trunk $trunk, Actor $actor): void
    {
        $this->replayingCrossedWrites(function () use ($trunk, $actor): void {
            $trunk = Trunk::query()->with(self::LOGGED)->whereKey($trunk->getKey())->lockForUpdate()->first();

            // Deleted in the meantime: there is nothing left to do.
            if ($trunk === null) {
                return;
            }

            $this->log->deleted(ActivityEvent::TrunkDeleted, $trunk, $actor, ['trunk_links_count' => $trunk->links()->count()]);

            $trunk->delete();
        }, 'trunk');
    }

    /**
     * Join consecutive ports of the first panel of a trunk to as many
     * consecutive ports of the second, from a first port on each: all of
     * them, or none.
     *
     * @return int How many links were added.
     *
     * @throws ValidationException Messages are keyed by field.
     */
    public function addLinks(Trunk $trunk, int $firstPortA, int $firstPortB, int $quantity, Actor $actor): int
    {
        return $this->replayingCrossedWrites(function () use ($trunk, $firstPortA, $firstPortB, $quantity, $actor): int {
            $trunk = Trunk::query()->with(self::LOGGED)->whereKey($trunk->getKey())->lockForUpdate()->firstOrFail();

            // The two panels, locked in one order: neither loses ports until
            // the links are written, and their numbers of ports are those of
            // now.
            $panels = PatchPanel::query()
                ->with('room.floor.building')
                ->whereKey([$trunk->panel_a_id, $trunk->panel_b_id])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $near = $this->freePorts($panels->findOrFail($trunk->panel_a_id), $firstPortA, $quantity, 'first_port_a');
            $far = $this->freePorts($panels->findOrFail($trunk->panel_b_id), $firstPortB, $quantity, 'first_port_b');

            $told = [];

            foreach ($near as $index => $port) {
                $link = new TrunkLink;
                $link->trunk()->associate($trunk);
                $link->save();

                foreach ([[1, $port, 'first_port_a'], [2, $far[$index], 'first_port_b']] as [$number, $one, $field]) {
                    $end = new TrunkLinkEnd(['end' => $number]);
                    $end->link()->associate($link);
                    $end->panelPort()->associate($one);

                    $this->guardingUniqueness(fn (): bool => $end->save(), [
                        'trunk_link_ends_patch_panel_port_id_unique' => [$field, __('A port of these panels was given a trunk in the meantime: reload the page.')],
                    ]);
                }

                $told[] = $port->name().' ↔ '.$far[$index]->name();
            }

            $this->log->noted(ActivityEvent::TrunkLinksAdded, $trunk, [], ['trunk_links_count' => count($told), 'trunk_links' => implode(', ', $told)], $actor);

            return count($told);
        }, 'first_port_a');
    }

    /**
     * Take links of a trunk away: their ports stay, free at their back. One
     * entry of the activity log for all of them.
     *
     * @param  list<int>  $linkIds
     * @return int How many links were taken away.
     *
     * @throws ValidationException When one of them is no longer a link of the trunk.
     */
    public function removeLinks(Trunk $trunk, array $linkIds, Actor $actor): int
    {
        return $this->replayingCrossedWrites(function () use ($trunk, $linkIds, $actor): int {
            $trunk = Trunk::query()->with('site')->whereKey($trunk->getKey())->lockForUpdate()->firstOrFail();

            $links = $trunk->links()->whereKey($linkIds)->with('ends.panelPort.panel')->lockForUpdate()->get();

            if ($links->count() !== count(array_unique($linkIds))) {
                throw ValidationException::withMessages([
                    'link_ids' => __('Some of these links are no longer links of :trunk: reload the page.', ['trunk' => $trunk->name]),
                ]);
            }

            $told = $links
                ->sortBy(fn (TrunkLink $link): int => $link->portAt(1)->number)
                ->map(fn (TrunkLink $link): string => $link->portAt(1)->name().' ↔ '.$link->portAt(2)->name())
                ->implode(', ');

            $this->log->noted(ActivityEvent::TrunkLinksRemoved, $trunk, ['trunk_links_count' => $links->count(), 'trunk_links' => $told], [], $actor);

            $trunk->links()->whereKey($links->modelKeys())->delete();

            return $links->count();
        }, 'link_ids');
    }

    /**
     * Give a trunk its two panels, and the site they are both on.
     *
     * @throws ValidationException
     */
    private function joinPanels(Trunk $trunk, int $firstId, int $secondId): void
    {
        // Locked in one order, whichever is the first of the trunk.
        $panels = PatchPanel::query()
            ->with('room.floor.building.site')
            ->whereKey([$firstId, $secondId])
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $first = $this->usable($panels->get($firstId), 'panel_a_id');
        $second = $this->usable($panels->get($secondId), 'panel_b_id');

        if ($first->is($second)) {
            throw ValidationException::withMessages([
                'panel_b_id' => __('A trunk joins two different panels: choose another panel than :panel.', ['panel' => $first->name]),
            ]);
        }

        if ($first->siteId() !== $second->siteId()) {
            throw ValidationException::withMessages([
                'panel_b_id' => __('The panel :panel is on the site :site, the panel :other on the site :opposite: a trunk does not join two sites.', [
                    'panel' => $first->name,
                    'site' => $first->room->floor->building->site->name,
                    'other' => $second->name,
                    'opposite' => $second->room->floor->building->site->name,
                ]),
            ]);
        }

        $trunk->panelA()->associate($first);
        $trunk->panelB()->associate($second);
        $trunk->site()->associate($first->room->floor->building->site);
    }

    /**
     * A panel a trunk can end on: it exists, and it is not retired.
     *
     * @throws ValidationException
     */
    private function usable(?PatchPanel $panel, string $field): PatchPanel
    {
        if ($panel === null) {
            throw ValidationException::withMessages([$field => __('This patch panel no longer exists.')]);
        }

        if ($panel->status === Status::Retired) {
            throw ValidationException::withMessages([$field => __('The panel :panel is retired: choose another one.', ['panel' => $panel->name])]);
        }

        return $panel;
    }

    /**
     * Consecutive ports of a panel, from a first number, all free at their
     * back: the refusal names each port in the way with what is there, ten
     * of them at most.
     *
     * @return Collection<int, PatchPanelPort>
     *
     * @throws ValidationException
     */
    private function freePorts(PatchPanel $panel, int $first, int $quantity, string $field): Collection
    {
        $last = $first + $quantity - 1;

        if ($last > $panel->port_count) {
            throw ValidationException::withMessages([
                $field => __('The series would end on the port :last of :panel, past its last port, the :max.', [
                    'last' => $last,
                    'panel' => $panel->name,
                    'max' => $panel->port_count,
                ]),
            ]);
        }

        $ports = $panel->ports()->whereBetween('number', [$first, $last])->lockForUpdate()->get()->values();

        $jacks = $this->cables->jacks($ports);
        $trunks = $this->cables->trunks($ports);

        $taken = [];

        foreach ($ports as $port) {
            $port->setRelation('panel', $panel);

            if (isset($jacks[$port->id])) {
                $taken[] = __(':port (jack :jack)', ['port' => $port->name(), 'jack' => $jacks[$port->id]->label]);
            } elseif (isset($trunks[$port->id])) {
                $taken[] = __(':port (trunk :trunk)', ['port' => $port->name(), 'trunk' => $trunks[$port->id]]);
            }
        }

        if ($taken !== []) {
            throw ValidationException::withMessages([
                $field => __(':ports: the back of a port takes one cable, choose other ports.', ['ports' => $this->enumerate($taken)]),
            ]);
        }

        return $ports;
    }

    /**
     * The name is unique within the site: the database refuses a second
     * one, whatever its case.
     *
     * @throws ValidationException
     */
    private function save(Trunk $trunk): void
    {
        $this->guardingUniqueness(fn (): bool => $trunk->save(), [
            'trunks_site_id_name_unique' => ['name', __('The site already has a trunk named :name.', ['name' => $trunk->name])],
        ]);
    }

    /**
     * @param  TrunkData  $data
     * @return array{name: string, medium: string, grade: string|null, capacity: int|null, length_m: int|null, status: string, description: string|null}
     */
    private function values(array $data): array
    {
        $description = trim($data['description'] ?? '');

        return [
            'name' => trim($data['name']),
            'medium' => $data['medium'],
            'grade' => CableGrade::fitting($data['grade'] ?? null, $data['medium']),
            'capacity' => $data['capacity'] ?? null,
            'length_m' => $data['length_m'] ?? null,
            'status' => $data['status'],
            'description' => $description === '' ? null : $description,
        ];
    }
}
