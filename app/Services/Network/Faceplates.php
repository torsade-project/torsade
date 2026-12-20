<?php

// torsade/app/Services/Network/Faceplates.php

namespace App\Services\Network;

use App\Enums\ActivityEvent;
use App\Enums\FaceplateNumbering;
use App\Enums\PortConnector;
use App\Enums\PortMode;
use App\Enums\Status;
use App\Models\Device;
use App\Models\DeviceMember;
use App\Models\FaceplateBlock;
use App\Models\Port;
use App\Services\Network\Concerns\RetriesCrossedWrites;
use App\Support\Actor;
use App\Support\FaceplateLayout;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The faceplate of each member of a device: its ports placed as on the box,
 * each with what it carries, whether something is plugged into it and
 * whether it is shut down. It shows what is documented, never what a device
 * would answer.
 *
 * Where the ports go is told by the ports themselves, and by the settings of
 * the member where they differ from its box (App\Support\FaceplateLayout).
 * What a port is linked or cabled to, and its deviations, are those the page
 * of the device already works out for the table of its ports: nothing here
 * follows a cable, and showing a faceplate queries nothing.
 *
 * Arranging one goes through this class too: the settings of the member are
 * replaced all at once, under its lock, and each change is written to the
 * activity log.
 *
 * @phpstan-import-type Rows from FaceplateLayout
 * @phpstan-import-type PlacedPort from FaceplateLayout
 *
 * @phpstan-type Cell array{id: int, row: int, column: int, mark: string, connection: string, enabled: bool, content: string|null, link_status: string|null, path: string|null}
 * @phpstan-type Block array{connector: string, connector_label: string, row_count: int, numbering: string, columns: int, arranged: bool, cut: bool, ports: list<Cell>, aggregates: list<array{id: int, name: string, from: int, to: int, line: int}>}
 * @phpstan-type Faceplate array{member_id: int, template: string|null, place: string|null, version: string, counts: array{ports: int, occupied: int, disabled: int, deviations: int}, blocks: list<Block>}
 */
final class Faceplates
{
    use RetriesCrossedWrites;

    /** A cord or an active link uses the port. */
    public const string OCCUPIED = 'occupied';

    /** No cord, and a link that is only planned. */
    public const string PLANNED = 'planned';

    /** Nothing uses the port, a retired link aside. */
    public const string FREE = 'free';

    public function __construct(private readonly ChangeLog $log) {}

    /**
     * The faceplates of a device, in the order of its members.
     *
     * @param  Collection<int, DeviceMember>  $members  With their template, their room and the settings of their faceplate.
     * @param  Collection<int, Port>  $ports  Every port of the device, in the order of its member, with what CablingDeviations::PORT names.
     * @param  array<int, list<array<string, mixed>>>  $deviations  What the table tells about each port, by its identifier.
     * @param  CablingMap  $map  The cabling the page was read with.
     * @return list<Faceplate>
     */
    public function of(Device $device, Collection $members, Collection $ports, array $deviations, CablingMap $map): array
    {
        $byMember = $ports->groupBy('device_member_id');

        return array_values($members->map(function (DeviceMember $member) use ($device, $byMember, $deviations, $map): array {
            /** @var list<Port> $own */
            $own = array_values(($byMember->get($member->id) ?? new Collection)->all());

            return [
                'member_id' => $member->id,
                'template' => $member->template?->name,
                // Only when it is not where its device is.
                'place' => $member->room === null || $member->room_id === $device->room_id ? null : $member->room->path(),
                'version' => self::version($own, $member->faceplateBlocks),
                'counts' => [
                    'ports' => count($own),
                    'occupied' => count(array_filter($own, fn (Port $port): bool => self::connectionOf($port) === self::OCCUPIED)),
                    'disabled' => count(array_filter($own, fn (Port $port): bool => ! $port->enabled)),
                    'deviations' => array_sum(array_map(fn (Port $port): int => count($deviations[$port->id] ?? []), $own)),
                ],
                'blocks' => self::blocksOf($own, self::settingsOf($member->faceplateBlocks), $map),
            ];
        })->all());
    }

