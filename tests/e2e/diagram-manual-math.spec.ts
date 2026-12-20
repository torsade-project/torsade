// torsade/tests/e2e/diagram-manual-math.spec.ts
// No page is opened here: the plain test, without the fixtures that watch a
// browser.
import { expect, test } from '@playwright/test';
import {
    halfway,
    lineDashes,
    lineLabel,
    lineWidths,
    listedDeviations,
    listedOnPanels,
    rightAngled,
    warningPoint,
    withoutEndDevices,
} from '@/lib/diagram';
import type { LaidDiagram } from '@/lib/diagram';
import {
    facing,
    GRID,
    LIMIT,
    MANUAL,
    manualLayout,
    route,
    routeAround,
    snap,
} from '@/lib/diagramManual';
import type {
    DiagramDevice,
    DiagramLink,
    DiagramPanel,
    PhysicalDiagramData,
} from '@/types';

// The layout placed by hand, worked out without a browser: positions on the
// grid, the row of the devices not placed, ports on the side that faces the
// other end, links in right angles, frames around their devices and their
// panels. Then what the page shows without the end devices, the deviations
// it lists, and how a path through several panels is drawn.

const device = (
    name: string,
    place: string | null,
    ports: string[],
): DiagramDevice => ({
    key: `device-${name}`,
    id: name.length,
    name,
    type: 'switch',
    type_label: 'Switch',
    end_device: false,
    planned: false,
    site: null,
    members: 1,
    place,
    ports: ports.map((port) => ({ key: `port-${name}-${port}`, name: port })),
    deviations: [],
});

const link = (
    from: string,
    fromPort: string,
    to: string,
    toPort: string,
    label: string | null = null,
): DiagramLink => ({
    key: `link-${from}-${to}`,
    connection: `link-${from}-${to}`,
    segment: 'direct',
    source: `device-${from}`,
    source_port: `port-${from}-${fromPort}`,
    target: `device-${to}`,
    target_port: `port-${to}-${toPort}`,
    ends: [`${from} › ${fromPort}`, `${to} › ${toPort}`],
    label,
    jack: null,
    through: null,
    paths: [],
    links_count: 1,
    medium: null,
    medium_label: null,
    fibre: false,
    planned: false,
    deviations: [],
});

// A firewall above two switches in a room, a third switch in another room
// of the same floor, and an access point without a room.
const data: PhysicalDiagramData = {
    site: { id: 1, name: 'Siège', code: 'SIE' },
    devices: [
        device('fw', 'room-1', ['p1', 'p2']),
        device('sw-a', 'room-1', ['1', '2']),
        device('sw-b', 'room-1', ['1']),
        device('sw-c', 'room-2', ['1']),
        device('ap', 'unplaced', ['1']),
    ],
    panels: [],
    places: [
        {
            key: 'building-1',
            kind: 'building',
            name: 'Bâtiment',
            technical: false,
            children: [
                {
                    key: 'floor-1',
                    kind: 'floor',
                    name: 'Rez-de-chaussée',
                    technical: false,
                    children: [
                        {
                            key: 'room-1',
                            kind: 'room',
                            name: 'Local technique',
                            technical: true,
                            children: [],
                        },
                        {
                            key: 'room-2',
                            kind: 'room',
                            name: 'Bureaux',
                            technical: false,
                            children: [],
                        },
                    ],
                },
            ],
        },
        {
            key: 'unplaced',
            kind: 'unplaced',
            name: 'Sans local',
            technical: false,
            children: [],
        },
    ],
    links: [
        link('fw', 'p1', 'sw-a', '1', 'Po1 ↔ Po1 · 2 liens'),
        link('fw', 'p2', 'sw-b', '1'),
        link('sw-a', '2', 'ap', '1'),
    ],
    summary: {
        devices: 5,
        end_devices: 0,
        undrawn: 0,
        links: 3,
        deviations: 0,
    },
};

