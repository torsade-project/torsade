// torsade/resources/js/lib/faceplate.ts
//
// How the ports of a member are laid out on its faceplate: in blocks, each
// of one or two rows. The server works it out for the page; the window that
// arranges a faceplate works it out here, to show each choice at once. Both
// are checked against the same table of cases.

export type FaceplateNumbering = 'columns' | 'rows';

export type FaceplateRows = {
    row_count: number;
    numbering: FaceplateNumbering;
};

// What the layout reads of a port, in the order of its member.
export type LaidOutPort = { id: number; connector: string };

export type LaidOutBlock = FaceplateRows & {
    // The identifiers of its ports, in their order: one at least.
    ports: number[];
    connector: string;
    columns: number;
    // A setting starts the block.
    arranged: boolean;
    // Nothing but that setting parts it from the block before.
    cut: boolean;
};

export type FaceplatePlace = { row: number; column: number };

// How many ports a block can have and still be worked out as one row.
const ONE_ROW = 12;

// How many characters of a name without a number are written by a port, and
// how many are kept of a longer one.
const MARK_LENGTH = 5;
const MARK_KEPT = 4;

/**
 * The rows of a block, and their numbering, when nothing sets them.
 */
export const deducedRows = (count: number): FaceplateRows => ({
    row_count: count > ONE_ROW ? 2 : 1,
    numbering: 'columns',
});

/**
 * The blocks of a member. A block starts at the first port, at each port
 * whose connector is not the one of the port before it, and at each port
 * that has a setting.
 */
export const faceplateBlocks = (
    ports: LaidOutPort[],
    settings: ReadonlyMap<number, FaceplateRows>,
): LaidOutBlock[] => {
    const runs: { ports: number[]; connector: string; cut: boolean }[] = [];
    let before: string | null = null;

    for (const port of ports) {
        const natural = before !== port.connector;

        if (natural || settings.has(port.id)) {
            runs.push({ ports: [], connector: port.connector, cut: !natural });
        }

        runs[runs.length - 1].ports.push(port.id);
        before = port.connector;
    }

    return runs.map((run) => {
        const setting = settings.get(run.ports[0]);
        const rows = setting ?? deducedRows(run.ports.length);

        return {
            ...run,
            row_count: rows.row_count,
            numbering: rows.numbering,
            columns: Math.ceil(run.ports.length / rows.row_count),
            arranged: setting !== undefined,
        };
    });
};

/**
 * Whether a block needs no setting: it starts where the ports part, and its
 * rows are the ones worked out. The server keeps a setting for the others
 * alone.
 */
export const isDeduced = (block: LaidOutBlock): boolean => {
    const { row_count, numbering } = deducedRows(block.ports.length);

    return (
        !block.cut &&
        block.row_count === row_count &&
        block.numbering === numbering
    );
};

/**
 * Where each port of a block goes, in the order of the block: the row 1 is
 * the one above, and the columns start at 1. With an odd number of ports,
 * the end of the row below stays empty.
 */
export const faceplatePlaces = (
    count: number,
    rowCount: number,
    numbering: FaceplateNumbering,
): FaceplatePlace[] => {
    const half = Math.ceil(count / 2);

    return Array.from({ length: count }, (_, index) => {
        if (rowCount === 1) {
            return { row: 1, column: index + 1 };
        }

        return numbering === 'columns'
            ? { row: (index % 2) + 1, column: Math.floor(index / 2) + 1 }
            : { row: index < half ? 1 : 2, column: (index % half) + 1 };
    });
};

/**
 * What is written by a port, as on the box: the number its name ends with,
 * "17" for "Gi1/0/17". A name that ends with no number is written as it is
 * when it is short, "MGMT", and shortened otherwise.
 */
export const portMark = (name: string): string => {
    const number = /[0-9]+$/.exec(name);

    if (number !== null) {
        return number[0];
    }

    // By characters, as the server counts them, not by halves of them.
    const characters = Array.from(name);

    return characters.length <= MARK_LENGTH
        ? name
        : `${characters.slice(0, MARK_KEPT).join('')}…`;
};

// The outline a connector is drawn with: a copper jack, a small or a large
// cage, or a plain cell for anything else.
export type PortShape = 'rj45' | 'sfp' | 'qsfp' | 'other';

export const portShape = (connector: string): PortShape => {
    switch (connector) {
        case 'rj45':
            return 'rj45';
        case 'sfp':
        case 'sfp_plus':
        case 'sfp28':
            return 'sfp';
        case 'qsfp_plus':
        case 'qsfp28':
            return 'qsfp';
        default:
            return 'other';
    }
};
