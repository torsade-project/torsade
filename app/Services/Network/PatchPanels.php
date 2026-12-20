<?php

// torsade/app/Services/Network/PatchPanels.php

namespace App\Services\Network;

use App\Enums\ActivityEvent;
use App\Models\PatchPanel;
use App\Models\PatchPanelPort;
use App\Models\Room;
use App\Models\Trunk;
use App\Services\Network\Concerns\PhrasesMessages;
use App\Services\Network\Concerns\RetriesCrossedWrites;
use App\Services\Network\Concerns\TranslatesUniqueViolations;
use App\Support\Actor;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Every change to the patch panels goes through this class, whether it
 * comes from the interface or from a command: the rules are enforced here
 * and each change is written to the activity log.
 *
 * The ports of a panel are numbered from 1 to its number of ports and are
 * made with it: they are not told one by one in the activity log, but by
 * that number, in the entry of the panel, when the panel is created, when
 * the number changes and when the panel is deleted.
 *
 * A port that has a jack or a cord is not taken away, and the panel that
 * holds it is not deleted: the jack is detached, and the cord removed,
 * first. Nor is a port that has a link of a trunk, nor a panel a trunk ends
 * on, even one without a link: the refusal names the trunk. Everything that
 * is in the way is told at once.
 *
 * Both lock the ports of the panel, which something may be laid on at the
 * same time from its other end: the database then gives one of the two up,
 * and it is replayed.
 *
 * @phpstan-type PanelData array{name: string, port_count: int, connector: string, category?: string|null, status: string, description?: string|null}
 */
final class PatchPanels
{
    use PhrasesMessages;
    use RetriesCrossedWrites;
    use TranslatesUniqueViolations;

    /**
     * How many ports a refusal names at most: the others are counted.
     */
    public const int NAMED = 10;

    public function __construct(
        private readonly ChangeLog $log,
        private readonly PanelPortCables $cables,
    ) {}

    /**
     * A panel kept in a room, with its ports.
     *
     * @param  PanelData  $data
     *
     * @throws ValidationException Messages are keyed by field.
     */
    public function create(Room $room, array $data, Actor $actor): PatchPanel
    {
        return DB::transaction(function () use ($room, $data, $actor): PatchPanel {
            $room->loadMissing('floor.building.site');

            $panel = new PatchPanel($this->values($data));
            $panel->room()->associate($room);

            $this->save($panel);
            $this->addPorts($panel, 1, $panel->port_count);

            $this->log->created(ActivityEvent::PatchPanelCreated, $panel, $actor);

            return $panel;
        });
    }

    /**
     * Change a panel. More ports adds them after the last one; fewer takes
     * the last ones away, unless one of them has a jack, a cord or a link of
     * a trunk.
     *
     * @param  PanelData  $data
     *
     * @throws ValidationException Messages are keyed by field.
     */
    public function update(PatchPanel $panel, array $data, Actor $actor): void
    {
        $this->replayingCrossedWrites(function () use ($panel, $data, $actor): void {
            $panel = PatchPanel::query()->with('room.floor.building.site')->whereKey($panel->getKey())->lockForUpdate()->firstOrFail();

            $before = $panel->auditValues();
            $count = $data['port_count'];

            if ($count < $panel->port_count) {
                [$busy, $trunked] = $this->busy($panel, $count);

                $this->refuse('port_count', [
                    $busy === [] ? null : trans_choice(
                        'The port :ports has a jack or a cord: it is not taken away. Detach the jack and remove the cord first, or keep more ports.|The ports :ports have a jack or a cord: they are not taken away. Detach the jacks and remove the cords first, or keep more ports.',
                        count($busy),
                        ['ports' => $this->numbers($busy)],
                    ),
                    $trunked === [] ? null : trans_choice(
                        'The port :ports has a link of a trunk: it is not taken away. Take the link away from its trunk first, or keep more ports.|The ports :ports have links of trunks: they are not taken away. Take the links away from their trunks first, or keep more ports.',
                        count($trunked),
                        ['ports' => $this->enumerate($trunked, self::NAMED)],
                    ),
                ]);

                $panel->ports()->where('number', '>', $count)->delete();
            } elseif ($count > $panel->port_count) {
                $this->addPorts($panel, $panel->port_count + 1, $count);
            }

            $panel->fill($this->values($data));

            $this->save($panel);

            $this->log->updated(ActivityEvent::PatchPanelUpdated, $panel, $before, $actor);
        }, 'port_count');
    }

