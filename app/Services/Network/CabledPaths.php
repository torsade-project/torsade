<?php

// torsade/app/Services/Network/CabledPaths.php

namespace App\Services\Network;

use App\Enums\Status;
use App\Models\Device;
use App\Models\Jack;
use App\Models\Link;
use App\Models\PatchPanelPort;
use App\Models\Port;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The cabled paths of one or several sites, worked out from what is
 * declared and never stored. App\Services\Network\CablingGraph follows the
 * cords, the horizontal cables and the trunks from each port of a device:
 * the two ports at the ends of a path are cabled to each other, a pair,
 * whichever side is looked at; a link between them has that cabling as its
 * physical path.
 *
 * Each pair is told how its links agree with it, in this order: a link that
 * is not retired joins the two ports, and the cabling is its path; a
 * retired link joins them, and the cords are still there; one of the two
 * has a link to another port, which the cabling contradicts; neither has a
 * link. One is then expected between two devices. There is none to expect
 * between two ports of one device: on two of its members, a stack or a
 * cluster of firewalls, the cabling is what joins the members; on one same
 * member, it is a loop.
 *
 * A port linked to another one, whose path stops at a jack where nothing is
 * plugged, is linked without being plugged: the port in front could be
 * plugged into that jack. When its path stops at the front of a port of a
 * panel without a cord, at the end of a trunk for instance, it is linked
 * without being patched: the port in front could be patched there. A port
 * without a link whose path stops at a jack where nothing is plugged, but
 * into which addresses of devices are plugged, is cabled to those devices,
 * without a port: a workstation whose ports are not documented. Behind a
 * jack that has a jack cord, only the device plugged into it is cabled: a
 * workstation behind a telephone is not.
 *
 * What is retired, a device, a panel, a trunk or a jack, enters no path: it
 * cuts it. Links count whatever their status, a port having one at most; an
 * address that is retired counts for nothing.
 *
 * Neither a cord nor a trunk joins two sites: the paths of a site are all
 * within it. Everything is read in a number of queries that depends neither
 * on the number of ports, nor on the number of cords, of jacks or of
 * trunks.
 */
final class CabledPaths
{
    /**
     * What a port of a panel is read with: its panel with its room; at its
     * back, the jack with where it is, its cord and the addresses plugged
     * into it, or the link of a trunk; at its front, its cord.
     *
     * @var list<string>
     */
    private const array PANEL_PORT = [
        'panel.room.floor.building',
        'jack.floor.building',
        'jack.cord',
        'jack.ipAddresses.device',
        'trunkLinkEnd.link.trunk',
        'cord',
        'panelCordEnd.cord',
    ];

    /**
     * What a port of a device is read with: its device and its link, the
     * port in front of the link with its own connectors.
     *
     * @var list<string>
     */
    private const array PORT = [
        'device',
        'linkEnd.link.ends.port.device',
        'linkEnd.link.ends.port.patchCord',
        'linkEnd.link.ends.port.jackCord',
    ];

    /**
     * The cabling of the sites given, or of every site.
     *
     * @param  list<int>|null  $siteIds
     */
    public function of(?array $siteIds = null): CablingMap
    {
        $sites = $siteIds === null ? null : array_values(array_unique($siteIds));

        if ($sites === []) {
            return new CablingMap;
        }

        $panelPorts = PatchPanelPort::query()
            ->occupied()
            ->when($sites !== null, fn (Builder $query) => $query->whereHas(
                'panel.room.floor.building',
                fn (Builder $query) => $query->whereIn('site_id', $sites ?? []),
            ))
            ->with(self::PANEL_PORT)
            ->orderBy('id')
            ->get();

        $graph = new CablingGraph(array_values($panelPorts->all()), $this->ports($panelPorts));

        $pairs = [];
        $unplugged = [];
        $unpatched = [];
        $addressed = [];
        $paired = [];

        $fromPorts = $graph->fromPorts();

        foreach ($fromPorts as $path) {
            $port = $path->from;

            if ($port === null || isset($paired[$port->id]) || $port->device->status === Status::Retired) {
                continue;
            }

            if ($path->to !== null) {
                $paired[$path->to->id] = true;

                // The same cabling is always read from the same port.
                $pairs[] = self::compare($port, $path->to, $graph) <= 0
                    ? $this->pair($port, $path->to, $path)
                    : $this->pair($path->to, $port, $fromPorts[$path->to->id] ?? $path);

                continue;
            }

            $end = $path->last();
            $link = $port->linkEnd?->link;

            if ($link !== null) {
                $opposite = $link->status === Status::Retired ? null : $port->linkedPort();

                if ($opposite !== null && $path->end === CabledPath::JACK && $end instanceof Jack) {
                    $unplugged[] = ['port' => $port, 'link' => $link, 'opposite' => $opposite, 'jack' => $end, 'pluggable' => $this->connectable($opposite, $end->siteId())];
                }

                if ($opposite !== null && $path->end === CabledPath::FRONT && $end instanceof PatchPanelPort) {
                    $unpatched[] = ['port' => $port, 'link' => $link, 'opposite' => $opposite, 'panel_port' => $end, 'patchable' => $this->connectable($opposite, $end->panel->siteId())];
                }

                continue;
            }

            if ($path->end === CabledPath::JACK && $end instanceof Jack) {
                $devices = $this->addressedDevices($end, $port->device);

                if ($devices !== []) {
                    $addressed[] = ['port' => $port, 'path' => $path, 'jack' => $end, 'devices' => $devices];
                }
            }
        }

        $fromJacks = $graph->fromJacks();

        $this->loadFarEnds($fromPorts, $fromJacks);

        return new CablingMap($fromPorts, $fromJacks, $graph->loops(), $pairs, $unplugged, $unpatched, $addressed, $graph->throughTrunks());
    }

