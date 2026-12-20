<?php

// torsade/app/Services/Network/CablingMap.php

namespace App\Services\Network;

use App\Enums\DeviationKind;
use App\Enums\LinkMedium;
use App\Models\Device;
use App\Models\Jack;
use App\Models\Link;
use App\Models\PatchPanelPort;
use App\Models\Port;
use App\Models\Trunk;
use App\Models\TrunkLink;
use App\Services\Network\Concerns\PhrasesMessages;

/**
 * The cabled paths of some sites, as App\Services\Network\CabledPaths
 * worked them out, and what they tell about links, ports, jacks, panels and
 * trunks: the physical path of a link, the port that serves a jack, and the
 * deviations of the cabling. Nothing here queries the database.
 *
 * A pair is named from the port patched to a panel to the port plugged into
 * the jack: "sw-etage-1 1/0/24 and ap-salle-reunion eth0 are cabled by PB-B
 * 12 › B.07"; between two ports patched to panels, by the names of their
 * devices.
 *
 * @phpstan-import-type Step from CabledPath
 *
 * @phpstan-type Pair array{a: Port, b: Port, path: CabledPath, state: string, links: list<Link>}
 * @phpstan-type Unplugged array{port: Port, link: Link, opposite: Port, jack: Jack, pluggable: bool}
 * @phpstan-type Unpatched array{port: Port, link: Link, opposite: Port, panel_port: PatchPanelPort, patchable: bool}
 * @phpstan-type Addressed array{port: Port, path: CabledPath, jack: Jack, devices: list<Device>}
 * @phpstan-type CreateLinkAction array{type: string, device: int, port: int, opposite_device: int, opposite_port: int}
 * @phpstan-type PlugAction array{type: string, jack: int, port: int}
 * @phpstan-type PatchAction array{type: string, panel: int, panel_port: int, device: int, port: int}
 * @phpstan-type Deviation array{kind: string, reason: string, action?: CreateLinkAction|PlugAction|PatchAction}
 * @phpstan-type Path array{port_id: int, panel_port: array{id: int, name: string, panel_id: int, place: string}, jack: array{id: int, label: string, floor_id: int, place: string}|null}
 * @phpstan-type WholePath array{port_id: int, panel_port: array{id: int, name: string, panel_id: int, place: string}, jack: array{id: int, label: string, floor_id: int, place: string}|null, steps: list<Step>}
 */
final class CablingMap
{
    use PhrasesMessages;

    /** A link that is not retired joins the two ports: the cabling is its path. */
    public const string CONFIRMED = 'confirmed';

    /** A retired link joins the two ports, and the cords are still there. */
    public const string RETIRED = 'retired';

    /** One of the two ports has a link to another port. */
    public const string CONTRADICTED = 'contradicted';

    /** Neither port has a link, and they are those of two devices: one is expected. */
    public const string UNLINKED = 'unlinked';

    /** Two members of one device, without a link: the cabling joins them, and nothing differs. */
    public const string MEMBERS = 'members';

    /** One member of one device, without a link: the cabling is a loop. */
    public const string MEMBER_LOOP = 'member_loop';

    /** The action of a cabling without a link: the link, created from it. */
    public const string CREATE_LINK = 'create_link';

    /** The action of a port linked and patched to a jack where nothing is plugged. */
    public const string PLUG = 'plug';

    /** The action of a port linked whose cabling stops at a port of a panel without a cord. */
    public const string PATCH = 'patch';

    /**
     * The pairs, the ports linked without being plugged and those linked
     * without being patched, by what looks them up: a port of a device, a
     * jack, a link, a port of a panel, a link of a trunk. Each list in the
     * order of the cords.
     *
     * @var array{port: array<int, list<int>>, jack: array<int, list<int>>, link: array<int, list<int>>, trunk_link: array<int, list<int>>}
     */
    private array $pairsBy = ['port' => [], 'jack' => [], 'link' => [], 'trunk_link' => []];

    /**
     * @var array{port: array<int, list<int>>, jack: array<int, list<int>>, link: array<int, list<int>>}
     */
    private array $unpluggedBy = ['port' => [], 'jack' => [], 'link' => []];