// What the automatic layout gave: only the sizes matter here.
const auto: LaidDiagram = {
    x: 0,
    y: 0,
    width: 600,
    height: 400,
    places: [],
    devices: data.devices.map((one, index) => ({
        x: index * 200,
        y: 0,
        width: 160,
        height: 50,
        device: one,
        ports: one.ports.map((port) => ({
            key: port.key,
            name: port.name,
            x: 0,
            y: 0,
            width: 10,
            height: 10,
            label: { x: 0, y: 0, width: 30, height: 14 },
        })),
    })),
    panels: [],
    links: [
        {
            link: data.links[0],
            points: [],
            middle: { x: 0, y: 0 },
            label: { x: 0, y: 0, width: 120, height: 18 },
        },
    ],
};

const title = (): number => 100;

// --- The cabling ---------------------------------------------------------------

// A segment of a cabling, through the port 12 of the panel PB-B.
const segment = (
    connection: string,
    kind: 'rack' | 'office',
    from: [string, string | null],
    to: [string, string | null],
    extra: Partial<DiagramLink> = {},
): DiagramLink => ({
    key: `${connection}-${kind}`,
    connection,
    segment: kind,
    source: from[0],
    source_port: from[1],
    target: to[0],
    target_port: to[1],
    ends: ['sw › 1', 'pc'],
    label: null,
    jack: kind === 'office' ? 'B.12' : null,
    through: 'PB-B 12 › B.12',
    paths: [],
    links_count: 0,
    medium: null,
    medium_label: null,
    fibre: false,
    planned: false,
    deviations: [],
    ...extra,
});

const endDevice = (name: string, ports: string[]): DiagramDevice => ({
    ...device(name, 'room-2', ports),
    type: 'workstation',
    type_label: 'Poste fixe',
    end_device: true,
});

const panel: DiagramPanel = {
    key: 'patch_panel-1',
    id: 1,
    name: 'PB-B',
    planned: false,
    place: 'room-1',
    ports: [
        { key: 'panel-port-12', name: '12' },
        { key: 'panel-port-13', name: '13' },
    ],
};

// A switch cabled through the panel to a workstation by its address, and
// to an access point by a jack cord; the access point linked to a
// telephone.
const cabled: PhysicalDiagramData = {
    ...data,
    devices: [
        device('sw', 'room-1', ['1', '2']),
        endDevice('pc', []),
        device('ap', 'room-2', ['eth0', 'eth1']),
        endDevice('phone', ['lan']),
    ],
    panels: [panel],
    links: [
        segment(
            'addressed-12',
            'rack',
            ['device-sw', 'port-sw-1'],
            ['patch_panel-1', 'panel-port-12'],
        ),
        segment(
            'addressed-12',
            'office',
            ['patch_panel-1', 'panel-port-12'],
            ['device-pc', null],
            { key: 'addressed-12-office-1' },
        ),
        segment(
            'cabling-13',
            'rack',
            ['device-sw', 'port-sw-2'],
            ['patch_panel-1', 'panel-port-13'],
            {
                deviations: [
                    { kind: 'cabling_without_link', reason: 'Sans liaison' },
                ],
            },
        ),
        segment(
            'cabling-13',
            'office',
            ['patch_panel-1', 'panel-port-13'],
            ['device-ap', 'port-ap-eth0'],
        ),
        link('ap', 'eth1', 'phone', 'lan'),
    ],
    summary: {
        devices: 2,
        end_devices: 2,
        undrawn: 0,
        links: 1,
        deviations: 1,
    },
};

// --- A cabling through several panels ----------------------------------------------

const panelNamed = (id: number, place: string, ports: string[]) => ({
    key: `patch_panel-${id}`,
    id,
    name: `PB-${id}`,
    planned: false,
    place,
    ports: ports.map((name) => ({ key: `panel-port-${id}-${name}`, name })),
});

const trunk = { id: 1, name: 'R-01', medium_label: 'Fibre multimode OM4' };