    /**
     * Delete a panel with its ports, once none of them has a jack or a cord
     * and no trunk ends on it.
     *
     * @throws ValidationException
     */
    public function delete(PatchPanel $panel, Actor $actor): void
    {
        $this->replayingCrossedWrites(function () use ($panel, $actor): void {
            $panel = PatchPanel::query()->with('room.floor.building.site')->whereKey($panel->getKey())->lockForUpdate()->firstOrFail();

            [$busy] = $this->busy($panel, 0);

            // A trunk ends on a panel as soon as it is laid, with or without
            // a link.
            /** @var list<string> $trunks */
            $trunks = Trunk::query()
                ->where(fn ($query) => $query->where('panel_a_id', $panel->id)->orWhere('panel_b_id', $panel->id))
                ->orderBy('name')
                ->lockForUpdate()
                ->pluck('name')
                ->all();

            $this->refuse('panel', [
                $busy === [] ? null : trans_choice(
                    'The port :ports of this panel has a jack or a cord: detach the jack and remove the cord first.|The ports :ports of this panel have a jack or a cord: detach the jacks and remove the cords first.',
                    count($busy),
                    ['ports' => $this->numbers($busy)],
                ),
                $trunks === [] ? null : trans_choice(
                    'The trunk :trunks ends on this panel: delete it first, or give it another panel.|The trunks :trunks end on this panel: delete them first, or give them another panel.',
                    count($trunks),
                    ['trunks' => $this->enumerate($trunks, self::NAMED)],
                ),
            ]);

            // One entry for the panel and its ports, told by their number.
            $this->log->deleted(ActivityEvent::PatchPanelDeleted, $panel, $actor);

            // Its ports go with it.
            $panel->delete();
        }, 'panel');
    }

    /**
     * Refuse with every reason there is, if any, one after the other.
     *
     * @param  list<string|null>  $reasons
     *
     * @throws ValidationException
     */
    private function refuse(string $field, array $reasons): void
    {
        $told = array_filter($reasons);

        if ($told !== []) {
            throw ValidationException::withMessages([$field => implode(' ', $told)]);
        }
    }

    /**
     * What the ports numbered after a given number have: the numbers of
     * those that have a jack or a cord, then each of those that has a link
     * of a trunk, with the name of the trunk, "20 (R-01)", a port in use
     * being in both. The ports are kept from other changes until the end of
     * the transaction, and what they have is read once they are.
     *
     * @return array{0: list<int>, 1: list<string>}
     */
    private function busy(PatchPanel $panel, int $after): array
    {
        $ports = $panel->ports()->where('number', '>', $after)->lockForUpdate()->get();

        $taken = $this->cables->jacks($ports) + $this->cables->fronts($ports);
        $trunks = $this->cables->trunks($ports);

        $busy = [];
        $trunked = [];

        foreach ($ports as $port) {
            if (isset($taken[$port->id])) {
                $busy[] = $port->number;
            }

            if (isset($trunks[$port->id])) {
                $trunked[] = $port->number.' ('.$trunks[$port->id].')';
            }
        }

        return [$busy, $trunked];
    }

    /**
     * Numbers of ports in a sentence: ten of them at most, then how many
     * are left out.
     *
     * @param  list<int>  $numbers
     */
    private function numbers(array $numbers): string
    {
        return $this->enumerate(array_map(strval(...), $numbers), self::NAMED);
    }

    /**
     * Ports numbered from one number to another, after those the panel has.
     */
    private function addPorts(PatchPanel $panel, int $from, int $to): void
    {
        $now = now();

        PatchPanelPort::query()->insert(array_map(
            fn (int $number): array => ['patch_panel_id' => $panel->id, 'number' => $number, 'created_at' => $now, 'updated_at' => $now],
            range($from, $to),
        ));
    }

    /**
     * The name is unique within the room: the database refuses a second
     * one, whatever its case.
     *
     * @throws ValidationException
     */
    private function save(PatchPanel $panel): void
    {
        $this->guardingUniqueness(fn (): bool => $panel->save(), [
            'patch_panels_room_id_name_unique' => ['name', __('The room already has a patch panel named :name.', ['name' => $panel->name])],
        ]);
    }

    /**
     * @param  PanelData  $data
     * @return array{name: string, port_count: int, connector: string, category: string|null, status: string, description: string|null}
     */
    private function values(array $data): array
    {
        return [
            'name' => trim($data['name']),
            'port_count' => $data['port_count'],
            'connector' => $data['connector'],
            'category' => $this->blankToNull($data['category'] ?? null),
            'status' => $data['status'],
            'description' => $this->blankToNull($data['description'] ?? null),
        ];
    }

    private function blankToNull(?string $value): ?string
    {
        return $value === null || trim($value) === '' ? null : trim($value);
    }
}
