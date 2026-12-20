<?php

// torsade/app/Services/Network/PanelCords.php

namespace App\Services\Network;

use App\Enums\ActivityEvent;
use App\Enums\Status;
use App\Models\PanelCord;
use App\Models\PanelCordEnd;
use App\Models\PatchPanel;
use App\Models\PatchPanelPort;
use App\Services\Network\Concerns\PhrasesMessages;
use App\Services\Network\Concerns\RetriesCrossedWrites;
use App\Services\Network\Concerns\TranslatesUniqueViolations;
use App\Support\Actor;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Every change to the cords between panels goes through this class, whether
 * it comes from the interface or from a command: the rules are enforced
 * here and each cord is written to the activity log, with its two ends.
 *
 * A cord joins the fronts of two different ports of patch panels of one
 * site, of one panel or of two. Consecutive ports of a panel are joined in
 * one go to as many consecutive ports, from a first one: all of them, or
 * none.
 *
 * The front of a port takes one cord, a patch cord towards a device or a
 * cord between panels. The rows of the ports are locked, and what is at
 * their front is read again as it is stored then. A write the database
 * gives up for a crossing one is replayed.
 *
 * @phpstan-type CordData array{color?: string|null, description?: string|null}
 */
final class PanelCords
{
    use PhrasesMessages;
    use RetriesCrossedWrites;
    use TranslatesUniqueViolations;

    /**
     * What a cord is read with to be told in the activity log: where its
     * two ports are.
     *
     * @var list<string>
     */
    private const array LOGGED = ['ends.panelPort.panel.room.floor.building'];

    public function __construct(
        private readonly ChangeLog $log,
        private readonly PanelPortCables $cables,
    ) {}

    /**
     * Join ports of a panel, consecutive, to as many consecutive ports of a
     * panel of its site, the same one included, from a first number. Each
     * cord is one entry of the activity log.
     *
     * @param  list<int>  $panelPortIds
     * @param  CordData  $data
     * @return int How many cords were laid.
     *
     * @throws ValidationException Messages are keyed by field.
     */
    public function create(PatchPanel $panel, array $panelPortIds, int $oppositePanelId, int $firstPort, array $data, Actor $actor): int
    {
        return $this->replayingCrossedWrites(function () use ($panel, $panelPortIds, $oppositePanelId, $firstPort, $data, $actor): int {
            $panel = PatchPanel::query()->with('room.floor.building.site')->whereKey($panel->getKey())->firstOrFail();
            $opposite = $this->opposite($panel, $oppositePanelId);

            [$near, $far] = $this->ports($panel, $panelPortIds, $opposite, $firstPort);

            $this->refuseTaken($near, 'panel_port_ids');
            $this->refuseTaken($far, 'first_port');

            foreach ($near as $index => $port) {
                $cord = new PanelCord([
                    'color' => self::blankToNull($data['color'] ?? null),
                    'description' => self::blankToNull($data['description'] ?? null),
                ]);
                $cord->save();

                $ends = new Collection;

                foreach ([[1, $port, 'panel_port_ids'], [2, $far[$index], 'first_port']] as [$number, $one, $field]) {
                    $end = new PanelCordEnd(['end' => $number]);
                    $end->cord()->associate($cord);
                    $end->panelPort()->associate($one);

                    $this->guardingUniqueness(fn (): bool => $end->save(), [
                        'panel_cord_ends_patch_panel_port_id_unique' => [$field, __('A port of the panel was patched in the meantime: reload the page.')],
                    ]);

                    $ends->push($end);
                }

                $cord->setRelation('ends', $ends);

                // One entry per cord, as one per patch cord.
                $this->log->created(ActivityEvent::PanelCordCreated, $cord, $actor);
            }

            return $near->count();
        }, 'panel_port_ids');
    }

    /**
     * Change the colour and the description of a cord. Its two ends do not
     * change: to move a cord, its port is unpatched, then patched again.
     *
     * The cord is given by its identifier: one taken away in the meantime
     * is told in words, as a refusal on the field "cord".
     *
     * @param  CordData  $data
     *
     * @throws ValidationException When the cord was taken away in the meantime.
     */
    public function update(int $cordId, array $data, Actor $actor): void
    {
        $this->replayingCrossedWrites(function () use ($cordId, $data, $actor): void {
            $cord = PanelCord::query()->with(self::LOGGED)->whereKey($cordId)->lockForUpdate()->first();

            if ($cord === null) {
                throw ValidationException::withMessages(['cord' => PatchCords::gone()]);
            }

            $before = $cord->auditValues();

            $cord->fill([
                'color' => self::blankToNull($data['color'] ?? null),
                'description' => self::blankToNull($data['description'] ?? null),
            ])->save();

            $this->log->updated(ActivityEvent::PanelCordUpdated, $cord, $before, $actor);
        }, 'cord');
    }

    /**
     * Take a cord away, from either of its panels: its two ports stay. A
     * cord taken away in the meantime leaves nothing to do.
     */
    public function delete(int $cordId, Actor $actor): void
    {
        $this->replayingCrossedWrites(function () use ($cordId, $actor): void {
            $cord = PanelCord::query()->with(self::LOGGED)->whereKey($cordId)->lockForUpdate()->first();

            if ($cord !== null) {
                $this->remove($cord, $actor);
            }
        }, 'cord');
    }