// The switch of the room 1, the panel PB-1, the trunk R-01, the port 1 of
// the panel PB-2, a cord to its port 2, the jack B.12, then the device at
// the other end.
const through = (to: [string, string | null]): DiagramLink[] => {
    const line = (
        kind: DiagramLink['segment'],
        from: [string, string | null],
        target: [string, string | null],
        extra: Partial<DiagramLink> = {},
    ): DiagramLink => ({
        ...segment('link-9', 'rack', from, target, extra),
        key: `link-9-${kind}`,
        segment: kind,
    });

    return [
        line('office', ['patch_panel-2', 'panel-port-2-2'], to, {
            jack: 'B.12',
        }),
        line(
            'panel_cord',
            ['patch_panel-2', 'panel-port-2-1'],
            ['patch_panel-2', 'panel-port-2-2'],
        ),
        line(
            'rack',
            ['device-sw', 'port-sw-1'],
            ['patch_panel-1', 'panel-port-1-1'],
        ),
        line(
            'trunk',
            ['patch_panel-1', 'panel-port-1-1'],
            ['patch_panel-2', 'panel-port-2-1'],
            { trunk, fibre: true },
        ),
    ];
};

const long = (to: [string, string | null]): PhysicalDiagramData => ({
    ...cabled,
    panels: [
        panelNamed(1, 'room-1', ['1']),
        panelNamed(2, 'room-2', ['1', '2']),
    ],
    links: through(to),
});

// Every segment of a line, horizontal or vertical.
const rightAngles = (points: { x: number; y: number }[]): boolean =>
    points
        .slice(1)
        .every(
            (point, index) =>
                point.x === points[index].x || point.y === points[index].y,
        );

test('a position sits on the grid of 8, within its bounds', () => {
    expect(GRID).toBe(8);
    expect([snap(0), snap(3), snap(4), snap(13), snap(-13), snap(-4)]).toEqual([
        0, 0, 8, 16, -16, -0,
    ]);
    expect(snap(LIMIT + 100)).toBe(LIMIT);
    expect(snap(-LIMIT - 100)).toBe(-LIMIT);
});

test('a port is on the side of its device that faces the other end', () => {
    const box = { x: 0, y: 0, width: 160, height: 50 };

    expect(facing(box, { x: 80, y: 300 })).toBe('bottom');
    expect(facing(box, { x: 80, y: -300 })).toBe('top');
    expect(facing(box, { x: 600, y: 30 })).toBe('right');
    expect(facing(box, { x: -600, y: 30 })).toBe('left');
    // Along the diagonal of the box, its shape decides.
    expect(facing(box, { x: 80 + 160, y: 25 + 40 })).toBe('right');
    expect(facing(box, { x: 80 + 100, y: 25 + 60 })).toBe('bottom');
});

test('a link goes in right angles, out of each port by a short straight part', () => {
    for (const [from, fromSide, to, toSide] of [
        [{ x: 0, y: 0 }, 'bottom', { x: 200, y: 300 }, 'top'],
        [{ x: 0, y: 0 }, 'right', { x: 400, y: 120 }, 'left'],
        [{ x: 0, y: 0 }, 'bottom', { x: 300, y: 200 }, 'left'],
        [{ x: 0, y: 0 }, 'right', { x: 300, y: 200 }, 'top'],
        [{ x: 0, y: 0 }, 'bottom', { x: 0, y: 300 }, 'top'],
    ] as const) {
        const points = route(from, fromSide, to, toSide);

        expect(points[0]).toEqual(from);
        expect(points.at(-1)).toEqual(to);
        expect(rightAngles(points)).toBe(true);
        // No point twice in a row, no point in the middle of a straight
        // line.
        expect(points.length).toBeGreaterThanOrEqual(2);
    }

    // Straight down, it is a single segment.
    expect(route({ x: 0, y: 0 }, 'bottom', { x: 0, y: 300 }, 'top')).toEqual([
        { x: 0, y: 0 },
        { x: 0, y: 300 },
    ]);
    // Out of the bottom of one, into the top of the other, across halfway.
    expect(route({ x: 0, y: 0 }, 'bottom', { x: 200, y: 300 }, 'top')).toEqual([
        { x: 0, y: 0 },
        { x: 0, y: 150 },
        { x: 200, y: 150 },
        { x: 200, y: 300 },
    ]);
});