    /**
     * @var array{port: array<int, list<int>>, link: array<int, list<int>>, panel_port: array<int, list<int>>}
     */
    private array $unpatchedBy = ['port' => [], 'link' => [], 'panel_port' => []];

    /**
     * The loop each port of a panel and each link of a trunk is in, if any:
     * one at most.
     *
     * @var array{panel_port: array<int, CabledPath>, trunk_link: array<int, CabledPath>}
     */
    private array $loopOf = ['panel_port' => [], 'trunk_link' => []];

    /**
     * The path that goes through each link of a trunk, whatever it leads to:
     * between two ports of devices, in a ring, or from where it stops on one
     * side to where it stops on the other.
     *
     * @var array<int, CabledPath>
     */
    private array $through = [];

    /**
     * @param  array<int, CabledPath>  $fromPorts  The path of each port of a device that has a connector, by its identifier.
     * @param  array<int, CabledPath>  $fromJacks  The path of each jack cabled to a panel, towards the panel, by its identifier.
     * @param  list<CabledPath>  $loops
     * @param  list<Pair>  $pairs
     * @param  list<Unplugged>  $unplugged
     * @param  list<Unpatched>  $unpatched
     * @param  list<Addressed>  $addressed
     * @param  array<int, CabledPath>  $throughTrunks  The path through each link of a trunk something is patched to, by its identifier.
     */
    public function __construct(
        private readonly array $fromPorts = [],
        private readonly array $fromJacks = [],
        private readonly array $loops = [],
        private readonly array $pairs = [],
        private readonly array $unplugged = [],
        private readonly array $unpatched = [],
        private readonly array $addressed = [],
        array $throughTrunks = [],
    ) {
        foreach ($pairs as $index => $pair) {
            $this->pairsBy['port'][$pair['a']->id][] = $index;
            $this->pairsBy['port'][$pair['b']->id][] = $index;

            foreach ($pair['path']->jacks() as $jack) {
                $this->pairsBy['jack'][$jack->id][] = $index;
            }

            foreach ($pair['path']->trunkLinks() as $trunkLink) {
                $this->pairsBy['trunk_link'][$trunkLink->id][] = $index;
            }

            foreach ($pair['links'] as $link) {
                $this->pairsBy['link'][$link->id][] = $index;
            }
        }

        foreach ($unplugged as $index => $one) {
            $this->unpluggedBy['port'][$one['port']->id][] = $index;
            $this->unpluggedBy['jack'][$one['jack']->id][] = $index;
            $this->unpluggedBy['link'][$one['link']->id][] = $index;
        }

        foreach ($unpatched as $index => $one) {
            $this->unpatchedBy['port'][$one['port']->id][] = $index;
            $this->unpatchedBy['link'][$one['link']->id][] = $index;
            $this->unpatchedBy['panel_port'][$one['panel_port']->id][] = $index;
        }

        foreach ($loops as $loop) {
            foreach ($loop->panelPorts() as $panelPort) {
                $this->loopOf['panel_port'][$panelPort->id] = $loop;
            }

            foreach ($loop->trunkLinks() as $trunkLink) {
                $this->loopOf['trunk_link'][$trunkLink->id] = $loop;
            }
        }

        // The path of a pair first, read from the port it is always told
        // from, then a ring.
        foreach ([...array_column($pairs, 'path'), ...$loops] as $path) {
            foreach ($path->trunkLinks() as $trunkLink) {
                $this->through[$trunkLink->id] ??= $path;
            }
        }

        $this->through += $throughTrunks;
    }

    /**
     * The pairs looked up by a port, a jack, a link or a link of a trunk.
     *
     * @param  'port'|'jack'|'link'|'trunk_link'  $by
     * @return list<Pair>
     */
    private function pairsOf(string $by, int $id): array
    {
        return array_map(fn (int $index): array => $this->pairs[$index], $this->pairsBy[$by][$id] ?? []);
    }

    /**
     * The ports linked without being plugged looked up by a port, a jack or
     * a link.
     *
     * @param  'port'|'jack'|'link'  $by
     * @return list<Unplugged>
     */
    private function unpluggedOf(string $by, int $id): array
    {
        return array_map(fn (int $index): array => $this->unplugged[$index], $this->unpluggedBy[$by][$id] ?? []);
    }