    /**
     * @param  list<Port>  $ports
     * @param  array<int, Rows>  $settings
     * @return list<Block>
     */
    private static function blocksOf(array $ports, array $settings, CablingMap $map): array
    {
        $byId = array_combine(array_map(fn (Port $port): int => $port->id, $ports), $ports);

        return array_map(function (array $block) use ($byId, $map): array {
            $ports = array_map(fn (int $id): Port => $byId[$id], $block['ports']);
            $places = FaceplateLayout::places(count($ports), $block['row_count'], $block['numbering']);
            $names = [];

            foreach ($ports as $port) {
                if ($port->aggregate !== null) {
                    $names[$port->aggregate->id] = $port->aggregate->name;
                }
            }

            return [
                'connector' => $block['connector'],
                'connector_label' => __(PortConnector::from($block['connector'])->label()),
                'row_count' => $block['row_count'],
                'numbering' => $block['numbering']->value,
                'columns' => $block['columns'],
                'arranged' => $block['arranged'],
                'cut' => $block['cut'],
                'ports' => array_map(fn (Port $port, array $place): array => self::cell($port, $place, $map), $ports, $places),
                'aggregates' => array_map(
                    fn (array $brace): array => ['id' => $brace['aggregate'], 'name' => $names[$brace['aggregate']], 'from' => $brace['from'], 'to' => $brace['to'], 'line' => $brace['line']],
                    FaceplateLayout::braces(array_map(fn (Port $port): ?int => $port->aggregate?->id, $ports), $places),
                ),
            ];
        }, FaceplateLayout::blocks(self::placed($ports), $settings));
    }

    /**
     * One port on the faceplate.
     *
     * @param  array{row: int, column: int}  $place
     * @return Cell
     */
    private static function cell(Port $port, array $place, CablingMap $map): array
    {
        $link = $port->linkEnd?->link;

        return [
            'id' => $port->id,
            'row' => $place['row'],
            'column' => $place['column'],
            'mark' => FaceplateLayout::mark($port->name),
            'connection' => self::connectionOf($port),
            'enabled' => $port->enabled,
            'content' => self::contentOf($port),
            // Told when the link is not in use: planned, or retired.
            'link_status' => $link === null || $link->status === Status::Active ? null : (string) __($link->status->label(feminine: true)),
            'path' => self::pathOf($port, $map),
        ];
    }

    /**
     * Whether something uses the port: a cord or an active link; failing
     * that, a link that is planned.
     */
    private static function connectionOf(Port $port): string
    {
        $status = $port->linkEnd?->link->status;

        return match (true) {
            $port->patchCord !== null, $port->jackCord !== null, $status === Status::Active => self::OCCUPIED,
            $status === Status::Planned => self::PLANNED,
            default => self::FREE,
        };
    }

    /**
     * What is written in the cell: the number of the untagged VLAN of an
     * access port, a letter for a trunk, nothing without a mode. The mode of
     * a port of an aggregate is the one of the aggregate.
     */
    private static function contentOf(Port $port): ?string
    {
        $carrier = $port->aggregate ?? $port;

        return match ($carrier->mode) {
            PortMode::Access => ($vlan = $carrier->untaggedVlan()) === null ? null : (string) $vlan->vid,
            PortMode::Trunk => (string) __('T (a trunk)'),
            null => null,
        };
    }

    /**
     * Where its cord leads, "PB-A 3 › R-01 › PB-B 3". The port of the panel
     * alone when the path is cut at once, its device being retired; nothing
     * when the cord only goes to a jack, which is told by itself.
     */
    private static function pathOf(Port $port, CablingMap $map): ?string
    {
        $path = $map->fromPort($port);

        if ($port->patchCord !== null) {
            $through = $path?->through() ?? '';

            return $through === '' ? $port->patchCord->panelPort->name() : $through;
        }

        return $path !== null && $path->panelPorts() !== [] ? $path->through() : null;
    }