test('the devices placed keep their place, the others line up below them, by name', () => {
    const laid = manualLayout(
        auto,
        data,
        {
            'device-fw': { x: 160, y: 0 },
            'device-sw-a': { x: 0, y: 160 },
            'device-sw-c': { x: 400, y: 160 },
        },
        true,
        title,
    );
    const at = Object.fromEntries(
        laid.devices.map((item) => [item.device.name, item]),
    );

    expect([at.fw.x, at.fw.y, at['sw-a'].x, at['sw-a'].y]).toEqual([
        160, 0, 0, 160,
    ]);

    // The row: under the lowest device placed, from the left of the
    // leftmost one, on the grid, by name; each marked and a little taller.
    const row = Math.ceil((160 + 50 + MANUAL.rowGap) / GRID) * GRID;

    expect([...laid.unplaced].sort()).toEqual(['device-ap', 'device-sw-b']);
    expect([at.ap.y, at['sw-b'].y]).toEqual([row, row]);
    expect(at.ap.x).toBe(0);
    expect(at['sw-b'].x).toBeGreaterThanOrEqual(at.ap.x + 160);
    expect(at['sw-b'].x % GRID).toBe(0);
    expect(at.ap.height).toBe(50 + MANUAL.unplacedTag);
    expect(at.fw.height).toBe(50);

    // In the order of reading.
    expect(laid.devices.map((item) => item.device.name)).toEqual([
        'fw',
        'sw-a',
        'sw-c',
        'ap',
        'sw-b',
    ]);
});

test('without any device placed, all of them line up from the origin', () => {
    const laid = manualLayout(auto, data, {}, true, title);

    expect(laid.unplaced.size).toBe(5);
    expect(new Set(laid.devices.map((item) => item.y))).toEqual(new Set([0]));
    expect(Math.min(...laid.devices.map((item) => item.x))).toBe(0);
});

test('each port faces the other end of its link, and each link goes in right angles from port to port', () => {
    const laid = manualLayout(
        auto,
        data,
        {
            'device-fw': { x: 160, y: 0 },
            'device-sw-a': { x: 0, y: 200 },
            'device-sw-b': { x: 400, y: 200 },
            'device-sw-c': { x: 800, y: 200 },
            'device-ap': { x: -400, y: 200 },
        },
        true,
        title,
    );
    const at = Object.fromEntries(
        laid.devices.map((item) => [item.device.name, item]),
    );
    const port = (name: string, key: string) =>
        at[name].ports.find((one) => one.key === key);

    // The firewall above: its ports at its bottom, those of the switches
    // at their top; the access point on the left of the first switch.
    expect(port('fw', 'port-fw-p1')?.y).toBe(0 + 50 - 5);
    expect(port('sw-a', 'port-sw-a-1')?.y).toBe(200 - 5);
    expect(port('sw-a', 'port-sw-a-2')?.x).toBe(0 - 5);
    expect(port('ap', 'port-ap-1')?.x).toBe(-400 + 160 - 5);

    // The two ports of the firewall in the order of what they face.
    expect(port('fw', 'port-fw-p1')?.x).toBeLessThan(
        port('fw', 'port-fw-p2')?.x ?? 0,
    );

    for (const line of laid.links) {
        const from = line.points[0];
        const to = line.points.at(-1);
        const source = at[line.link.source.replace('device-', '')].ports.find(
            (one) => one.key === line.link.source_port,
        );

        expect(rightAngles(line.points)).toBe(true);
        expect(from).toEqual({
            x: (source?.x ?? 0) + 5,
            y: (source?.y ?? 0) + 5,
        });
        expect(to).toBeDefined();
    }

    // The name of an aggregated link, centred halfway along it.
    const named = laid.links.find((line) => line.link.label !== null);

    expect(named?.label?.width).toBe(120);
    expect((named?.label?.x ?? 0) + 60).toBeCloseTo(named?.middle.x ?? 0);
});