    /**
     * The ports linked without being patched looked up by a port, a link or
     * a port of a panel.
     *
     * @param  'port'|'link'|'panel_port'  $by
     * @return list<Unpatched>
     */
    private function unpatchedOf(string $by, int $id): array
    {
        return array_map(fn (int $index): array => $this->unpatched[$index], $this->unpatchedBy[$by][$id] ?? []);
    }

    /**
     * The ports cabled to each other.
     *
     * @return list<Pair>
     */
    public function pairs(): array
    {
        return $this->pairs;
    }

    /**
     * The ports linked to another one whose path stops at a jack where
     * nothing is plugged.
     *
     * @return list<Unplugged>
     */
    public function unplugged(): array
    {
        return $this->unplugged;
    }

    /**
     * The ports linked to another one whose path stops at the front of a
     * port of a panel without a cord.
     *
     * @return list<Unpatched>
     */
    public function unpatched(): array
    {
        return $this->unpatched;
    }

    /**
     * The ports cabled to devices plugged into their jack by an address.
     *
     * @return list<Addressed>
     */
    public function addressed(): array
    {
        return $this->addressed;
    }

    /**
     * The trunks and the cords between panels that form a ring.
     *
     * @return list<CabledPath>
     */
    public function loops(): array
    {
        return $this->loops;
    }

    /**
     * Where a port of a device leads; null without a cord.
     */
    public function fromPort(Port $port): ?CabledPath
    {
        return $this->fromPorts[$port->id] ?? null;
    }

    /**
     * Where a jack leads on the side of its panel; null when it is not
     * cabled to one, or is not on one of the sites read.
     */
    public function fromJack(Jack $jack): ?CabledPath
    {
        return $this->fromJacks[$jack->id] ?? null;
    }

    /**
     * The path that goes through a link of a trunk; null when nothing is
     * patched at either of its ends.
     */
    public function throughTrunkLink(TrunkLink $link): ?CabledPath
    {
        return $this->through[$link->id] ?? null;
    }

    /**
     * The port of a device that serves a jack, at the end of its path on the
     * side of its panel, through the trunks and the cords between panels;
     * null when the path stops before one. A port on the very panel of the
     * jack is the one read with the jack, when it was.
     */
    public function servedBy(Jack $jack): ?Port
    {
        $path = $this->fromJack($jack);
        $direct = $jack->panelPort?->cord?->port;

        if ($path === null) {
            return $direct;
        }

        return $direct !== null && $path->to?->id === $direct->id ? $direct : $path->to;
    }

    /**
     * The physical path of a link, when the cabling confirms it: the port
     * it is told from, the first port of a panel and the jack, "PB-B 12 ›
     * B.07". No jack when it goes from panel to panel.
     *
     * @return Path|null
     */
    public function pathOf(Link $link): ?array
    {
        $pair = $this->confirmed($link);

        return $pair === null ? null : self::path($pair);
    }

    /**
     * How the physical path of a link is written, "PB-A 3 › R-01 › PB-B 3";
     * null when the cabling does not confirm it.
     */
    public function throughOf(Link $link): ?string
    {
        $pair = $this->confirmed($link);

        return $pair === null ? null : $pair['path']->through();
    }

    /**
     * The physical paths of every link the cabling confirms, by the
     * identifier of the link, each with all its steps in order.
     *
     * @return array<int, WholePath>
     */
    public function paths(): array
    {
        $paths = [];

        foreach ($this->pairs as $pair) {
            if ($pair['state'] === self::CONFIRMED) {
                $paths[$pair['links'][0]->id] = [...self::path($pair), 'steps' => $pair['path']->steps()];
            }
        }

        return $paths;
    }