    /**
     * The cabling of the sites some jacks are on: what the pages that list
     * the addresses plugged into them need. Nothing is read without a jack.
     * The floors of the jacks must be loaded with their buildings.
     *
     * @param  iterable<Jack|null>  $jacks
     */
    public function around(iterable $jacks): CablingMap
    {
        return $this->of(self::sitesOf($jacks));
    }

    /**
     * The sites some jacks are on, each once.
     *
     * @param  iterable<Jack|null>  $jacks
     * @return list<int>
     */
    public static function sitesOf(iterable $jacks): array
    {
        $sites = [];

        foreach ($jacks as $jack) {
            if ($jack !== null) {
                $sites[$jack->siteId()] = $jack->siteId();
            }
        }

        return array_values($sites);
    }

    /**
     * The ports of devices patched to these ports of panels, in the order of
     * their cords, then those plugged into their jacks, in the same order,
     * by their identifier.
     *
     * @param  Collection<int, PatchPanelPort>  $panelPorts
     * @return array<int, Port>
     */
    private function ports(Collection $panelPorts): array
    {
        $patched = [];
        $plugged = [];

        foreach ($panelPorts as $panelPort) {
            if ($panelPort->cord !== null) {
                $patched[$panelPort->cord->id] = $panelPort->cord->port_id;
            }

            if ($panelPort->jack?->cord !== null) {
                $plugged[$panelPort->jack->cord->id] = $panelPort->jack->cord->port_id;
            }
        }

        ksort($patched);
        ksort($plugged);

        $ids = [...array_values($patched), ...array_values($plugged)];

        if ($ids === []) {
            return [];
        }

        $found = Port::query()->whereKey($ids)->with(self::PORT)->get()->keyBy('id');
        $ports = [];

        foreach ($ids as $id) {
            $port = $found->get($id);

            if ($port !== null) {
                $ports[$id] = $port;
            }
        }

        return $ports;
    }

    /**
     * Which of two ports cabled to each other comes first when their cabling
     * is told: one patched to a panel before one plugged into a jack;
     * between two of the same kind, by the names of their devices.
     */
    private static function compare(Port $one, Port $other, CablingGraph $graph): int
    {
        return $graph->isPatched($other) <=> $graph->isPatched($one)
            ?: strnatcasecmp($one->device->name, $other->device->name)
            ?: $one->device_id <=> $other->device_id
            ?: $one->id <=> $other->id;
    }

    /**
     * Two ports cabled to each other, with the path from the first to the
     * second, and how their links agree with it.
     *
     * @return array{a: Port, b: Port, path: CabledPath, state: string, links: list<Link>}
     */
    private function pair(Port $first, Port $second, CabledPath $path): array
    {
        $one = $first->linkEnd?->link;
        $other = $second->linkEnd?->link;

        [$state, $links] = match (true) {
            $one !== null && $other !== null && $one->is($other) => [$one->status === Status::Retired ? CablingMap::RETIRED : CablingMap::CONFIRMED, [$one]],
            $one !== null || $other !== null => [CablingMap::CONTRADICTED, array_values(array_filter([$one, $other]))],
            $first->device_id !== $second->device_id => [CablingMap::UNLINKED, []],
            $first->device_member_id !== $second->device_member_id => [CablingMap::MEMBERS, []],
            default => [CablingMap::MEMBER_LOOP, []],
        };

        return ['a' => $first, 'b' => $second, 'path' => $path, 'state' => $state, 'links' => $links];
    }

    /**
     * Whether the port in front of a link can take a cord where the cabling
     * stops: it is of that site, its device is not retired, and it has no
     * connector yet.
     */
    private function connectable(Port $port, int $siteId): bool
    {
        return $port->device->site_id === $siteId
            && $port->device->status !== Status::Retired
            && $port->patchCord === null
            && $port->jackCord === null;
    }

    /**
     * The devices plugged into a jack by their addresses, but the one the
     * jack is served by: neither the address nor the device is retired.
     *
     * @return list<Device>
     */
    private function addressedDevices(Jack $jack, Device $server): array
    {
        $devices = [];

        foreach ($jack->ipAddresses as $address) {
            $device = $address->device;

            if ($address->status !== Status::Retired && $device !== null && $device->status !== Status::Retired && ! $device->is($server)) {
                $devices[$device->id] = $device;
            }
        }

        return array_values($devices);
    }

    /**
     * What the pages read at the two ends of a path that goes further than
     * one port of a panel, which they do not read by themselves: what the
     * port that serves a jack carries, and the addresses plugged into a jack
     * with the VLAN of their subnet. Nothing is read when no path does.
     *
     * @param  array<int, CabledPath>  $fromPorts
     * @param  array<int, CabledPath>  $fromJacks
     */
    private function loadFarEnds(array $fromPorts, array $fromJacks): void
    {
        $ports = [];
        $jacks = [];

        foreach ($fromJacks as $path) {
            if ($path->to !== null && $path->isLong()) {
                $ports[$path->to->id] = $path->to;
            }
        }

        foreach ($fromPorts as $path) {
            $jack = $path->servedJack();

            if ($jack !== null && $path->isLong()) {
                $jacks[$jack->id] = $jack;
            }
        }

        if ($ports !== []) {
            (new Collection($ports))->load(['aggregate.portVlans.vlan.site', 'portVlans.vlan.site']);
        }

        if ($jacks !== []) {
            (new Collection($jacks))->load('ipAddresses.subnet.vlan.site');
        }
    }
}