test('the frames surround the devices they hold, nested, and go when the places are not grouped', () => {
    const positions = {
        'device-fw': { x: 160, y: 0 },
        'device-sw-a': { x: 0, y: 200 },
        'device-sw-b': { x: 400, y: 200 },
        'device-sw-c': { x: 800, y: 200 },
        'device-ap': { x: -400, y: 200 },
    };
    const laid = manualLayout(auto, data, positions, true, title);
    const frame = Object.fromEntries(
        laid.places.map((place) => [place.place.key, place]),
    );
    const inside = (
        outer: { x: number; y: number; width: number; height: number },
        inner: { x: number; y: number; width: number; height: number },
    ): boolean =>
        inner.x >= outer.x &&
        inner.y >= outer.y &&
        inner.x + inner.width <= outer.x + outer.width &&
        inner.y + inner.height <= outer.y + outer.height;

    expect(Object.keys(frame).sort()).toEqual([
        'building-1',
        'floor-1',
        'room-1',
        'room-2',
        'unplaced',
    ]);

    for (const item of laid.devices) {
        expect(inside(frame[item.device.place ?? ''], item)).toBe(true);
    }

    expect(inside(frame['floor-1'], frame['room-1'])).toBe(true);
    expect(inside(frame['floor-1'], frame['room-2'])).toBe(true);
    expect(inside(frame['building-1'], frame['floor-1'])).toBe(true);
    expect(frame['building-1'].depth).toBe(0);
    expect(frame['room-1'].depth).toBe(2);

    // Not grouped: no frame, and not a device moves.
    const flat = manualLayout(auto, data, positions, false, title);

    expect(flat.places).toEqual([]);
    expect(
        flat.devices.map((item) => [item.device.name, item.x, item.y]),
    ).toEqual(laid.devices.map((item) => [item.device.name, item.x, item.y]));

    // The drawing starts at the top left of what is drawn.
    expect(laid.x).toBeLessThanOrEqual(-400);
    expect(laid.y).toBeLessThan(0);
});

test('a panel is placed as a device, its port takes both segments once, and a device cabled by its address is reached on its edge', () => {
    const laidCabling: LaidDiagram = {
        ...auto,
        devices: cabled.devices.map((one, index) => ({
            x: index * 200,
            y: 0,
            width: 120,
            height: one.end_device ? 40 : 50,
            device: one,
            ports: [],
        })),
        panels: [
            {
                x: 0,
                y: 0,
                width: 96,
                height: 40,
                panel,
                ports: [],
            },
        ],
        // The size of the jack, as the automatic layout measured it.
        links: [
            {
                link: cabled.links[1],
                points: [],
                middle: { x: 0, y: 0 },
                label: { x: 0, y: 0, width: 40, height: 18 },
            },
        ],
    };

    const laid = manualLayout(
        laidCabling,
        cabled,
        {
            'device-sw': { x: 0, y: 0 },
            'patch_panel-1': { x: 0, y: 160 },
            'device-pc': { x: 400, y: 200 },
        },
        false,
        title,
    );

    // The panel keeps its place; the access point and the telephone line up
    // below, not placed.
    expect(laid.panels.map((one) => [one.panel.key, one.x, one.y])).toEqual([
        ['patch_panel-1', 0, 160],
    ]);
    expect([...laid.unplaced].sort()).toEqual(['device-ap', 'device-phone']);

    // The port 12 of the panel is placed once, on the side that faces the
    // middle of the switch above and of the workstation on the right: its
    // right side.
    const port12 = laid.panels[0].ports.filter(
        (port) => port.key === 'panel-port-12',
    );

    expect(port12).toHaveLength(1);
    expect(port12[0].x).toBe(96 - 5);

    // The segment to the workstation ends in the middle of the edge that
    // faces the panel, its left one.
    const office = laid.links.find(
        (one) => one.link.key === 'addressed-12-office-1',
    );

    expect(office?.points.at(-1)).toEqual({ x: 400, y: 220 });
    expect(rightAngles(office?.points ?? [])).toBe(true);

    // The jack is the label of the office segment, halfway along it.
    expect(office?.label?.width).toBe(40);
});

test('without the end devices, their connections go, and each device joined to some of them tells how many', () => {
    const { diagram, counts } = withoutEndDevices(cabled);

    expect(diagram.devices.map((one) => one.key)).toEqual([
        'device-sw',
        'device-ap',
    ]);
    // The cabling to the access point stays; the one to the workstation
    // goes with the port 12 of the panel, and the link to the telephone
    // with the port of the access point.
    expect(diagram.links.map((one) => one.key)).toEqual([
        'cabling-13-rack',
        'cabling-13-office',
    ]);
    expect(diagram.panels[0].ports.map((port) => port.name)).toEqual(['13']);
    expect(diagram.devices[0].ports.map((port) => port.name)).toEqual(['2']);
    expect(diagram.devices[1].ports.map((port) => port.name)).toEqual(['eth0']);
    expect(counts).toEqual({ 'device-sw': 1, 'device-ap': 1 });

    // A panel that only served end devices goes as well.
    const alone = withoutEndDevices({
        ...cabled,
        links: cabled.links.slice(0, 2),
    });

    expect(alone.diagram.panels).toEqual([]);
    expect(alone.counts).toEqual({ 'device-sw': 1 });

    // Without end devices, nothing changes.
    expect(withoutEndDevices(data).diagram).toBe(data);
});