    /**
     * What the cabling tells about a link: it contradicts it, the link is
     * retired while its cords are still there, its path goes through a trunk
     * of another kind, or the cabling of one of its ends stops at a jack
     * where nothing is plugged, or at a port of a panel without a cord.
     *
     * @return list<Deviation>
     */
    public function ofLink(Link $link): array
    {
        $deviations = [];

        foreach ($this->pairsOf('link', $link->id) as $pair) {
            if ($pair['state'] === self::RETIRED) {
                $deviations[] = $this->retired($pair);
            }

            if ($pair['state'] === self::CONFIRMED) {
                $deviations = [...$deviations, ...$this->media($pair)];
            }

            if ($pair['state'] === self::CONTRADICTED) {
                foreach ([[$pair['a'], $pair['b']], [$pair['b'], $pair['a']]] as [$end, $cabled]) {
                    if ($end->linkEnd?->link->is($link)) {
                        $deviations[] = $this->contradicted($end, $cabled);
                    }
                }
            }
        }

        return [
            ...$deviations,
            ...array_map($this->unpluggedDeviation(...), $this->unpluggedOf('link', $link->id)),
            ...array_map($this->unpatchedDeviation(...), $this->unpatchedOf('link', $link->id)),
        ];
    }

    /**
     * What the cabling tells about a port of a device: it is cabled to the
     * port of another device without a link, or to a port of its own member,
     * or it is linked and its cabling stops at a jack where nothing is
     * plugged, or at a port of a panel without a cord.
     *
     * @return list<Deviation>
     */
    public function ofPort(Port $port): array
    {
        return [
            ...$this->withoutLinkOf('port', $port->id),
            ...array_map($this->unpluggedDeviation(...), $this->unpluggedOf('port', $port->id)),
            ...array_map($this->unpatchedDeviation(...), $this->unpatchedOf('port', $port->id)),
        ];
    }

    /**
     * What the cabling tells about a jack: the two ports it joins have no
     * link, or are on one same member of a device, or the port it is patched
     * to is linked while nothing is plugged into it.
     *
     * @return list<Deviation>
     */
    public function ofJack(Jack $jack): array
    {
        return [
            ...$this->withoutLinkOf('jack', $jack->id),
            ...array_map($this->unpluggedDeviation(...), $this->unpluggedOf('jack', $jack->id)),
        ];
    }

    /**
     * What the cabling tells about a port of a panel: the path of a linked
     * port stops at its front, without a cord, or it is in a loop.
     *
     * @return list<Deviation>
     */
    public function ofPanelPort(PatchPanelPort $panelPort): array
    {
        $loop = $this->loopOf['panel_port'][$panelPort->id] ?? null;

        return [
            ...array_map($this->unpatchedDeviation(...), $this->unpatchedOf('panel_port', $panelPort->id)),
            ...($loop === null ? [] : [$this->ofLoop($loop)]),
        ];
    }

    /**
     * What the cabling tells about a link of a trunk: the link of two
     * devices that goes through it is of another medium, or it is in a loop.
     *
     * @return list<Deviation>
     */
    public function ofTrunkLink(TrunkLink $trunkLink): array
    {
        $deviations = [];

        foreach ($this->pairsOf('trunk_link', $trunkLink->id) as $pair) {
            if ($pair['state'] === self::CONFIRMED) {
                $deviations = [...$deviations, ...$this->media($pair, $trunkLink->trunk_id)];
            }
        }

        $loop = $this->loopOf['trunk_link'][$trunkLink->id] ?? null;

        return $loop === null ? $deviations : [...$deviations, $this->ofLoop($loop)];
    }

    /**
     * What the cabling of one pair tells by itself: it has no link, it is a
     * loop on one member of a device, its link is retired, or it contradicts
     * the link of one of its ports. A pair whose link it confirms tells
     * nothing here: what its trunks tell is told with the link. Nor does one
     * that joins two members of a device.
     *
     * @param  Pair  $pair
     * @return list<Deviation>
     */
    public function ofPair(array $pair): array
    {
        return match ($pair['state']) {
            self::UNLINKED => [$this->unlinked($pair)],
            self::MEMBER_LOOP => [$this->memberLoop($pair)],
            self::RETIRED => [$this->retired($pair)],
            self::CONTRADICTED => array_values(array_map(
                fn (array $ends): array => $this->contradicted($ends[0], $ends[1]),
                array_filter(
                    [[$pair['a'], $pair['b']], [$pair['b'], $pair['a']]],
                    fn (array $ends): bool => $ends[0]->linkEnd !== null,
                ),
            )),
            default => [],
        };
    }