    /**
     * The ports as their layout reads them.
     *
     * @param  list<Port>  $ports
     * @return list<PlacedPort>
     */
    private static function placed(array $ports): array
    {
        return array_map(fn (Port $port): array => ['id' => $port->id, 'connector' => $port->connector->value], $ports);
    }

    /**
     * The settings as the layout reads them, by the port each one starts at.
     *
     * @param  Collection<int, FaceplateBlock>  $blocks
     * @return array<int, Rows>
     */
    private static function settingsOf(Collection $blocks): array
    {
        $settings = [];

        foreach ($blocks as $block) {
            $settings[$block->first_port_id] = ['row_count' => $block->row_count, 'numbering' => $block->numbering];
        }

        return $settings;
    }

    /**
     * The version of a faceplate: a digest of everything its layout depends
     * on, the ports in their order with their connector, and the settings.
     * A port added, deleted or moved changes it, and so does a setting; the
     * VLANs of a port or its description do not.
     *
     * @param  list<Port>  $ports
     * @param  Collection<int, FaceplateBlock>  $blocks
     */
    private static function version(array $ports, Collection $blocks): string
    {
        $settings = $blocks
            ->sortBy('first_port_id')
            ->map(fn (FaceplateBlock $block): string => $block->first_port_id.':'.$block->row_count.':'.$block->numbering->value)
            ->implode(';');

        return hash('sha256', implode(';', array_map(fn (Port $port): string => $port->id.':'.$port->connector->value, $ports)).'|'.$settings);
    }

    // --- Arranging a faceplate --------------------------------------------------------

    /**
     * Arrange the faceplate of a member: every one of its blocks is given,
     * by the port it starts at. Only what differs from what the ports tell
     * is kept: the blocks cut by hand, and those whose rows or numbering are
     * not the ones worked out. All the settings of the member are replaced
     * at once, or none is.
     *
     * It is refused when the ports of the member or its settings changed
     * since the faceplate was read, when a block starts at a port that is not
     * one of the member, and when a block would go over two connectors.
     *
     * @param  list<array{first_port_id: int, row_count: int, numbering: FaceplateNumbering}>  $blocks  In any order.
     * @return bool Whether a setting changed. Nothing is logged otherwise.
     *
     * @throws ValidationException Messages are keyed by field.
     */
    public function arrange(DeviceMember $member, array $blocks, string $version, Actor $actor): bool
    {
        return $this->replayingCrossedWrites(function () use ($member, $blocks, $version, $actor): bool {
            [$member, $ports] = $this->locked($member);

            if (! hash_equals(self::version($ports, $member->faceplateBlocks), $version)) {
                throw ValidationException::withMessages([
                    'version' => __('The ports or the faceplate of this member have changed in the meantime: open the window again.'),
                ]);
            }

            return $this->write($member, $ports, $this->settingsFrom($ports, $blocks), $actor);
        }, 'blocks');
    }

    /**
     * Give the faceplate of a member back to what its ports tell: its
     * settings go.
     *
     * @return bool Whether it had any.
     *
     * @throws ValidationException
     */
    public function reset(DeviceMember $member, Actor $actor): bool
    {
        return $this->replayingCrossedWrites(function () use ($member, $actor): bool {
            [$member, $ports] = $this->locked($member);

            return $this->write($member, $ports, [], $actor);
        }, 'blocks');
    }

    /**
     * The member as it is stored now, with its ports and its settings, kept
     * from other changes until the end of the transaction. The member is
     * locked first: two windows saved at once follow one another, and the
     * second one sees what the first one wrote. A port that is changed or
     * deleted meanwhile waits too.
     *
     * @return array{0: DeviceMember, 1: list<Port>}
     */
    private function locked(DeviceMember $member): array
    {
        $member = DeviceMember::query()->whereKey($member->id)->lockForUpdate()->firstOrFail();
        $ports = array_values($member->ports()->sharedLock()->get()->all());

        $member->load(['device.site', 'faceplateBlocks']);

        return [$member, $ports];
    }