test('a cabling that tells what the direct line of its link tells is listed once', () => {
    const contradiction = {
        kind: 'link_contradicted_by_cabling',
        reason: 'Le câblage de sw 1 mène à pc ; la liaison, à ap',
    };
    const lines = [
        link('sw', '1', 'ap', 'eth0'),
        segment(
            'cabling-12',
            'rack',
            ['device-sw', 'port-sw-1'],
            ['patch_panel-1', 'panel-port-12'],
        ),
    ];

    lines[0].deviations = [contradiction];
    lines[1].deviations = [
        contradiction,
        { kind: 'cabling_without_link', reason: 'Autre' },
    ];

    expect(
        listedDeviations(lines).map((item) => [
            item.link.key,
            item.deviations.map((one) => one.kind),
        ]),
    ).toEqual([
        ['link-sw-ap', ['link_contradicted_by_cabling']],
        ['cabling-12-rack', ['cabling_without_link']],
    ]);
});

test('a deviation of a trunk that two links go through, or of a loop through two panels, is listed once', () => {
    const connector = { kind: 'trunk_connector', reason: 'R-01 en cuivre' };
    const loop = { kind: 'cabling_loop', reason: 'Boucle' };
    const [, , , first] = through(['device-ap', 'port-ap-eth0']);
    const second = { ...first, key: 'link-10-trunk', connection: 'link-10' };

    first.deviations = [connector];
    second.deviations = [connector, { ...connector, reason: 'Autre' }];

    expect(
        listedDeviations([first, second]).map((item) => [
            item.link.key,
            item.deviations.map((one) => one.reason),
        ]),
    ).toEqual([
        ['link-9-trunk', ['R-01 en cuivre']],
        ['link-10-trunk', ['Autre']],
    ]);

    const panels = [1, 2, 3].map((id) => ({
        ...panelNamed(id, 'room-1', ['1']),
        ...(id === 3 ? {} : { deviations: [loop] }),
    }));

    expect(
        listedOnPanels(panels).map((item) => [
            item.panel.name,
            item.deviations,
        ]),
    ).toEqual([['PB-1', [loop]]]);
});

test('a line tells what it is by its sides, its thickness, its dashes and its label', () => {
    const [office, cord, rack, riser] = through(['device-ap', 'port-ap-eth0']);

    expect([office, cord, rack, riser].map(lineLabel)).toEqual([
        { text: 'B.12', font: 'jack' },
        null,
        null,
        { text: 'R-01', font: 'jack' },
    ]);

    // Two sides for a trunk alone, thicker for a fibre.
    expect(lineWidths(rack)).toEqual({ whole: 1.5, between: 0 });
    expect(lineWidths({ ...rack, fibre: true }).whole).toBe(3.5);
    expect(lineWidths(riser).between).toBeGreaterThan(0);
    expect(lineWidths(riser).whole).toBeGreaterThan(
        lineWidths({ ...riser, fibre: false }).whole,
    );

    // Every one of them has its own dashes, planned or not.
    const dashes = [rack, cord]
        .flatMap((line) => [line, { ...line, planned: true }])
        .map(lineDashes);

    expect(dashes[0]).toBeUndefined();
    expect(new Set(dashes).size).toBe(4);
    expect(lineDashes({ ...riser, planned: true })).toBe(dashes[1]);
});

test('hidden, an end device at the end of a long cabling takes the whole of it away', () => {
    // Plugged into the jack at the other end, by its address.
    const hidden = withoutEndDevices(long(['device-pc', null]));

    expect(hidden.diagram.links).toEqual([]);
    expect(hidden.diagram.panels).toEqual([]);
    expect(hidden.counts).toEqual({ 'device-sw': 1 });

    // An access point there: everything stays, every panel with its ports.
    const kept = withoutEndDevices(long(['device-ap', 'port-ap-eth0']));

    expect(kept.diagram.links).toHaveLength(4);
    expect(
        kept.diagram.panels.map((one) => one.ports.map((port) => port.name)),
    ).toEqual([['1'], ['1', '2']]);
    expect(kept.counts).toEqual({});
});

