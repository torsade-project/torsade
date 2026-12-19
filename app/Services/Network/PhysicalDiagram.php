<?php

// torsade/app/Services/Network/PhysicalDiagram.php

namespace App\Services\Network;

use App\Enums\CableFamily;
use App\Enums\DeviceType;
use App\Enums\LinkMedium;
use App\Enums\Status;
use App\Models\Device;
use App\Models\Jack;
use App\Models\Link;
use App\Models\PanelCord;
use App\Models\PatchPanel;
use App\Models\PatchPanelPort;
use App\Models\Port;
use App\Models\Room;
use App\Models\Site;
use App\Models\Trunk;
use App\Models\TrunkLink;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The physical diagram of a site: its devices, where they are kept, the
 * ports that are linked or cabled, the links between them and the patch
 * panels they go through, worked out from what is declared and never
 * stored. The page lays it out and draws it.
 *
 * Drawn are the firewalls, the routers, the switches and the access points
 * of the site, any other device of the site that has a link, and, at the
 * edge, the devices of other sites linked to them. Then, step by step until
 * nothing changes, any device a cabled path joins to a device drawn, by one
 * of its ports or by its address: a device of another site plugged into a
 * jack of the site stands at the edge. What is retired is left out.
 *
 * A connection that has a cabled path, a link whose physical path it is, a
 * cabling without a link or a device cabled by its address, is drawn one
 * segment per element of the path: from the port of the device to the port
 * of the panel; from the port of a panel to the port of another one, for
 * each link of a trunk, which the name of the trunk tells, and for each cord
 * between panels; then from the port of the last panel to the device at the
 * other end, the jack naming the segment when there is one. The panels it
 * goes through are drawn in the frame of their room, with the ports used
 * only. A cabling between two ports of one device leaves from its box and
 * comes back to it. A link the cabling contradicts keeps its direct line,
 * its cabling drawn beside it. The links between two given aggregates are
 * one direct line, which leaves from a port named by the aggregate on each
 * side; the cabled path of each of them is told with it.
 *
 * Each deviation is on what it is about: those of a link on its line, or on
 * the first segment of its cabling; those of a trunk and of a cord between
 * panels on their own segment, with the medium of a link that goes through
 * a trunk of another kind; a loop, on the panels drawn it goes through.
 *
 * Each connection is read from top to bottom, by the type of its devices
 * whatever their site: from a firewall or a router to a switch, from a
 * switch to any other device. A firewall of another site thus stands above
 * the switches of the site. Between two devices of the same rank, from the
 * one that has the more links to the other, all its links counted, those
 * that leave the diagram too, then by name.
 * Devices, panels, ports and links are given in the order of their names:
 * the same data always gives the same diagram.
 *
 * The number of queries does not depend on the number of devices, of
 * links, of jacks, nor of trunks.
 *
 * @phpstan-type Deviation array{kind: string, reason: string, action?: array<string, int|string>}
 * @phpstan-type DiagramPort array{key: string, name: string}
 * @phpstan-type DiagramDevice array{key: string, id: int, name: string, type: string, type_label: string, end_device: bool, planned: bool, site: array{id: int, name: string}|null, members: int, place: string|null, ports: list<DiagramPort>, deviations: list<Deviation>}
 * @phpstan-type DiagramPanel array{key: string, id: int, name: string, planned: bool, place: string, ports: list<DiagramPort>, deviations?: list<Deviation>}
 * @phpstan-type DiagramTrunk array{id: int, name: string, medium_label: string}
 * @phpstan-type DiagramPlace array{key: string, kind: string, name: string, technical: bool, children: list<mixed>}
 * @phpstan-type DiagramLink array{key: string, connection: string, segment: string, source: string, source_port: string|null, target: string, target_port: string|null, ends: array{0: string, 1: string}, label: string|null, jack: string|null, through: string|null, paths: list<string>, links_count: int, medium: string|null, medium_label: string|null, fibre: bool, planned: bool, deviations: list<Deviation>, trunk?: DiagramTrunk}
 * @phpstan-type Diagram array{site: array{id: int, name: string, code: string|null}, devices: list<DiagramDevice>, panels: list<DiagramPanel>, places: list<DiagramPlace>, links: list<DiagramLink>, summary: array{devices: int, end_devices: int, undrawn: int, links: int, deviations: int}}
 * @phpstan-type End array{device: Device, port: DiagramPort|null}
 * @phpstan-type Common array{links_count: int, medium: string|null, medium_label: string|null, fibre: bool, planned: bool}
 * @phpstan-type Told array{path: list<Deviation>, trunks: array<int, list<Deviation>>}
 * @phpstan-type DrawnLink array{key: string, connection: string, segment: string, source: string, source_port: string|null, target: string, target_port: string|null, ends: array{0: string, 1: string}, label: string|null, jack: string|null, through: string|null, paths: list<string>, links_count: int, medium: string|null, medium_label: string|null, fibre: bool, planned: bool, deviations: list<Deviation>, trunk?: DiagramTrunk, order: list<string>}
 */