    /**
     * The settings the blocks given call for, by the port each one starts
     * at.
     *
     * @param  list<Port>  $ports
     * @param  list<array{first_port_id: int, row_count: int, numbering: FaceplateNumbering}>  $blocks
     * @return array<int, Rows>
     *
     * @throws ValidationException
     */
    private function settingsFrom(array $ports, array $blocks): array
    {
        $own = array_flip(array_map(fn (Port $port): int => $port->id, $ports));
        $given = [];

        foreach ($blocks as $index => $block) {
            $first = $block['first_port_id'];

            if (! isset($own[$first])) {
                throw ValidationException::withMessages(["blocks.{$index}.first_port_id" => __('This port is not one of the member.')]);
            }

            if (isset($given[$first])) {
                throw ValidationException::withMessages(["blocks.{$index}.first_port_id" => __('Two blocks start at this port.')]);
            }

            $given[$first] = [
                'row_count' => $block['row_count'],
                // One row has no numbering of its own.
                'numbering' => $block['row_count'] === 1 ? FaceplateNumbering::Columns : $block['numbering'],
            ];
        }

        $settings = [];

        foreach (FaceplateLayout::blocks(self::placed($ports), $given) as $block) {
            $first = $block['ports'][0];

            if (! $block['arranged']) {
                throw ValidationException::withMessages([
                    'blocks' => __('A block always starts at the port :port: it is the first one, or its connector is not the one of the port before it.', ['port' => $ports[$own[$first]]->name]),
                ]);
            }

            if ($block['cut'] || $given[$first] !== FaceplateLayout::deduced(count($block['ports']))) {
                $settings[$first] = $given[$first];
            }
        }

        return $settings;
    }

    /**
     * Replace every setting of the member, and tell its blocks before and
     * after in one entry of the activity log. Nothing is written when the
     * settings are the ones it has.
     *
     * @param  list<Port>  $ports
     * @param  array<int, Rows>  $settings
     */
    private function write(DeviceMember $member, array $ports, array $settings, Actor $actor): bool
    {
        $before = self::settingsOf($member->faceplateBlocks);

        ksort($before);
        ksort($settings);

        if ($before === $settings) {
            return false;
        }

        $member->faceplateBlocks()->delete();

        foreach ($settings as $first => $rows) {
            $member->faceplateBlocks()->create(['first_port_id' => $first, ...$rows]);
        }

        $this->log->noted(
            ActivityEvent::DeviceMemberFaceplateArranged,
            $member,
            ['faceplate_blocks' => self::logged($ports, $before)],
            ['faceplate_blocks' => self::logged($ports, $settings)],
            $actor,
        );

        return true;
    }

    /**
     * The blocks of a member as the activity log keeps them: the names of
     * their first and last ports, how many they are, their rows, the
     * numbering of these, and whether they are worked out from the ports.
     *
     * @param  list<Port>  $ports
     * @param  array<int, Rows>  $settings
     * @return list<array{first: string, last: string, ports: int, rows: int, numbering: string, deduced: bool}>
     */
    private static function logged(array $ports, array $settings): array
    {
        $names = [];

        foreach ($ports as $port) {
            $names[$port->id] = $port->name;
        }

        return array_map(fn (array $block): array => [
            'first' => $names[$block['ports'][0]],
            'last' => $names[$block['ports'][count($block['ports']) - 1]],
            'ports' => count($block['ports']),
            'rows' => $block['row_count'],
            'numbering' => $block['numbering']->value,
            'deduced' => ! $block['arranged'],
        ], FaceplateLayout::blocks(self::placed($ports), $settings));
    }
}