    /**
     * Take away the cords between panels of the ports given, whichever of
     * their ends is there: a cord between two of these ports is taken away
     * once. To be called in the transaction that unpatches the ports, their
     * rows locked.
     *
     * @param  Collection<int, PatchPanelPort>  $ports
     * @return int How many cords were taken away.
     */
    public function deleteAmong(Collection $ports, Actor $actor): int
    {
        $cords = PanelCord::query()
            ->whereHas('ends', fn ($query) => $query->whereIn('patch_panel_port_id', $ports->modelKeys()))
            ->with(self::LOGGED)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($cords as $cord) {
            $this->remove($cord, $actor);
        }

        return $cords->count();
    }

    private function remove(PanelCord $cord, Actor $actor): void
    {
        $this->log->deleted(ActivityEvent::PanelCordDeleted, $cord, $actor);

        // Its ends go with it.
        $cord->delete();
    }

    /**
     * The panel in front: of the site of the first one, and not retired.
     *
     * @throws ValidationException
     */
    private function opposite(PatchPanel $panel, int $id): PatchPanel
    {
        $opposite = PatchPanel::query()->with('room.floor.building.site')->whereKey($id)->lockForUpdate()->first();

        if ($opposite === null) {
            throw ValidationException::withMessages(['opposite_panel_id' => __('This patch panel no longer exists.')]);
        }

        if ($opposite->siteId() !== $panel->siteId()) {
            throw ValidationException::withMessages([
                'opposite_panel_id' => __('The panel :opposite is on the site :site, the panel :panel on the site :own: a cord does not join two sites.', [
                    'opposite' => $opposite->name,
                    'site' => $opposite->room->floor->building->site->name,
                    'panel' => $panel->name,
                    'own' => $panel->room->floor->building->site->name,
                ]),
            ]);
        }

        if ($opposite->status === Status::Retired) {
            throw ValidationException::withMessages(['opposite_panel_id' => __('The panel :panel is retired: choose another one.', ['panel' => $opposite->name])]);
        }

        return $opposite;
    }

    /**
     * The ports of each side, by number: those given of the first panel,
     * which must follow one another, and as many of the panel in front from
     * a first one. Every row is locked in one go, in one order, so that two
     * series laid from opposite sides do not cross.
     *
     * @param  list<int>  $ids
     * @return array{0: Collection<int, PatchPanelPort>, 1: Collection<int, PatchPanelPort>}
     *
     * @throws ValidationException
     */
    private function ports(PatchPanel $panel, array $ids, PatchPanel $opposite, int $firstPort): array
    {
        $last = $firstPort + count($ids) - 1;

        $locked = PatchPanelPort::query()
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query->where('patch_panel_id', $panel->id)->whereKey($ids))
                ->orWhere(fn ($query) => $query->where('patch_panel_id', $opposite->id)->whereBetween('number', [$firstPort, $last])))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        // Only the ports of the first panel: one of the panel in front given
        // in their place is told as a port that is not there.
        $near = $locked->where('patch_panel_id', $panel->id)->whereIn('id', $ids)->sortBy('number')->values();
        $far = $locked->where('patch_panel_id', $opposite->id)->whereBetween('number', [$firstPort, $last])->sortBy('number')->values();

        if ($near->count() !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['panel_port_ids' => __('Some of these ports are no longer ports of :panel: reload the page.', ['panel' => $panel->name])]);
        }

        $numbers = $near->map(fn (PatchPanelPort $port): int => $port->number)->all();

        if ($numbers !== range($numbers[0], $numbers[0] + count($numbers) - 1)) {
            throw ValidationException::withMessages(['panel_port_ids' => __('The ports of the panel patched in one go follow one another: choose consecutive ports.')]);
        }

        if ($far->count() < count($ids)) {
            throw ValidationException::withMessages([
                'first_port' => __('The series would end on the port :last of :panel, past its last port, the :max.', [
                    'last' => $last,
                    'panel' => $opposite->name,
                    'max' => $opposite->port_count,
                ]),
            ]);
        }

        // Within one panel, a port is not on both sides.
        if ($near->intersect($far)->isNotEmpty()) {
            throw ValidationException::withMessages(['first_port' => __('A cord joins two different ports: choose ports of :panel that are not those ticked.', ['panel' => $panel->name])]);
        }

        foreach ([[$near, $panel], [$far, $opposite]] as [$ports, $owner]) {
            foreach ($ports as $port) {
                $port->setRelation('panel', $owner);
            }
        }

        return [$near, $far];
    }

    /**
     * The front of a port takes one cord: the refusal names the ports in
     * the way and what they are patched to, ten of them at most.
     *
     * @param  Collection<int, PatchPanelPort>  $ports
     *
     * @throws ValidationException
     */
    private function refuseTaken(Collection $ports, string $field): void
    {
        $fronts = $this->cables->fronts($ports);

        $taken = array_values($ports
            ->filter(fn (PatchPanelPort $port): bool => isset($fronts[$port->id]))
            ->map(fn (PatchPanelPort $port): string => __(':port is patched to :target', ['port' => $port->name(), 'target' => $fronts[$port->id]]))
            ->all());

        if ($taken !== []) {
            throw ValidationException::withMessages([
                $field => trans_choice(
                    ':cords: unpatch it first.|:cords: unpatch them first.',
                    count($taken),
                    ['cords' => $this->enumerate($taken)],
                ),
            ]);
        }
    }

    private static function blankToNull(?string $value): ?string
    {
        return $value === null || trim($value) === '' ? null : trim($value);
    }
}