final class PhysicalDiagram
{
    /**
     * The types of device drawn whether they have a link or not: those
     * that make the network.
     */
    public const array DRAWN_TYPES = [DeviceType::Firewall, DeviceType::Router, DeviceType::Switch, DeviceType::AccessPoint];

    /**
     * The end devices: what the page can hide, with their connections, to
     * show the network alone.
     */
    public const array END_DEVICE_TYPES = [DeviceType::Workstation, DeviceType::Laptop, DeviceType::Printer, DeviceType::IpPhone, DeviceType::Camera];

    /**
     * The key of the frame of the devices kept in no room.
     */
    public const string UNPLACED = 'unplaced';

    /** A line from one port to the other. */
    public const string DIRECT = 'direct';

    /** The segment between the port of a device and the port of a panel. */
    public const string RACK = 'rack';

    /** The segment between the port of a panel and the device plugged in, named by the jack. */
    public const string OFFICE = 'office';

    /** The segment between the ports of two panels, along a link of a trunk, named by the trunk. */
    public const string TRUNK = 'trunk';

    /** The segment between two ports of panels, along a cord laid between them. */
    public const string PANEL_CORD = 'panel_cord';

    public function __construct(
        private readonly LinkDeviations $linkDeviations,
        private readonly DiagramDeviceDeviations $deviceDeviations,
        private readonly CablingDeviations $cablingDeviations,
        private readonly CabledPaths $paths,
    ) {}