    /**
     * What the trunks a link goes through tell of its medium, by trunk;
     * nothing for a cabling that is not the path of a link.
     *
     * @param  Pair  $pair
     * @return array<int, list<Deviation>>
     */
    public function mediaOfPair(array $pair): array
    {
        $deviations = [];

        if ($pair['state'] === self::CONFIRMED) {
            foreach ($pair['path']->trunkLinks() as $trunkLink) {
                $deviations[$trunkLink->trunk_id] ??= $this->media($pair, $trunkLink->trunk_id);
            }
        }

        return $deviations;
    }

    /**
     * The pair whose cabling is the physical path of a link, if any.
     *
     * @return Pair|null
     */
    private function confirmed(Link $link): ?array
    {
        return array_find($this->pairsOf('link', $link->id), fn (array $pair): bool => $pair['state'] === self::CONFIRMED);
    }

    /**
     * How a port is named in a reason: its device, then its name,
     * "sw-etage-1 1/0/24".
     */
    private static function named(Port $port): string
    {
        return $port->device->name.' '.$port->name;
    }

    /**
     * @param  Pair  $pair
     * @return Path
     */
    private static function path(array $pair): array
    {
        $panelPort = $pair['path']->panelPorts()[0];
        $jack = $pair['path']->jacks()[0] ?? null;

        return [
            'port_id' => $pair['a']->id,
            'panel_port' => [
                'id' => $panelPort->id,
                'name' => $panelPort->name(),
                'panel_id' => $panelPort->patch_panel_id,
                'place' => $panelPort->panel->room->path(),
            ],
            'jack' => $jack === null ? null : [
                'id' => $jack->id,
                'label' => $jack->label,
                'floor_id' => $jack->floor_id,
                'place' => $jack->floor->path(),
            ],
        ];
    }

    /**
     * What the cablings without a link looked up by a port or by a jack tell:
     * the link expected between two devices, or the loop on one member.
     *
     * @param  'port'|'jack'  $by
     * @return list<Deviation>
     */
    private function withoutLinkOf(string $by, int $id): array
    {
        $deviations = [];

        foreach ($this->pairsOf($by, $id) as $pair) {
            if (in_array($pair['state'], [self::UNLINKED, self::MEMBER_LOOP], true)) {
                $deviations = [...$deviations, ...$this->ofPair($pair)];
            }
        }

        return $deviations;
    }

    /**
     * @param  Pair  $pair
     * @return Deviation
     */
    private function unlinked(array $pair): array
    {
        return [
            'kind' => DeviationKind::CablingWithoutLink->value,
            'reason' => __(':first and :second are cabled by :path, without a link', [
                'first' => self::named($pair['a']),
                'second' => self::named($pair['b']),
                'path' => $pair['path']->through(),
            ]),
            'action' => [
                'type' => self::CREATE_LINK,
                'device' => $pair['a']->device_id,
                'port' => $pair['a']->id,
                'opposite_device' => $pair['b']->device_id,
                'opposite_port' => $pair['b']->id,
            ],
        ];
    }

    /**
     * Two ports of one member of a device cabled to each other: "sw-coeur-01:
     * 1/0/1 and 1/0/2 are cabled to each other, on the same member". A link
     * joins two devices: there is none to create.
     *
     * @param  Pair  $pair
     * @return Deviation
     */
    private function memberLoop(array $pair): array
    {
        return [
            'kind' => DeviationKind::MemberLoop->value,
            'reason' => __(':device: :first and :second are cabled to each other, on the same member', [
                'device' => $pair['a']->device->name,
                'first' => $pair['a']->name,
                'second' => $pair['b']->name,
            ]),
        ];
    }

    /**
     * @param  Pair  $pair
     * @return Deviation
     */
    private function retired(array $pair): array
    {
        return [
            'kind' => DeviationKind::CablingOfRetiredLink->value,
            'reason' => __(':first and :second are still cabled by :path; their link is retired', [
                'first' => self::named($pair['a']),
                'second' => self::named($pair['b']),
                'path' => $pair['path']->through(),
            ]),
        ];
    }

