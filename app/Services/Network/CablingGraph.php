<?php

// torsade/app/Services/Network/CablingGraph.php

namespace App\Services\Network;

use App\Enums\Status;
use App\Models\Jack;
use App\Models\PanelCord;
use App\Models\PatchPanelPort;
use App\Models\Port;
use App\Models\TrunkLink;

/**
 * The cabling of some sites as it was read, followed element by element.
 * Nothing here queries the database.
 *
 * Each element has two sides, and at most one thing on each:
 *
 * - a port of a device has one connector, a patch cord towards the front of
 *   a port of a panel, or a jack cord towards a jack;
 * - a port of a panel has a front, a patch cord or a cord between panels,
 *   and a back, the horizontal cable of a jack or a link of a trunk;
 * - a jack has its horizontal cable on one side, its jack cord on the other.
 *
 * So a path never divides: from a port of a device it leads to another one
 * or stops, whatever the order and the number of what it goes through. It
 * goes into the wall by the front of a port of a panel or by a jack, and
 * comes out by a jack or by the front of another port, again and again.
 *
 * For the same reason, a path that starts from a port of a device never
 * comes back on itself: a loop is made of ports of panels only, trunks and
 * cords between panels joining them in a ring, and is looked for apart.
 */
final class CablingGraph
{
    /**
     * The port of a panel each port of a device is patched to, by the
     * identifier of the port of the device.
     *
     * @var array<int, PatchPanelPort>
     */
    private array $patched = [];

    /**
     * The jack each port of a device is plugged into, by the identifier of
     * the port of the device.
     *
     * @var array<int, Jack>
     */
    private array $plugged = [];

    /**
     * The jacks cabled to a panel, by their identifier.
     *
     * @var array<int, Jack>
     */
    private array $jacks = [];

    /**
     * The two ports of panels of each link of a trunk, and of each cord
     * between panels, by the identifier of the link or of the cord.
     *
     * @var array<int, list<PatchPanelPort>>
     */
    private array $trunked = [];

    /**
     * @var array<int, list<PatchPanelPort>>
     */
    private array $joined = [];

    /**
     * @param  list<PatchPanelPort>  $panelPorts  The ports of panels something ends on, each with its panel, and what is at its back and at its front.
     * @param  array<int, Port>  $ports  The ports of devices patched or plugged there, by their identifier, each with its device.
     */
    public function __construct(private readonly array $panelPorts, private readonly array $ports)
    {
        foreach ($panelPorts as $panelPort) {
            $jack = $panelPort->jack;

            if ($jack !== null) {
                $jack->setRelation('panelPort', $panelPort);
                $this->jacks[$jack->id] = $jack;

                if ($jack->cord !== null) {
                    $this->plugged[$jack->cord->port_id] = $jack;
                }
            }

            if ($panelPort->cord !== null) {
                $this->patched[$panelPort->cord->port_id] = $panelPort;
            }

            if ($panelPort->trunkLinkEnd !== null) {
                $this->trunked[$panelPort->trunkLinkEnd->trunk_link_id][] = $panelPort;
            }

            if ($panelPort->panelCordEnd !== null) {
                $this->joined[$panelPort->panelCordEnd->panel_cord_id][] = $panelPort;
            }
        }
    }

    /**
     * Whether a port of a device is patched to a panel, and not plugged into
     * a jack.
     */
    public function isPatched(Port $port): bool
    {
        return isset($this->patched[$port->id]);
    }

    /**
     * The path of every port of a device that has a connector, by the
     * identifier of the port, in the order the ports were given. A port of
     * a retired device leads nowhere.
     *
     * @return array<int, CabledPath>
     */
    public function fromPorts(): array
    {
        $paths = [];

        foreach ($this->ports as $id => $port) {
            $next = $this->patched[$id] ?? $this->plugged[$id] ?? null;

            if ($next !== null) {
                $paths[$id] = $port->device->status === Status::Retired
                    ? new CabledPath($port, [], CabledPath::RETIRED, retired: $port->device->name)
                    : $this->follow($port, $next, inwards: true);
            }
        }

        return $paths;
    }

    /**
     * The path of every jack cabled to a panel, towards the panel, by the
     * identifier of the jack. A retired jack leads nowhere.
     *
     * @return array<int, CabledPath>
     */
    public function fromJacks(): array
    {
        $paths = [];

        foreach ($this->jacks as $id => $jack) {
            $panelPort = $jack->panelPort;

            if ($panelPort !== null) {
                $paths[$id] = $jack->status === Status::Retired
                    ? new CabledPath(null, [], CabledPath::RETIRED, retired: $jack->label)
                    : $this->follow(null, $panelPort, inwards: false);
            }
        }

        return $paths;
    }

    /**
     * The rings of ports of panels that lead to nothing but themselves, each
     * once, from its port of the lowest identifier, with the trunks and the
     * cords that join them.
     *
     * @return list<CabledPath>
     */
    public function loops(): array
    {
        $loops = [];
        $seen = [];

        foreach ($this->panelPorts as $panelPort) {
            // A port that is not both joined to another one at its front
            // and trunked at its back is in no ring.
            if (isset($seen[$panelPort->id]) || $panelPort->panelCordEnd === null || $panelPort->trunkLinkEnd === null) {
                continue;
            }

            $path = $this->follow(null, $panelPort, inwards: true);

            foreach ($path->panelPorts() as $one) {
                $seen[$one->id] = true;
            }

            if ($path->end === CabledPath::LOOP) {
                $loops[] = $path;
            }
        }

        return $loops;
    }