    /**
     * @return Diagram
     */
    public function of(Site $site): array
    {
        // Every device of the site, where it is kept and what it is made of.
        $siteDevices = Device::query()
            ->where('site_id', $site->id)
            ->with(['site', 'room.floor.building'])
            ->withCount('members')
            ->get()
            ->keyBy('id');

        // Every link one of whose ends is on the site, retired ones too:
        // whether an aggregate faces one same aggregate is told by all the
        // links between two devices.
        $links = Link::query()
            ->whereHas('ends.port', fn (Builder $query) => $query->whereIn('device_id', Device::query()->select('id')->where('site_id', $site->id)))
            ->with([
                ...LinkDeviations::RELATIONS,
                'ends.port.device' => fn ($query) => $query->withCount('members'),
                'ends.port.device.site',
            ])
            ->get();

        // A link may join two sites: the cabling of each end is read on its
        // own site.
        $map = $this->paths->of([
            $site->id,
            ...$links->flatMap(fn (Link $link): array => $link->ends->map(fn ($end): int => $end->port->device->site_id)->all())->all(),
        ]);

        $linkDeviations = $this->linkDeviations->ofLinks($links, cabling: $map);

        $lines = $this->lines($links, $linkDeviations);

        // The cabling drawn is the one of the panels of the site.
        $pairs = array_values(array_filter($map->pairs(), fn (array $pair): bool => self::isDrawn($pair['path'], $site)));
        $addressed = array_values(array_filter($map->addressed(), fn (array $one): bool => self::isDrawn($one['path'], $site)));

        // The devices at an end of a line, and how many links each has:
        // what orders two devices of the same rank.
        $linked = [];

        foreach ($lines as $line) {
            foreach ([$line['near'], $line['far']] as $end) {
                $linked[$end['device']->id] = true;
            }
        }

        $degree = $this->degrees(array_keys($linked));

        /** @var array<int, Device> $drawn */
        $drawn = [];

        foreach ($siteDevices as $device) {
            if ($device->status !== Status::Retired && (in_array($device->type, self::DRAWN_TYPES, true) || isset($linked[$device->id]))) {
                $drawn[$device->id] = $device;
            }
        }

        foreach ($lines as $line) {
            foreach ([$line['near'], $line['far']] as $end) {
                // A device of the site keeps the attributes read with it.
                $drawn[$end['device']->id] ??= $siteDevices->get($end['device']->id) ?? $end['device'];
            }
        }

        $drawn = $this->cabledTo($drawn, $pairs, $addressed, $siteDevices);

        /** @var array<int, array<string, DiagramPort>> $ports */
        $ports = [];
        /** @var array<int, PatchPanel> $panels */
        $panels = [];
        /** @var array<int, array<string, DiagramPort>> $panelPorts */
        $panelPorts = [];
        /** @var list<DrawnLink> $diagramLinks */
        $diagramLinks = [];

        // The links whose cabling is drawn instead of their direct line.
        $cabled = [];
        $aggregatedOf = [];

        foreach ($lines as $line) {
            foreach ($line['links'] as $link) {
                if ($line['aggregated']) {
                    $aggregatedOf[$link->id] = true;
                }
            }
        }

        $cablings = [];

        foreach ($pairs as $pair) {
            if ($pair['state'] === CablingMap::CONFIRMED) {
                $link = $pair['links'][0];

                // An aggregated link stays one line; a link to a device
                // that is not drawn is drawn nowhere.
                if (isset($aggregatedOf[$link->id]) || ! isset($drawn[$pair['a']->device_id], $drawn[$pair['b']->device_id])) {
                    continue;
                }

                $cabled[$link->id] = true;
                $cablings[] = ['key' => 'link-'.$link->id, 'pair' => $pair, 'link' => $link];

                continue;
            }

            if (isset($drawn[$pair['a']->device_id], $drawn[$pair['b']->device_id])) {
                // Named by its first jack, or else by the first port of a
                // panel it goes through: one cabling at most goes through
                // either.
                $jack = $pair['path']->jacks()[0] ?? null;

                $cablings[] = [
                    'key' => $jack === null ? 'cabling-port-'.$pair['path']->panelPorts()[0]->id : 'cabling-'.$jack->id,
                    'pair' => $pair,
                    'link' => null,
                ];
            }
        }

        foreach ($lines as $line) {
            [$source, $target] = $this->downwards($line['near'], $line['far'], $degree);
            $first = $line['links'][0];

            if (! $line['aggregated'] && isset($cabled[$first->id])) {
                continue;
            }

            foreach ([$source, $target] as $end) {
                $ports[$end['device']->id][$end['port']['key']] = $end['port'];
            }

            $count = count($line['links']);

            $diagramLinks[] = [
                ...$this->ofLink($line['links']),
                'key' => $line['key'],
                'connection' => $line['key'],
                'segment' => self::DIRECT,
                'source' => 'device-'.$source['device']->id,
                'source_port' => $source['port']['key'],
                'target' => 'device-'.$target['device']->id,
                'target_port' => $target['port']['key'],
                'ends' => [self::endName($source), self::endName($target)],
                'label' => $line['aggregated']
                    ? trans_choice(':near ↔ :far · :count link|:near ↔ :far · :count links', $count, ['near' => $source['port']['name'], 'far' => $target['port']['name']])
                    : null,
                'jack' => null,
                'through' => null,
                // The cabled path of each link of an aggregated line.
                'paths' => $line['aggregated'] ? $this->pathsOf($line['links'], $source['device'], $map) : [],
                'links_count' => $count,
                'deviations' => $line['deviations'],
                // What orders the links: their two ends, by name.
                'order' => [$source['device']->name, $source['port']['name'], $target['device']->name, $target['port']['name']],
            ];
        }

        // The cablings, each element of their path in a segment.
        foreach ($cablings as $cabling) {
            $pair = $cabling['pair'];
            $link = $cabling['link'];
            $patched = ['device' => $drawn[$pair['a']->device_id], 'port' => self::port($pair['a'])];
            $plugged = ['device' => $drawn[$pair['b']->device_id], 'port' => self::port($pair['b'])];

            // The link as the lines read it, with its deviations.
            $line = $link === null ? null : array_find($lines, fn (array $one): bool => array_any($one['links'], fn (Link $other): bool => $other->id === $link->id));

            // What a trunk tells of the link is told on the trunk.
            $onTrunks = $map->mediaOfPair($pair);

            array_push($diagramLinks, ...$this->segments(
                $cabling['key'],
                $pair['path'],
                $patched,
                [$plugged],
                $degree,
                $this->ofLink($line === null ? [] : $line['links']),
                [
                    'path' => $line === null
                        ? $map->ofPair($pair)
                        : array_values(array_filter($line['deviations'], fn (array $deviation): bool => ! in_array($deviation, array_merge(...array_values($onTrunks)), true))),
                    'trunks' => $onTrunks,
                ],
                $ports,
                $panels,
                $panelPorts,
            ));
        }

        // The devices cabled by their address, from the port patched to
        // their jack.
        foreach ($addressed as $one) {
            if (! isset($drawn[$one['port']->device_id])) {
                continue;
            }

            $patched = ['device' => $drawn[$one['port']->device_id], 'port' => self::port($one['port'])];
            $devices = array_values(array_filter(
                array_map(fn (Device $device): ?Device => $drawn[$device->id] ?? null, $one['devices']),
            ));

            usort($devices, fn (Device $a, Device $b): int => strnatcasecmp($a->name, $b->name) ?: $a->id <=> $b->id);

            array_push($diagramLinks, ...$this->segments(
                'addressed-'.$one['jack']->id,
                $one['path'],
                $patched,
                array_map(fn (Device $device): array => ['device' => $device, 'port' => null], $devices),
                $degree,
                $this->ofLink([]),
                ['path' => [], 'trunks' => []],
                $ports,
                $panels,
                $panelPorts,
            ));
        }

        usort($diagramLinks, fn (array $a, array $b): int => $this->byNames($a['order'], $b['order']) ?: strcmp($a['key'], $b['key']));

        $deviceDeviations = $this->deviceDeviations->of(array_values(array_filter($drawn, fn (Device $device): bool => $device->site_id === $site->id)));

        $devices = array_values($drawn);

        usort($devices, fn (Device $a, Device $b): int => strnatcasecmp($a->name, $b->name) ?: $a->id <=> $b->id);

        $diagramDevices = array_map(function (Device $device) use ($site, $ports, $deviceDeviations): array {
            $own = $device->site_id === $site->id;

            return [
                'key' => 'device-'.$device->id,
                'id' => $device->id,
                'name' => $device->name,
                'type' => $device->type->value,
                'type_label' => (string) __($device->type->label()),
                'end_device' => in_array($device->type, self::END_DEVICE_TYPES, true),
                'planned' => $device->status === Status::Planned,
                'site' => $own ? null : ['id' => $device->site->id, 'name' => $device->site->name],
                'members' => (int) ($device->members_count ?? 0),
                'place' => $own ? ($device->room_id === null ? self::UNPLACED : 'room-'.$device->room_id) : null,
                'ports' => self::sorted($ports[$device->id] ?? []),
                'deviations' => $deviceDeviations[$device->id] ?? [],
            ];
        }, $devices);

        $panelDeviations = self::loopsOn($map, $panels);

        $diagramPanels = array_values(array_map(fn (PatchPanel $panel): array => [
            'key' => 'patch_panel-'.$panel->id,
            'id' => $panel->id,
            'name' => $panel->name,
            'planned' => $panel->status === Status::Planned,
            'place' => 'room-'.$panel->room_id,
            'ports' => self::sorted($panelPorts[$panel->id] ?? []),
            ...(isset($panelDeviations[$panel->id]) ? ['deviations' => $panelDeviations[$panel->id]] : []),
        ], $panels));

        usort($diagramPanels, fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']) ?: $a['id'] <=> $b['id']);

        $undrawn = $siteDevices->filter(fn (Device $device): bool => $device->status !== Status::Retired && ! isset($drawn[$device->id]))->count();
        $ends = array_filter($diagramDevices, fn (array $device): bool => $device['end_device']);

        return [
            'site' => ['id' => $site->id, 'name' => $site->name, 'code' => $site->code],
            'devices' => $diagramDevices,
            'panels' => $diagramPanels,
            'places' => $this->places($diagramDevices, $siteDevices, $panels),
            'links' => array_map(function (array $link): array {
                unset($link['order']);

                return $link;
            }, $diagramLinks),
            'summary' => [
                'devices' => count($diagramDevices) - count($ends),
                'end_devices' => count($ends),
                'undrawn' => $undrawn,
                'links' => count($lines),
                'deviations' => array_sum(array_map(fn (array $device): int => count($device['deviations']), $diagramDevices))
                    + self::cablingDeviationsCount($diagramLinks, $diagramPanels),
            ],
        ];
    }

    /**
     * How many deviations the links and the panels drawn tell. The same one
     * may be drawn twice and is counted once: a cabling that contradicts a
     * link tells what the direct line of the link already tells, two links
     * go through the same trunk, a loop goes through two panels. The page
     * lists them the same way.
     *
     * @param  list<DrawnLink>  $links
     * @param  list<DiagramPanel>  $panels
     */
    private static function cablingDeviationsCount(array $links, array $panels): int
    {
        $direct = array_filter($links, fn (array $link): bool => $link['segment'] === self::DIRECT);
        $segments = array_filter($links, fn (array $link): bool => $link['segment'] !== self::DIRECT);

        $count = 0;
        $told = [];

        foreach ($direct as $link) {
            $count += count($link['deviations']);

            foreach ($link['deviations'] as $deviation) {
                $told[$deviation['kind'].'|'.$deviation['reason']] = true;
            }
        }

        foreach ([...array_column($segments, 'deviations'), ...array_column($panels, 'deviations')] as $deviations) {
            foreach ($deviations as $deviation) {
                $key = $deviation['kind'].'|'.$deviation['reason'];

                if (! isset($told[$key])) {
                    $told[$key] = true;
                    $count++;
                }
            }
        }

        return $count;
    }

    /**
     * The loops of trunks and of cords that go through the panels drawn, by
     * panel. A loop leads to no device: only another path draws its panels.
     *
     * @param  array<int, PatchPanel>  $panels
     * @return array<int, list<Deviation>>
     */
    private static function loopsOn(CablingMap $map, array $panels): array
    {
        $deviations = [];

        foreach ($map->loops() as $loop) {
            $through = array_unique(array_map(fn (PatchPanelPort $port): int => $port->patch_panel_id, $loop->panelPorts()));

            foreach ($through as $id) {
                if (isset($panels[$id])) {
                    $deviations[$id][] = $map->ofLoop($loop);
                }
            }
        }

        return $deviations;
    }

    /**
     * The devices drawn, with every device a cabled path joins to one of
     * them, step by step until nothing changes: two ports cabled to each
     * other, a port and the devices cabled to it by their address.
     *
     * @param  array<int, Device>  $drawn
     * @param  list<array{a: Port, b: Port, path: CabledPath, state: string, links: list<Link>}>  $pairs
     * @param  list<array{port: Port, path: CabledPath, jack: Jack, devices: list<Device>}>  $addressed
     * @param  Collection<int, Device>  $siteDevices
     * @return array<int, Device>
     */
    private function cabledTo(array $drawn, array $pairs, array $addressed, Collection $siteDevices): array
    {
        $groups = [
            ...array_map(fn (array $pair): array => [$pair['a']->device, $pair['b']->device], $pairs),
            ...array_map(fn (array $one): array => [$one['port']->device, ...$one['devices']], $addressed),
        ];

        $others = [];

        do {
            $grown = false;

            foreach ($groups as $group) {
                if (! array_any($group, fn (Device $device): bool => isset($drawn[$device->id]))) {
                    continue;
                }

                foreach ($group as $device) {
                    if (! isset($drawn[$device->id])) {
                        $drawn[$device->id] = $siteDevices->get($device->id) ?? $device;
                        $grown = true;

                        if (! $siteDevices->has($device->id)) {
                            $others[] = $drawn[$device->id];
                        }
                    }
                }
            }
        } while ($grown);

        // A device of another site plugged into a jack of the site, by its
        // address: drawn at the edge, with its site.
        if ($others !== []) {
            (new Collection($others))->loadMissing('site')->loadCount('members');
        }

        return $drawn;
    }

    /**
     * The segments of a cabling, one per element of its path: from the port
     * it starts from to the port of a panel, from the port of a panel to the
     * one a trunk or a cord joins it to, then to each device at the other
     * end. They are read from top to bottom as a link is. A jack names the
     * segment it is on, a trunk its own.
     *
     * The deviations of the cabling go on its first cord, of a device or
     * between two panels, which nothing names: there is one on every path,
     * since a jack and a trunk both end at the back of a panel. Those of a
     * trunk and of a cord between panels go on theirs.
     *
     * @param  array{device: Device, port: DiagramPort}  $from
     * @param  list<End>  $to
     * @param  array<int, int>  $degree
     * @param  Common  $common
     * @param  Told  $told  The deviations of the cabling, and those each trunk tells of it, by trunk.
     * @param  array<int, array<string, DiagramPort>>  $ports
     * @param  array<int, PatchPanel>  $panels
     * @param  array<int, array<string, DiagramPort>>  $panelPorts
     * @return list<DrawnLink>
     */
    private function segments(string $key, CabledPath $path, array $from, array $to, array $degree, array $common, array $told, array &$ports, array &$panels, array &$panelPorts): array
    {
        if ($to === []) {
            return [];
        }

        foreach ([$from, ...$to] as $end) {
            if ($end['port'] !== null) {
                $ports[$end['device']->id][$end['port']['key']] = $end['port'];
            }
        }

        // The side it starts from above, unless the device at the other end
        // stands higher.
        [$upper] = $this->downwards($from, $to[0], $degree);
        $above = $upper === $from;

        $shared = [
            ...$common,
            'connection' => $key,
            'ends' => [self::endName($from), implode(', ', array_map(fn (array $end): string => self::endName($end), $to))],
            'through' => $path->through(),
            'order' => $above
                ? [$from['device']->name, $from['port']['name'], $to[0]['device']->name, $to[0]['port']['name'] ?? '']
                : [$to[0]['device']->name, $to[0]['port']['name'] ?? '', $from['device']->name, $from['port']['name']],
        ];

        $segments = [];
        $node = ['device-'.$from['device']->id, $from['port']['key']];
        // What is between the last node and the next one: a cord when nothing
        // is told.
        $between = null;
        $previous = null;

        foreach ($path->elements as $element) {
            if (! $element instanceof PatchPanelPort) {
                $between = $element;

                continue;
            }

            $panel = $element->panel;
            $portKey = 'panel-port-'.$element->id;
            $panels[$panel->id] = $panel;
            $panelPorts[$panel->id][$portKey] = ['key' => $portKey, 'name' => (string) $element->number];
            $next = ['patch_panel-'.$panel->id, $portKey];

            $segments[] = match (true) {
                $between instanceof TrunkLink => $this->trunkSegment($key, $between, [$previous?->panel, $panel], $node, $next, $above, $shared, $told['trunks'][$between->trunk_id] ?? []),
                $between instanceof PanelCord => self::segment($key.'-cord-'.$between->id, self::PANEL_CORD, $node, $next, $above, null, $shared, $this->cablingDeviations->ofPanelCord(self::joining($between, $previous, $element))),
                $between instanceof Jack => self::segment($key.'-office', self::OFFICE, $node, $next, $above, $between->label, $shared),
                default => self::segment($key.'-rack', self::RACK, $node, $next, $above, null, $shared),
            };

            $node = $next;
            $between = null;
            $previous = $element;
        }

        foreach ($to as $end) {
            $kind = $between instanceof Jack ? self::OFFICE : self::RACK;
            $segmentKey = $key.'-'.$kind;

            // A device cabled by its address, then the second end of the same
            // kind as the first one.
            if (count($to) > 1 || $end['port'] === null) {
                $segmentKey .= '-'.$end['device']->id;
            } elseif (array_any($segments, fn (array $one): bool => $one['key'] === $segmentKey)) {
                $segmentKey .= '-2';
            }

            $segments[] = self::segment($segmentKey, $kind, $node, ['device-'.$end['device']->id, $end['port']['key'] ?? null], $above, $between instanceof Jack ? $between->label : null, $shared);
        }

        foreach ($segments as $index => $segment) {
            if (in_array($segment['segment'], [self::RACK, self::PANEL_CORD], true)) {
                $segments[$index] = [...$segment, 'deviations' => [...$told['path'], ...$segment['deviations']]];

                break;
            }
        }

        return $segments;
    }

    /**
     * The segment along a link of a trunk: its name, its cable, and what
     * differs on it, its connectors and the medium of the link it carries.
     * It is planned when the trunk is, whatever the link.
     *
     * @param  array{0: PatchPanel|null, 1: PatchPanel}  $panels  The panels it joins, as the path goes.
     * @param  array{0: string, 1: string|null}  $from
     * @param  array{0: string, 1: string|null}  $to
     * @param  array{links_count: int, medium: string|null, medium_label: string|null, fibre: bool, planned: bool, connection: string, ends: array{0: string, 1: string}, through: string, order: list<string>}  $shared
     * @param  list<Deviation>  $media
     * @return DrawnLink
     */
    private function trunkSegment(string $key, TrunkLink $link, array $panels, array $from, array $to, bool $above, array $shared, array $media): array
    {
        $trunk = self::between($link->trunk, $panels);

        return [
            ...self::segment($key.'-trunk-'.$link->id, self::TRUNK, $from, $to, $above, null, [
                ...$shared,
                'fibre' => $trunk->medium->family() === CableFamily::Fibre,
                'planned' => $shared['planned'] || $trunk->status === Status::Planned,
            ], [...$this->cablingDeviations->ofTrunk($trunk), ...$media]),
            'trunk' => ['id' => $trunk->id, 'name' => $trunk->name, 'medium_label' => $trunk->mediumLabel()],
        ];
    }

    /**
     * A trunk with its two panels, which the path has already read.
     *
     * @param  array{0: PatchPanel|null, 1: PatchPanel}  $panels
     */
    private static function between(Trunk $trunk, array $panels): Trunk
    {
        foreach ($panels as $panel) {
            if ($panel?->id === $trunk->panel_a_id) {
                $trunk->setRelation('panelA', $panel);
            }

            if ($panel?->id === $trunk->panel_b_id) {
                $trunk->setRelation('panelB', $panel);
            }
        }

        return $trunk;
    }

    /**
     * A cord between panels with the two ports it joins, which the path has
     * already read.
     */
    private static function joining(PanelCord $cord, ?PatchPanelPort ...$ports): PanelCord
    {
        $ends = [];

        foreach ($ports as $port) {
            if ($port?->panelCordEnd !== null) {
                $ends[] = $port->panelCordEnd->setRelation('panelPort', $port);
            }
        }

        return $cord->setRelation('ends', new Collection($ends));
    }

    /**
     * One segment of a cabling, from a node and its port to the next one
     * along its path, drawn from top to bottom. The segments that go to a
     * device cabled by its address have no port there: they end on its edge.
     *
     * @param  array{0: string, 1: string|null}  $from
     * @param  array{0: string, 1: string|null}  $to
     * @param  bool  $above  Whether the path starts from above.
     * @param  array{links_count: int, medium: string|null, medium_label: string|null, fibre: bool, planned: bool, connection: string, ends: array{0: string, 1: string}, through: string, order: list<string>}  $shared
     * @param  list<Deviation>  $deviations
     * @return DrawnLink
     */
    private static function segment(string $key, string $kind, array $from, array $to, bool $above, ?string $jack, array $shared, array $deviations = []): array
    {
        [$source, $target] = $above ? [$from, $to] : [$to, $from];

        return [
            'key' => $key,
            'connection' => $shared['connection'],
            'segment' => $kind,
            'source' => $source[0],
            'source_port' => $source[1],
            'target' => $target[0],
            'target_port' => $target[1],
            'ends' => $shared['ends'],
            'label' => null,
            'jack' => $jack,
            'through' => $shared['through'],
            'paths' => [],
            'links_count' => $shared['links_count'],
            'medium' => $shared['medium'],
            'medium_label' => $shared['medium_label'],
            'fibre' => $shared['fibre'],
            'planned' => $shared['planned'],
            'deviations' => $deviations,
            'order' => $shared['order'],
        ];
    }

    /**
     * What a line or a segment tells of its links: how many, their medium,
     * whether they are planned. Nothing for a cabling without a link.
     *
     * @param  list<Link>  $links
     * @return array{links_count: int, medium: string|null, medium_label: string|null, fibre: bool, planned: bool}
     */
    private function ofLink(array $links): array
    {
        $first = $links[0] ?? null;

        return [
            'links_count' => count($links),
            'medium' => $first?->medium?->value,
            'medium_label' => $first?->mediumLabel(),
            'fibre' => in_array($first?->medium, [LinkMedium::FiberMultimode, LinkMedium::FiberSinglemode], true),
            'planned' => $links !== [] && array_all($links, fn (Link $link): bool => $link->status === Status::Planned),
        ];
    }

    /**
     * The cabled path of each link of an aggregated line, its ports from
     * the side of the device above: "1/0/23 ↔ 1/0/1 through PB-B 13 › B.13".
     *
     * @param  list<Link>  $links
     * @return list<string>
     */
    private function pathsOf(array $links, Device $above, CablingMap $map): array
    {
        $paths = [];

        foreach ($links as $link) {
            $path = $map->throughOf($link);

            if ($path === null) {
                continue;
            }

            [$near, $far] = $link->portsFrom($above->id);

            $paths[] = (string) __(':near ↔ :far through :path', [
                'near' => $near->name,
                'far' => $far->name,
                'path' => $path,
            ]);
        }

        return $paths;
    }

    /**
     * Whether a cabled path is drawn: it goes through the panels of the
     * site. Neither a cord nor a trunk joins two sites, so the first one
     * tells it for all.
     */
    private static function isDrawn(CabledPath $path, Site $site): bool
    {
        return $path->panelPorts()[0]->panel->siteId() === $site->id;
    }

    /**
     * @return DiagramPort
     */
    private static function port(Port $port): array
    {
        return ['key' => 'port-'.$port->id, 'name' => $port->name];
    }

    /**
     * An end as a tooltip names it: its device, then its port, if any.
     *
     * @param  array{device: Device, port: DiagramPort|null}  $end
     */
    private static function endName(array $end): string
    {
        return $end['port'] === null ? $end['device']->name : $end['device']->name.' › '.$end['port']['name'];
    }

    /**
     * Ports in the order of their names.
     *
     * @param  array<string, DiagramPort>  $ports
     * @return list<DiagramPort>
     */
    private static function sorted(array $ports): array
    {
        $sorted = array_values($ports);

        usort($sorted, fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']) ?: strcmp($a['key'], $b['key']));

        return $sorted;
    }

    /**
     * The links to draw, not retired and between two devices that are not
     * either: the links between the ports of two aggregates are one line,
     * any other link a line of its own. Each line has its two ends, a
     * device and a port, and the deviations of its links, each once.
     *
     * @param  Collection<int, Link>  $links
     * @param  array<int, list<Deviation>>  $deviations
     * @return list<array{key: string, aggregated: bool, links: list<Link>, near: array{device: Device, port: DiagramPort}, far: array{device: Device, port: DiagramPort}, deviations: list<Deviation>}>
     */
    private function lines(Collection $links, array $deviations): array
    {
        $lines = [];

        $ordered = $links->sortBy(fn (Link $link): int => $link->id);

        foreach ($ordered as $link) {
            [$near, $far] = $link->portsFrom();

            if ($link->status === Status::Retired || $near->device->status === Status::Retired || $far->device->status === Status::Retired) {
                continue;
            }

            $aggregated = $near->aggregate !== null && $far->aggregate !== null;

            // The same line whichever end its links start from.
            if ($aggregated && $near->aggregate->id > $far->aggregate->id) {
                [$near, $far] = [$far, $near];
            }

            $key = $aggregated
                ? 'aggregated-'.$near->aggregate?->id.'-'.$far->aggregate?->id
                : 'link-'.$link->id;

            $lines[$key] ??= [
                'key' => $key,
                'aggregated' => $aggregated,
                'links' => [],
                'near' => ['device' => $near->device, 'port' => $this->end($near, $aggregated)],
                'far' => ['device' => $far->device, 'port' => $this->end($far, $aggregated)],
                'deviations' => [],
            ];

            $lines[$key]['links'][] = $link;

            foreach ($deviations[$link->id] ?? [] as $deviation) {
                if (! in_array($deviation, $lines[$key]['deviations'], true)) {
                    $lines[$key]['deviations'][] = $deviation;
                }
            }
        }

        return array_values($lines);
    }

    /**
     * The port an end of a line leaves from: the port itself, or its
     * aggregate for an aggregated link.
     *
     * @return DiagramPort
     */
    private function end(Port $port, bool $aggregated): array
    {
        $aggregate = $port->aggregate;

        return $aggregated && $aggregate !== null
            ? ['key' => 'aggregate-'.$aggregate->id, 'name' => $aggregate->name]
            : ['key' => 'port-'.$port->id, 'name' => $port->name];
    }

    /**
     * The two ends of a connection, the one above first.
     *
     * @template TEnd of array{device: Device, port: DiagramPort|null}
     *
     * @param  TEnd  $one
     * @param  TEnd  $other
     * @param  array<int, int>  $degree
     * @return array{0: TEnd, 1: TEnd}
     */
    private function downwards(array $one, array $other, array $degree): array
    {
        $a = $one['device'];
        $b = $other['device'];

        $rank = [self::rank($a), self::rank($b)];

        if ($rank[0] !== $rank[1]) {
            return $rank[0] < $rank[1] ? [$one, $other] : [$other, $one];
        }

        $first = ($degree[$b->id] ?? 0) <=> ($degree[$a->id] ?? 0)
            ?: strnatcasecmp($a->name, $b->name)
            ?: $a->id <=> $b->id;

        return $first <= 0 ? [$one, $other] : [$other, $one];
    }

    /**
     * How many links each of these devices has, all of them, those that
     * leave the diagram too, retired ones left out. A port has one link at
     * most: these are its ports that are linked.
     *
     * @param  list<int>  $ids
     * @return array<int, int>
     */
    private function degrees(array $ids): array
    {
        return Device::query()
            ->whereKey($ids)
            ->withCount(['ports as links_count' => fn (Builder $query) => $query->whereHas(
                'linkEnd.link',
                fn (Builder $link) => $link->where('status', '!=', Status::Retired->value),
            )])
            ->get()
            ->mapWithKeys(fn (Device $device): array => [$device->id => (int) $device->getAttribute('links_count')])
            ->all();
    }

    /**
     * How high a device stands: the firewalls and the routers, then the
     * switches, then any other device.
     */
    private static function rank(Device $device): int
    {
        return match ($device->type) {
            DeviceType::Firewall, DeviceType::Router => 0,
            DeviceType::Switch => 1,
            default => 2,
        };
    }

    /**
     * The places of what is drawn of the site, its devices and its panels:
     * each building, its floors and their rooms, only those that keep
     * something drawn, by name, the floors by level; then the frame of the
     * devices kept in no room, if any.
     *
     * @param  list<DiagramDevice>  $devices
     * @param  Collection<int, Device>  $siteDevices
     * @param  array<int, PatchPanel>  $panels
     * @return list<DiagramPlace>
     */
    private function places(array $devices, Collection $siteDevices, array $panels): array
    {
        /** @var array<int, Room> $rooms */
        $rooms = [];
        $unplaced = false;

        foreach ($devices as $device) {
            if ($device['site'] !== null) {
                continue;
            }

            $room = $siteDevices->get($device['id'])?->room;

            if ($room === null) {
                $unplaced = true;

                continue;
            }

            $rooms[$room->id] = $room;
        }

        foreach ($panels as $panel) {
            $rooms[$panel->room_id] ??= $panel->room;
        }

        $buildings = [];

        foreach ($rooms as $room) {
            $floor = $room->floor;
            $building = $floor->building;

            $buildings[$building->id] ??= ['building' => $building, 'floors' => []];
            $buildings[$building->id]['floors'][$floor->id] ??= ['floor' => $floor, 'rooms' => []];
            $buildings[$building->id]['floors'][$floor->id]['rooms'][] = $room;
        }

        uasort($buildings, fn (array $a, array $b): int => strnatcasecmp($a['building']->name, $b['building']->name) ?: $a['building']->id <=> $b['building']->id);

        $places = [];

        foreach ($buildings as $entry) {
            $floors = $entry['floors'];

            uasort($floors, fn (array $a, array $b): int => $a['floor']->level <=> $b['floor']->level ?: $a['floor']->id <=> $b['floor']->id);

            $places[] = [
                'key' => 'building-'.$entry['building']->id,
                'kind' => 'building',
                'name' => $entry['building']->name,
                'technical' => false,
                'children' => array_values(array_map(function (array $floorEntry): array {
                    $floorRooms = $floorEntry['rooms'];

                    usort($floorRooms, fn (Room $a, Room $b): int => strnatcasecmp($a->name, $b->name) ?: $a->id <=> $b->id);

                    return [
                        'key' => 'floor-'.$floorEntry['floor']->id,
                        'kind' => 'floor',
                        'name' => $floorEntry['floor']->name,
                        'technical' => false,
                        'children' => array_map(fn (Room $room): array => [
                            'key' => 'room-'.$room->id,
                            'kind' => 'room',
                            'name' => $room->name,
                            'technical' => $room->is_technical,
                            'children' => [],
                        ], $floorRooms),
                    ];
                }, $floors)),
            ];
        }

        if ($unplaced) {
            $places[] = ['key' => self::UNPLACED, 'kind' => 'unplaced', 'name' => (string) __('Without a room'), 'technical' => false, 'children' => []];
        }

        return $places;
    }

    /**
     * Two lists of names compared one by one, as names are sorted: "sw-2"
     * before "sw-10", whatever the case.
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private function byNames(array $a, array $b): int
    {
        foreach ($a as $index => $name) {
            $compared = strnatcasecmp($name, $b[$index] ?? '');

            if ($compared !== 0) {
                return $compared;
            }
        }

        return 0;
    }
}