    /**
     * A link one of whose ends is cabled to another port than the one the
     * link leads to.
     *
     * @return Deviation
     */
    private function contradicted(Port $end, Port $cabled): array
    {
        $linked = $end->linkedPort();

        return [
            'kind' => DeviationKind::LinkContradictedByCabling->value,
            'reason' => __('The cabling of :end leads to :cabled; the link, to :linked', [
                'end' => self::named($end),
                'cabled' => self::named($cabled),
                'linked' => $linked === null ? '—' : self::named($linked),
            ]),
        ];
    }

    /**
     * The trunks a link goes through that are not of its medium, each told
     * once: copper runs through copper, a multimode fibre through a
     * multimode one, a single-mode fibre through a single-mode one, and a
     * DAC or an AOC, which goes straight from one port to another, through
     * none. A medium that is not known, or is another one, is not compared;
     * nor are the grades, which are shown with the path.
     *
     * @param  Pair  $pair
     * @param  int|null  $on  The only trunk to tell, if one is given.
     * @return list<Deviation>
     */
    private function media(array $pair, ?int $on = null): array
    {
        $medium = $pair['links'][0]->medium;

        if ($medium === null || $medium === LinkMedium::Other) {
            return [];
        }

        /** @var array<int, Trunk> $trunks */
        $trunks = [];

        foreach ($pair['path']->trunkLinks() as $trunkLink) {
            if ($trunkLink->trunk->medium !== $medium && ($on === null || $trunkLink->trunk_id === $on)) {
                $trunks[$trunkLink->trunk_id] = $trunkLink->trunk;
            }
        }

        $direct = in_array($medium, [LinkMedium::Dac, LinkMedium::Aoc], true);

        return array_values(array_map(fn (Trunk $trunk): array => [
            'kind' => DeviationKind::LinkMediumOfTrunk->value,
            'reason' => $direct
                ? __(':medium link through the trunk :trunk', ['medium' => $medium->inSentence(), 'trunk' => $trunk->name])
                : __('Link in :medium, trunk :trunk in :cable', ['medium' => $medium->inSentence(), 'trunk' => $trunk->name, 'cable' => $trunk->medium->inSentence()]),
        ], $trunks));
    }

    /**
     * @param  Unplugged  $unplugged
     * @return Deviation
     */
    private function unpluggedDeviation(array $unplugged): array
    {
        $deviation = [
            'kind' => DeviationKind::LinkedWithoutPlug->value,
            'reason' => __(':port is linked to :opposite and patched to :jack, where nothing is plugged', [
                'port' => self::named($unplugged['port']),
                'opposite' => self::named($unplugged['opposite']),
                'jack' => $unplugged['jack']->label,
            ]),
        ];

        if ($unplugged['pluggable']) {
            $deviation['action'] = [
                'type' => self::PLUG,
                'jack' => $unplugged['jack']->id,
                'port' => $unplugged['opposite']->id,
            ];
        }

        return $deviation;
    }

    /**
     * @param  Unpatched  $unpatched
     * @return Deviation
     */
    private function unpatchedDeviation(array $unpatched): array
    {
        $deviation = [
            'kind' => DeviationKind::LinkedWithoutPatch->value,
            'reason' => __(':port is linked to :opposite; its cabling stops at :panel, not patched', [
                'port' => self::named($unpatched['port']),
                'opposite' => self::named($unpatched['opposite']),
                'panel' => $unpatched['panel_port']->name(),
            ]),
        ];

        if ($unpatched['patchable']) {
            $deviation['action'] = [
                'type' => self::PATCH,
                'panel' => $unpatched['panel_port']->patch_panel_id,
                'panel_port' => $unpatched['panel_port']->id,
                'device' => $unpatched['opposite']->device_id,
                'port' => $unpatched['opposite']->id,
            ];
        }

        return $deviation;
    }

    /**
     * Trunks and cords between panels that form a ring, told from its first
     * port: "The cabling of PB-B 3 comes back on itself by R-01 and PB-C 7".
     * The same words wherever it is shown.
     *
     * @return Deviation
     */
    public function ofLoop(CabledPath $loop): array
    {
        $names = CabledPath::names($loop->elements);

        return [
            'kind' => DeviationKind::CablingLoop->value,
            'reason' => __('The cabling of :port comes back on itself by :path', [
                'port' => $names[0],
                'path' => $this->listed(array_slice($names, 1)),
            ]),
        ];
    }
}