    /**
     * The path that goes through each link of a trunk, by the identifier of
     * the link, from where it stops on one side to where it stops on the
     * other: from a port of a device when there is one on a side, or else
     * from a jack, or else from the end 1 of the trunk. Nothing for a link
     * whose two ports have no cord, nor for one in a ring: see loops(). A
     * retired trunk is not gone through: the path stops at it.
     *
     * @return array<int, CabledPath>
     */
    public function throughTrunks(): array
    {
        $paths = [];

        foreach ($this->trunked as $id => $ends) {
            $sides = [];

            foreach ($ends as $panelPort) {
                $sides[] = ['port' => $panelPort, 'path' => $this->follow(null, $panelPort, inwards: false), 'end' => $panelPort->trunkLinkEnd->end ?? 1];
            }

            // Both ports of the link are on the sites read: a trunk is
            // within one site.
            if (count($sides) !== 2 || $sides[0]['path']->end === CabledPath::LOOP) {
                continue;
            }

            $patched = array_filter($sides, fn (array $side): bool => $side['port']->cord !== null || $side['port']->panelCordEnd !== null);

            if ($patched === []) {
                continue;
            }

            usort($sides, fn (array $a, array $b): int => [self::starts($a['path']), $a['end']] <=> [self::starts($b['path']), $b['end']]);

            [$near, $far] = $sides;
            $link = $near['port']->trunkLinkEnd?->link;

            if ($link === null) {
                continue;
            }

            $elements = [...array_reverse($near['path']->elements), $link];

            $paths[$id] = $link->trunk->status === Status::Retired
                ? new CabledPath($near['path']->to, $elements, CabledPath::RETIRED, retired: $link->trunk->name)
                : new CabledPath($near['path']->to, [...$elements, ...$far['path']->elements], $far['path']->end, $far['path']->to, $far['path']->retired);
        }

        return $paths;
    }

    /**
     * Which side a path is told from: the one of a device, then the one of
     * a jack, then any other.
     */
    private static function starts(CabledPath $side): int
    {
        return match (true) {
            $side->to !== null => 0,
            $side->last() instanceof Jack => 1,
            default => 2,
        };
    }

    /**
     * Follow the cabling from an element, entered from a side, until it
     * reaches a port of a device or stops.
     *
     * @param  bool  $inwards  Whether it goes into the wall: a port of a panel entered by its front, a jack entered from the desk. Otherwise it comes out of it.
     */
    private function follow(?Port $from, PatchPanelPort|Jack $next, bool $inwards): CabledPath
    {
        $elements = [];
        $seen = [];

        while (true) {
            if ($next instanceof Jack) {
                $elements[] = $next;

                if ($next->status === Status::Retired) {
                    return new CabledPath($from, $elements, CabledPath::RETIRED, retired: $next->label);
                }

                if (! $inwards) {
                    return $next->cord === null
                        ? new CabledPath($from, $elements, CabledPath::JACK)
                        : $this->reach($from, $elements, $next->cord->port_id);
                }

                // A jack is only known here with the port of its panel.
                $panelPort = $next->panelPort;

                if ($panelPort === null) {
                    return new CabledPath($from, $elements, CabledPath::BACK);
                }

                [$next, $inwards] = [$panelPort, false];

                continue;
            }

            if (isset($seen[$next->id])) {
                return new CabledPath($from, $elements, CabledPath::LOOP);
            }

            $seen[$next->id] = true;
            $elements[] = $next;

            if ($next->panel->status === Status::Retired) {
                return new CabledPath($from, $elements, CabledPath::RETIRED, retired: $next->panel->name);
            }

            if (! $inwards) {
                // Out by the front: a patch cord, or a cord between panels.
                if ($next->cord !== null) {
                    return $this->reach($from, $elements, $next->cord->port_id);
                }

                $cord = $next->panelCordEnd?->cord;
                $opposite = $cord === null ? null : self::other($this->joined[$cord->id] ?? [], $next);

                if ($cord === null || $opposite === null) {
                    return new CabledPath($from, $elements, CabledPath::FRONT);
                }

                $elements[] = $cord;
                [$next, $inwards] = [$opposite, true];

                continue;
            }

            // In by the back: the horizontal cable of a jack, or a link of
            // a trunk.
            if ($next->jack !== null) {
                [$next, $inwards] = [$next->jack, false];

                continue;
            }

            $link = $next->trunkLinkEnd?->link;
            $opposite = $link === null ? null : self::other($this->trunked[$link->id] ?? [], $next);

            if ($link === null || $opposite === null) {
                return new CabledPath($from, $elements, CabledPath::BACK);
            }

            $elements[] = $link;

            if ($link->trunk->status === Status::Retired) {
                return new CabledPath($from, $elements, CabledPath::RETIRED, retired: $link->trunk->name);
            }

            [$next, $inwards] = [$opposite, false];
        }
    }

    /**
     * The end of a path at the port of a device, which a retired device
     * cuts.
     *
     * @param  list<PatchPanelPort|Jack|TrunkLink|PanelCord>  $elements
     */
    private function reach(?Port $from, array $elements, int $portId): CabledPath
    {
        $port = $this->ports[$portId];

        return $port->device->status === Status::Retired
            ? new CabledPath($from, $elements, CabledPath::RETIRED, retired: $port->device->name)
            : new CabledPath($from, $elements, CabledPath::PORT, $port);
    }

    /**
     * The port at the other end of a link of a trunk or of a cord.
     *
     * @param  list<PatchPanelPort>  $ends
     */
    private static function other(array $ends, PatchPanelPort $port): ?PatchPanelPort
    {
        return array_find($ends, fn (PatchPanelPort $one): bool => $one->id !== $port->id);
    }
}