test('a cord between two ports of one panel goes around it, never across', () => {
    const box = { x: 0, y: 0, width: 100, height: 40 };
    const points = {
        top: { x: 30, y: 0 },
        bottom: { x: 60, y: 40 },
        left: { x: 0, y: 20 },
        right: { x: 100, y: 20 },
    };
    const sides = ['top', 'bottom', 'left', 'right'] as const;

    for (const from of sides) {
        for (const to of sides) {
            const end =
                from === to
                    ? {
                          x:
                              points[to].x +
                              (from === 'top' || from === 'bottom' ? 20 : 0),
                          y:
                              points[to].y +
                              (from === 'top' || from === 'bottom' ? 0 : 10),
                      }
                    : points[to];
            const line = routeAround(box, points[from], from, end, to);

            expect(rightAngles(line), `${from} to ${to}`).toBe(true);
            expect(line[0]).toEqual(points[from]);
            expect(line.at(-1)).toEqual(end);

            // No segment has its middle inside the panel.
            for (const [index, point] of line.slice(1).entries()) {
                const x = (point.x + line[index].x) / 2;
                const y = (point.y + line[index].y) / 2;

                expect(
                    x > 0 && x < 100 && y > 0 && y < 40,
                    `${from} to ${to}, at ${x},${y}`,
                ).toBe(false);
            }
        }
    }
});

test('placed by hand, a port of a panel faces the trunk at its back, not the port of the same panel its cord leads to', () => {
    const laid = manualLayout(
        { ...auto, devices: [], panels: [], links: [] },
        long(['device-ap', 'port-ap-eth0']),
        {
            'device-sw': { x: 0, y: 0 },
            'patch_panel-1': { x: 0, y: 160 },
            'patch_panel-2': { x: 0, y: 400 },
            'device-ap': { x: 0, y: 640 },
        },
        false,
        title,
    );
    const port = (key: string) =>
        laid.panels.flatMap((one) => one.ports).find((one) => one.key === key)
            ?.y;

    // The trunk comes from above, the jack leads below.
    expect(port('panel-port-2-1')).toBe(400 - 5);
    expect(port('panel-port-2-2')).toBe(440 - 5);

    for (const line of laid.links) {
        expect(rightAngles(line.points), line.link.key).toBe(true);
    }

    expect(laid.links).toHaveLength(4);
});

test('a bend too many of the automatic layout is left out, and a warning does not cover the label of its line', () => {
    const at = (text: string) =>
        text.split(' ').map((point) => {
            const [x, y] = point.split(',').map(Number);

            return { x, y };
        });

    // As ELK gives them, around the panel at the start of a line, then at
    // its end.
    expect(
        rightAngled(at('178,947 178,912 252,912 178,1017 252,1017 252,1042')),
    ).toEqual(at('178,947 178,912 252,912 252,1017 252,1042'));
    expect(
        rightAngled(at('386,362 386,635 347,635 386,720 347,720 347,660')),
    ).toEqual(at('386,362 386,635 386,720 347,720 347,660'));

    // Nothing to leave out: a bend is added; a line already right stays.
    expect(rightAngles(rightAngled(at('0,0 10,10')))).toBe(true);

    const straight = at('0,0 0,100');

    expect(rightAngled(straight)).toBe(straight);

    // Halfway, unless the label is there.
    const label = { x: 4, y: 41, width: 40, height: 18 };
    const point = warningPoint(straight, label);

    expect(warningPoint(straight, null)).toEqual(halfway(straight));
    expect(point.x).toBe(0);
    expect(point.y).toBeLessThan(41 - 11);
    expect(warningPoint(straight, { ...label, x: 40 })).toEqual({
        x: 0,
        y: 50,
    });
    // A line its label covers whole keeps its warning halfway.
    expect(warningPoint(at('0,45 0,55'), label)).toEqual({ x: 0, y: 50 });
});
