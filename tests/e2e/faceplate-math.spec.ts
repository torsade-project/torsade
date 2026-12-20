// torsade/tests/e2e/faceplate-math.spec.ts
import fs from 'node:fs';
import path from 'node:path';
// No page is opened here: the plain test, without the fixtures that watch a
// browser.
import { expect, test } from '@playwright/test';
import { faceplateBlocks, faceplatePlaces, portMark } from '@/lib/faceplate';
import type {
    FaceplateNumbering,
    FaceplatePlace,
    FaceplateRows,
} from '@/lib/faceplate';
import { projectRoot } from './support/environment';

// The window that arranges a faceplate works its blocks out in the browser.
// The functions that do it are checked against the table of cases the
// server is checked against: the two sides cannot drift apart.

type Table = {
    marks: [string, string][];
    // Ports, rows, numbering, then what is written row by row.
    places: [number, number, FaceplateNumbering, string[]][];
    faceplates: {
        name: string;
        // A prefix, the first and the last numbers, a connector; without
        // numbers, the name of one port.
        ports: [string, number | null, number | null, string][];
        settings: Record<string, [number, FaceplateNumbering]>;
        // First and last ports, number of ports, connector, rows,
        // numbering, columns, set by hand, cut by hand, row by row.
        blocks: [
            string,
            string,
            number,
            string,
            number,
            FaceplateNumbering,
            number,
            boolean,
            boolean,
            string[],
        ][];
    }[];
};

const table = JSON.parse(
    fs.readFileSync(
        path.join(projectRoot, 'tests', 'fixtures', 'faceplate-cases.json'),
        'utf8',
    ),
) as Table;

// What is written row by row, "1 3 5" above "2 4".
const drawn = (
    places: FaceplatePlace[],
    marks: string[],
    rowCount: number,
): string[] => {
    const rows: string[][] = Array.from({ length: rowCount }, () => []);

    places.forEach(({ row, column }, index) => {
        expect(
            rows[row - 1][column - 1],
            'two ports in one place',
        ).toBeUndefined();
        rows[row - 1][column - 1] = marks[index];
    });

    return rows.map((row) => {
        expect(Object.keys(row), 'a hole in a row').toHaveLength(row.length);

        return row.join(' ');
    });
};

test('the table has cases of every sort', () => {
    expect(table.marks.length).toBeGreaterThanOrEqual(15);
    expect(table.places.length).toBeGreaterThanOrEqual(10);
    expect(table.faceplates.length).toBeGreaterThanOrEqual(15);
});

test('a port is marked by the number its name ends with', () => {
    for (const [name, mark] of table.marks) {
        expect(portMark(name), name).toBe(mark);
    }
});

test('the place of each port of a block', () => {
    for (const [count, rowCount, numbering, rows] of table.places) {
        const marks = Array.from({ length: count }, (_, index) =>
            String(index + 1),
        );

        expect(
            drawn(faceplatePlaces(count, rowCount, numbering), marks, rowCount),
            `${count} ports in ${rowCount} rows by ${numbering}`,
        ).toEqual(rows);
    }
});

test('the blocks of a member', () => {
    for (const one of table.faceplates) {
        const names = new Map<number, string>();
        const ids = new Map<string, number>();
        const ports: { id: number; connector: string }[] = [];

        for (const [prefix, first, last, connector] of one.ports) {
            const series =
                first === null || last === null
                    ? [prefix]
                    : Array.from(
                          { length: last - first + 1 },
                          (_, index) => `${prefix}${first + index}`,
                      );

            for (const name of series) {
                // The identifiers do not follow the order of the ports.
                const id = 1000 - ports.length;

                names.set(id, name);
                ids.set(name, id);
                ports.push({ id, connector });
            }
        }

        const settings = new Map<number, FaceplateRows>(
            Object.entries(one.settings).map(
                ([name, [row_count, numbering]]) => [
                    ids.get(name) ?? 0,
                    { row_count, numbering },
                ],
            ),
        );
        const nameOf = (id: number | undefined): string =>
            names.get(id ?? 0) ?? '';

        expect(
            faceplateBlocks(ports, settings).map((block) => [
                nameOf(block.ports[0]),
                nameOf(block.ports.at(-1)),
                block.ports.length,
                block.connector,
                block.row_count,
                block.numbering,
                block.columns,
                block.arranged,
                block.cut,
                drawn(
                    faceplatePlaces(
                        block.ports.length,
                        block.row_count,
                        block.numbering,
                    ),
                    block.ports.map((id) => portMark(nameOf(id))),
                    block.row_count,
                ),
            ]),
            one.name,
        ).toEqual(one.blocks);
    }
});
