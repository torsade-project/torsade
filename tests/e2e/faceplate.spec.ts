// torsade/tests/e2e/faceplate.spec.ts
import type { Locator, Page } from '@playwright/test';
import { expect, test } from './support/fixtures';

// The faceplate of a device, on the demonstration network: the ports where
// they are on the box, what uses each of them, the selection it shares with
// the table, the keyboard, and what a reader does with it.
//
// "sw-etage-1" has 24 copper ports and 4 cages, with ports of every state;
// "sw-serveurs" is a stack of two members. Each scenario leaves them as it
// found them.

const openDevice = async (page: Page, name: string): Promise<void> => {
    await page.goto('/devices');
    await page.getByRole('link', { name, exact: true }).click();
    await expect(
        page.getByRole('heading', { name, exact: true }),
    ).toBeVisible();
    await expect(page.locator('[data-test="faceplates"]')).toBeVisible();
};

const faceplate = (page: Page, member = 1): Locator =>
    page.locator(`[data-test="faceplate"][data-member="${member}"]`);

// A port on its faceplate, then its line of the table.
const cell = (page: Page, name: string): Locator =>
    page.locator(`[data-test="faceplate-port"][data-port="${name}"]`);

const line = (page: Page, name: string): Locator =>
    page.locator(`[data-test="port-row"][data-port="${name}"]`);

const box = (page: Page, name: string): Locator =>
    line(page, name).getByRole('checkbox');

const tooltip = (page: Page): Locator =>
    page.locator('[data-test="faceplate-tooltip"]');

// Where a port is on the screen.
const boundsOf = async (
    target: Locator,
): Promise<{ x: number; y: number; width: number; height: number }> => {
    const bounds = await target.boundingBox();

    if (bounds === null) {
        throw new Error('Not on the screen.');
    }

    return bounds;
};

test('a switch of 24 ports and 4 cages is drawn as it is on the box', async ({
    page,
    logIn,
}) => {
    await logIn('editor');
    await openDevice(page, 'sw-etage-1');

    const member = faceplate(page);
    const blocks = member.locator('[data-test="faceplate-block"]');

    await expect(page.locator('[data-test="faceplate"]')).toHaveCount(1);
    await expect(
        member.getByRole('heading', { name: 'Membre 1 — principal' }),
    ).toBeVisible();
    await expect(member.locator('[data-test="faceplate-aside"]')).toHaveText(
        'Switch 24 ports PoE+ et 4 SFP+',
    );
    await expect(member.locator('[data-test="faceplate-port"]')).toHaveCount(
        28,
    );
    await expect(blocks).toHaveCount(2);
    await expect(blocks.nth(0)).toHaveAttribute('data-rows', '2');
    await expect(blocks.nth(0)).toHaveAttribute('data-numbering', 'columns');
    await expect(blocks.nth(1)).toHaveAttribute('data-rows', '1');

    // The place of the first ports, of the last one and of the cages.
    for (const [name, row, column] of [
        ['1/0/1', '1', '1'],
        ['1/0/2', '2', '1'],
        ['1/0/3', '1', '2'],
        ['1/0/24', '2', '12'],
        ['1/1/1', '1', '1'],
        ['1/1/4', '1', '4'],
    ]) {
        await expect(cell(page, name)).toHaveAttribute('data-row', row);
        await expect(cell(page, name)).toHaveAttribute('data-column', column);
    }

    // And on the screen: 2 under 1, 3 beside it, the cages on the right.
    const shape = (
        name: string,
    ): Promise<Awaited<ReturnType<typeof boundsOf>>> =>
        boundsOf(cell(page, name).locator('.faceplate-cell'));
    const [first, second, third, last, cage] = [
        await shape('1/0/1'),
        await shape('1/0/2'),
        await shape('1/0/3'),
        await shape('1/0/24'),
        await shape('1/1/1'),
    ];

    expect([first.width, first.height]).toEqual([34, 26]);
    expect([cage.width, cage.height]).toEqual([44, 20]);
    expect(second.x).toBeCloseTo(first.x, 1);
    expect(second.y - first.y - first.height).toBeCloseTo(4, 1);
    expect(third.y).toBeCloseTo(first.y, 1);
    expect(third.x - first.x - first.width).toBeCloseTo(4, 1);
    expect(cage.x - last.x - last.width).toBeCloseTo(16, 1);
    expect(cage.y).toBeCloseTo(first.y, 1);

    // The marks are above the first row and below the second one.
    const mark = (name: string): Locator =>
        cell(page, name).locator('.faceplate-mark');

    await expect(mark('1/0/1')).toHaveText('1');
    await expect(mark('1/0/24')).toHaveText('24');
    expect((await boundsOf(mark('1/0/1'))).y).toBeLessThan(first.y);
    expect((await boundsOf(mark('1/0/2'))).y).toBeGreaterThan(second.y);

    // The faceplate comes before the actions on the selection and the table.
    expect((await boundsOf(member)).y).toBeLessThan(
        (await boundsOf(page.locator('[data-test="port-actions"]'))).y,
    );
});

test('each port tells what uses it, what it carries and its deviations', async ({
    page,
    logIn,
}) => {
    await logIn('reader');
    await openDevice(page, 'sw-etage-1');

    // A patched port in the VLAN 10, a planned link, a free cage, and a port
    // that is shut down.
    for (const [name, connection, enabled, content] of [
        ['1/0/1', 'occupied', 'true', '10'],
        ['1/1/1', 'occupied', 'true', 'T'],
        ['1/1/2', 'planned', 'true', 'T'],
        ['1/1/3', 'free', 'true', ''],
        ['1/0/23', 'free', 'false', ''],
    ]) {
        await expect(cell(page, name)).toHaveAttribute(
            'data-connection',
            connection,
        );
        await expect(cell(page, name)).toHaveAttribute('data-enabled', enabled);
        await expect(cell(page, name).locator('.faceplate-cell')).toHaveText(
            content,
        );
    }

    // The warning is on the ports whose line of the table has a deviation,
    // and on no other.
    const deviating = (root: Locator): Promise<string[]> =>
        root.evaluateAll((elements) =>
            elements
                .map((element) => element.getAttribute('data-port') ?? '')
                .sort((one, other) => one.localeCompare(other)),
        );
    const told = await deviating(
        page
            .locator('[data-test="port-row"]')
            .filter({ has: page.locator('[data-test="deviations"]') }),
    );
    const drawn = await deviating(
        page
            .locator('[data-test="faceplate-port"]')
            .filter({ has: page.locator('[data-test="faceplate-deviation"]') }),
    );

    expect(told.length).toBeGreaterThan(0);
    expect(drawn).toEqual(told);

    // The legend explains each shape once.
    await expect(page.locator('[data-test="faceplate-legend"] li')).toHaveText([
        'Libre',
        'Occupé (cordon ou liaison)',
        'Liaison prévue',
        'Désactivé',
        'Écart',
        'RJ45',
        'Cage SFP',
        'Cage QSFP',
    ]);
});

test('a stack has one faceplate per member, and an aggregate a brace on each', async ({
    page,
    logIn,
}) => {
    await logIn('reader');
    await openDevice(page, 'sw-serveurs');

    const members = page.locator('[data-test="faceplate"]');

    await expect(members).toHaveCount(2);
    await expect(page.locator('[data-test="faceplate-legend"]')).toHaveCount(1);
    await expect(members.nth(0)).toContainText('Membre 1 — principal');
    await expect(members.nth(1)).toContainText('Membre 2 — secondaire');
    expect((await boundsOf(members.nth(1))).y).toBeGreaterThan(
        (await boundsOf(members.nth(0))).y,
    );

    for (const position of [1, 2]) {
        const uplink = faceplate(page, position)
            .locator('[data-test="faceplate-block"]')
            .nth(1);
        const brace = uplink.locator('[data-test="faceplate-brace"]');

        await expect(brace).toHaveText('Po1');
        await expect(brace).toHaveAttribute('data-from', '1');
        await expect(brace).toHaveAttribute('data-to', '1');

        // Under the very column of its port.
        const under = await boundsOf(brace);
        const port = await boundsOf(cell(page, `${position}/1/1`));

        expect(under.x).toBeCloseTo(port.x, 1);
        expect(under.width).toBeCloseTo(port.width, 1);
        expect(under.y).toBeGreaterThan(port.y);
    }

    // A port of an aggregate shows what the aggregate carries.
    await cell(page, '2/1/1').hover();
    await expect(tooltip(page)).toContainText('via Po1 : Trunk, natif 99');
});

test('a port ticked on the faceplate is ticked in the table, and the actions apply to it', async ({
    page,
    logIn,
}) => {
    await logIn('editor');
    await openDevice(page, 'sw-etage-1');

    const count = page.locator('[data-test="selected-ports"]');
    const ring = (name: string): Locator =>
        cell(page, name).locator('.faceplate-cell[data-selected="true"]');

    await expect(cell(page, '1/0/13')).toHaveAttribute(
        'aria-selected',
        'false',
    );
    await cell(page, '1/0/13').click();
    await cell(page, '1/0/15').click();

    await expect(count).toHaveText('2 ports sélectionnés');
    await expect(cell(page, '1/0/13')).toHaveAttribute('aria-selected', 'true');
    await expect(ring('1/0/13')).toBeVisible();
    await expect(box(page, '1/0/13')).toBeChecked();
    await expect(box(page, '1/0/15')).toBeChecked();
    await expect(box(page, '1/0/14')).not.toBeChecked();

    // The other way round; the Shift key of the table goes on from the port
    // ticked last, wherever it was.
    await box(page, '1/0/17').click({ modifiers: ['Shift'] });
    await expect(count).toHaveText('4 ports sélectionnés');
    await expect(ring('1/0/16')).toBeVisible();
    await expect(ring('1/0/14')).toHaveCount(0);

    // On the faceplate, the Shift key ticks one port like any other click.
    await cell(page, '1/0/22').click({ modifiers: ['Shift'] });
    await expect(count).toHaveText('5 ports sélectionnés');
    await cell(page, '1/0/22').click();
    await cell(page, '1/0/16').click();
    await cell(page, '1/0/17').click();
    await expect(count).toHaveText('2 ports sélectionnés');

    // The whole member, from the table.
    const whole = page.locator('[data-test="select-member-1"]');

    await whole.click();
    await expect(
        page.locator('.faceplate-cell[data-selected="true"]'),
    ).toHaveCount(28);
    await whole.click();
    await expect(
        page.locator('.faceplate-cell[data-selected="true"]'),
    ).toHaveCount(0);

    // An action on ports ticked from the faceplate alone, then undone.
    await cell(page, '1/0/13').click();
    await cell(page, '1/0/15').click();
    await page.locator('[data-test="disable-ports"]').click();

    for (const name of ['1/0/13', '1/0/15']) {
        await expect(cell(page, name)).toHaveAttribute('data-enabled', 'false');
        await expect(line(page, name)).toContainText('Désactivé');
    }

    await expect(cell(page, '1/0/14')).toHaveAttribute('data-enabled', 'true');
    // Still ticked, as in the table.
    await expect(count).toHaveText('2 ports sélectionnés');

    await page.locator('[data-test="enable-ports"]').click();
    await expect(cell(page, '1/0/13')).toHaveAttribute('data-enabled', 'true');
    await expect(cell(page, '1/0/15')).toHaveAttribute('data-enabled', 'true');
});

test('the faceplate is a grid with one stop, gone through with the arrows', async ({
    page,
    logIn,
}) => {
    await logIn('editor');
    await openDevice(page, 'sw-etage-1');

    const grid = page.getByRole('grid', { name: 'Membre 1 — principal' });
    const summary = page.locator('[data-test="faceplate-summary"]');

    // What assistive technologies are told of the grid and of a port.
    await expect(grid).toHaveAttribute('aria-multiselectable', 'true');
    await expect(summary).toHaveText(
        /^Membre 1 : 28 ports, \d+ occupés, 2 désactivés, \d+ écarts?$/,
    );
    await expect(grid).toHaveAttribute(
        'aria-describedby',
        (await summary.getAttribute('id')) ?? '',
    );
    await expect(grid.getByRole('rowgroup')).toHaveCount(2);
    await expect(
        grid.getByRole('rowgroup', { name: '1/0/1 à 1/0/24' }).getByRole('row'),
    ).toHaveCount(2);
    await expect(
        grid.getByRole('gridcell', {
            name: '1/0/1, RJ45, Occupé, Accès 10, voix 30',
            exact: true,
        }),
    ).toHaveCount(1);
    await expect(cell(page, '1/0/23')).toHaveAccessibleName(
        '1/0/23, RJ45, Libre, Désactivé',
    );
    await expect(cell(page, '1/0/20')).toHaveAccessibleName(/, 1 écart$/);

    // One port alone can be reached with the tabulation.
    await expect(grid.locator('[tabindex="0"]')).toHaveCount(1);
    await page.locator('[data-test="add-ports"]').focus();

    for (let tab = 0; tab < 4; tab++) {
        await page.keyboard.press('Tab');

        if (
            await cell(page, '1/0/1').evaluate(
                (e) => e === document.activeElement,
            )
        ) {
            break;
        }
    }

    await expect(cell(page, '1/0/1')).toBeFocused();

    // Left and right, in the order of the member, from block to block; up
    // and down, from one row to the other; the first and the last port.
    for (const [key, name] of [
        ['ArrowLeft', '1/0/1'],
        ['ArrowRight', '1/0/2'],
        ['ArrowRight', '1/0/3'],
        ['ArrowDown', '1/0/4'],
        ['ArrowDown', '1/0/4'],
        ['ArrowUp', '1/0/3'],
        ['ArrowLeft', '1/0/2'],
        ['End', '1/1/4'],
        ['ArrowRight', '1/1/4'],
        ['ArrowDown', '1/1/4'],
        ['ArrowLeft', '1/1/3'],
        ['ArrowLeft', '1/1/2'],
        ['ArrowLeft', '1/1/1'],
        ['ArrowLeft', '1/0/24'],
        ['ArrowRight', '1/1/1'],
        ['Home', '1/0/1'],
    ]) {
        await page.keyboard.press(key);
        await expect(cell(page, name), `${key} to ${name}`).toBeFocused();
        await expect(grid.locator('[tabindex="0"]')).toHaveCount(1);
    }

    // Space ticks the port, and unticks it.
    await page.keyboard.press('ArrowRight');
    await page.keyboard.press('Space');
    await expect(cell(page, '1/0/2')).toHaveAttribute('aria-selected', 'true');
    await expect(box(page, '1/0/2')).toBeChecked();
    await expect(cell(page, '1/0/2')).toBeFocused();
    await page.keyboard.press('Space');
    await expect(box(page, '1/0/2')).not.toBeChecked();

    // Out of the grid with one stroke, and back to the port left.
    await page.keyboard.press('Tab');
    await expect(grid.locator(':focus')).toHaveCount(0);
    await page.keyboard.press('Shift+Tab');
    await expect(cell(page, '1/0/2')).toBeFocused();

    // Enter leads to its line, and ticks nothing.
    await page.keyboard.press('Enter');
    await expect(line(page, '1/0/2')).toBeFocused();
    await expect(line(page, '1/0/2')).toBeInViewport();
    await expect(line(page, '1/0/2')).toHaveClass(/bg-accent/);
    await expect(page.locator('[data-test="selected-ports"]')).toHaveText(
        'Aucun port sélectionné',
    );
});

test('the tooltip of a port opens with the pointer and the focus, and closes with Escape', async ({
    page,
    logIn,
}) => {
    await logIn('editor');
    await openDevice(page, 'sw-etage-1');

    // Towards the meeting room: the link, the path of its cabling.
    await cell(page, '1/0/18').hover();
    await expect(tooltip(page).locator('p')).toHaveText([
        '1/0/18',
        'RJ45 · 1 Gbit/s',
        /^PoE 802\.3at/,
        /^Accès 10|^Trunk/,
        'Relié à sw-salle-reunion 8',
        'par PB-B 15 › B.15',
        'sw-salle-reunion',
    ]);
    await expect(cell(page, '1/0/18')).toHaveAttribute(
        'aria-describedby',
        (await tooltip(page).getAttribute('id')) ?? '',
    );

    // Closed while the pointer stays, then open on the next port.
    await page.keyboard.press('Escape');
    await expect(tooltip(page)).toHaveCount(0);

    const { x, y } = await boundsOf(cell(page, '1/0/18'));

    await page.mouse.move(x + 6, y + 8);
    await expect(tooltip(page)).toHaveCount(0);
    await cell(page, '1/1/2').hover();
    await expect(tooltip(page)).toContainText(
        'Relié à sw-coeur-02 1/1/2, liaison prévue',
    );

    // The reasons of a deviation, and a port that is shut down.
    await cell(page, '1/0/20').hover();
    await expect(tooltip(page)).toContainText('Écart : ');
    await cell(page, '1/0/23').hover();
    await expect(tooltip(page)).toContainText('Désactivé');

    // Away from the ports, it goes, even after a click on one of them.
    await cell(page, '1/0/23').click();
    await page.mouse.move(0, 0);
    await expect(tooltip(page)).toHaveCount(0);
    await cell(page, '1/0/23').click();
    await page.mouse.move(0, 0);

    // From the keyboard, it follows the focus.
    await page.keyboard.press('Home');
    await expect(tooltip(page)).toContainText('1/0/1');
    await page.keyboard.press('ArrowRight');
    await expect(tooltip(page)).toContainText('1/0/2');
    await page.keyboard.press('Escape');
    await expect(tooltip(page)).toHaveCount(0);
    await expect(cell(page, '1/0/2')).toBeFocused();
});

test('the tooltip tells the port of the last gesture, of the pointer or of the keyboard', async ({
    page,
    logIn,
}) => {
    // Narrow enough for the faceplate to be scrolled under the pointer.
    await page.setViewportSize({ width: 800, height: 900 });
    await logIn('editor');
    await openDevice(page, 'sw-etage-1');

    // The mouse stays where it clicked while the arrows go on.
    await cell(page, '1/0/5').click();
    await expect(tooltip(page).locator('p').first()).toHaveText('1/0/5');

    for (const [key, name] of [
        ['ArrowRight', '1/0/6'],
        ['End', '1/1/4'],
        ['Home', '1/0/1'],
        ['ArrowDown', '1/0/2'],
    ]) {
        await page.keyboard.press(key);
        await expect(cell(page, name)).toBeFocused();
        await expect(tooltip(page).locator('p').first()).toHaveText(name);
        await expect(cell(page, name)).toHaveAttribute('aria-describedby', /./);
        await expect(cell(page, '1/0/5')).not.toHaveAttribute(
            'aria-describedby',
            /./,
        );
    }

    // The mouse moves: it tells its port again, and the focus stays.
    await cell(page, '1/0/7').hover();
    await expect(tooltip(page).locator('p').first()).toHaveText('1/0/7');
    await expect(cell(page, '1/0/2')).toBeFocused();
});

test('a reader is led to the line of a port, and ticks nothing', async ({
    page,
    logIn,
}) => {
    await logIn('reader');
    await openDevice(page, 'sw-etage-1');

    const grid = page.getByRole('grid');

    await expect(grid).not.toHaveAttribute('aria-multiselectable', /.*/);
    await expect(cell(page, '1/0/24')).not.toHaveAttribute(
        'aria-selected',
        /.*/,
    );

    await cell(page, '1/0/24').click();
    await expect(line(page, '1/0/24')).toBeInViewport();
    await expect(line(page, '1/0/24')).toBeFocused();
    await expect(line(page, '1/0/24')).toHaveClass(/bg-accent/);
    await expect(
        page.locator('.faceplate-cell[data-selected="true"]'),
    ).toHaveCount(0);

    // With the keyboard, Enter and Space do the same; one line is marked at
    // a time.
    for (const [key, name] of [
        ['Enter', '1/0/3'],
        ['Space', '1/1/4'],
    ]) {
        await cell(page, name).focus();
        await page.keyboard.press(key);
        await expect(line(page, name)).toBeFocused();
        await expect(line(page, name)).toBeInViewport();
        await expect(
            page.locator('[data-test="port-row"].bg-accent'),
        ).toHaveCount(1);
    }
});

test.describe('on a touch screen', () => {
    test.use({ hasTouch: true, viewport: { width: 360, height: 844 } });

    test('at 360 pixels, the box scrolls in its frame and the page never does', async ({
        page,
        logIn,
    }) => {
        await logIn('editor');
        await openDevice(page, 'sw-coeur-01');

        const frame = page.locator('[data-test="faceplate-frame"]');
        const pageScrolls = (): Promise<boolean> =>
            page.evaluate(
                () =>
                    document.documentElement.scrollWidth >
                    document.documentElement.clientWidth,
            );

        expect(
            await frame.evaluate(
                (element) => element.scrollWidth > element.clientWidth,
            ),
        ).toBe(true);
        expect(await pageScrolls()).toBe(false);

        // The port reached is brought into the frame, its tooltip with it.
        await cell(page, '1/0/1').focus();
        await page.keyboard.press('End');
        await expect(cell(page, '1/1/4')).toBeInViewport({ ratio: 1 });
        await expect(tooltip(page)).toBeInViewport({ ratio: 1 });
        expect(await pageScrolls()).toBe(false);
        await page.keyboard.press('Home');
        await expect(cell(page, '1/0/1')).toBeInViewport({ ratio: 1 });

        // Touched, a port is ticked and tells itself; elsewhere, it stops.
        await cell(page, '1/0/5').tap();
        await expect(tooltip(page)).toContainText('1/0/5');
        await expect(cell(page, '1/0/5')).toHaveAttribute(
            'aria-selected',
            'true',
        );
        await page.locator('[data-test="faceplate-legend"]').tap();
        await expect(tooltip(page)).toHaveCount(0);
    });
});

for (const theme of ['dark', 'light'] as const) {
    test(`the states are told by their shapes in the ${theme} theme`, async ({
        page,
        context,
        baseURL,
        logIn,
    }) => {
        await context.addCookies([
            { name: 'appearance', value: theme, url: baseURL },
        ]);
        await page.addInitScript(
            (value) => window.localStorage.setItem('appearance', value),
            theme,
        );
        await logIn('editor');
        await openDevice(page, 'sw-etage-1');

        expect(
            await page.evaluate(() =>
                document.documentElement.classList.contains('dark'),
            ),
        ).toBe(theme === 'dark');

        const drawing = (
            name: string,
        ): Promise<{
            full: boolean;
            dashed: boolean;
            struck: boolean;
            notch: boolean;
        }> =>
            cell(page, name)
                .locator('.faceplate-cell')
                .evaluate((element) => {
                    const style = getComputedStyle(element);

                    return {
                        full: style.backgroundColor !== 'rgba(0, 0, 0, 0)',
                        dashed: style.borderTopStyle === 'dashed',
                        struck: style.backgroundImage !== 'none',
                        notch:
                            getComputedStyle(element, '::before').content !==
                            'none',
                    };
                });

        const empty = {
            full: false,
            dashed: false,
            struck: false,
            notch: false,
        };

        expect(await drawing('1/0/1')).toEqual({
            ...empty,
            full: true,
            notch: true,
        });
        expect(await drawing('1/0/23')).toEqual({
            ...empty,
            struck: true,
            notch: true,
        });
        expect(await drawing('1/1/2')).toEqual({ ...empty, dashed: true });
        expect(await drawing('1/1/3')).toEqual(empty);

        // A port in use that is shut down keeps both, and its VLAN.
        await cell(page, '1/0/2').click();
        await page.locator('[data-test="disable-ports"]').click();
        await expect(cell(page, '1/0/2')).toHaveAttribute(
            'data-enabled',
            'false',
        );
        expect(await drawing('1/0/2')).toEqual({
            ...empty,
            full: true,
            struck: true,
            notch: true,
        });
        await expect(cell(page, '1/0/2').locator('.faceplate-cell')).toHaveText(
            '10',
        );
        await page.locator('[data-test="enable-ports"]').click();
        await expect(cell(page, '1/0/2')).toHaveAttribute(
            'data-enabled',
            'true',
        );
    });
}

test.describe('arranging a faceplate', () => {
    const dialog = (page: Page): Locator =>
        page.locator('[data-test="faceplate-dialog"]');

    // The settings of a block, by the port it starts at.
    const setting = (page: Page, first: string): Locator =>
        dialog(page).locator(
            `[data-test="faceplate-setting"][data-first="${first}"]`,
        );

    const preview = (page: Page, name: string): Locator =>
        dialog(page).locator(`[data-test="preview-port"][data-port="${name}"]`);

    const expectPlace = async (
        port: Locator,
        row: number,
        column: number,
    ): Promise<void> => {
        await expect(port).toHaveAttribute('data-row', String(row));
        await expect(port).toHaveAttribute('data-column', String(column));
    };

    test('two rows are numbered by rows and a port is set apart, then the deduced faceplate is back', async ({
        page,
        logIn,
    }) => {
        await logIn('admin');
        await openDevice(page, 'sw-etage-1');

        await page
            .getByRole('button', { name: 'Disposer la façade du membre 1' })
            .click();
        await expect(dialog(page)).toContainText('Disposer la façade');

        // Two blocks, worked out from the ports: nothing to take away.
        const settings = dialog(page).locator(
            '[data-test="faceplate-setting"]',
        );

        await expect(settings).toHaveCount(2);
        await expect(settings.nth(0)).toContainText(
            '1/0/1 à 1/0/24 · RJ45 · 24 ports',
        );
        await expect(settings.nth(1)).toContainText(
            '1/1/1 à 1/1/4 · SFP+ · 4 ports',
        );
        await expect(
            settings.locator('[data-test="faceplate-deduced"]'),
        ).toHaveText(['Déduit', 'Déduit']);
        await expect(
            dialog(page).locator('[data-test="faceplate-reset"]'),
        ).toHaveCount(0);
        // Another connector always starts a block: it is not joined.
        await expect(
            dialog(page).locator('[data-test="faceplate-join"]'),
        ).toHaveCount(0);

        // Each choice is drawn at once.
        await expectPlace(preview(page, '1/0/2'), 2, 1);
        await setting(page, '1/0/1')
            .getByLabel('Numérotation du bloc 1/0/1 à 1/0/24')
            .selectOption({ label: 'En rangées : la première moitié en haut' });
        await expectPlace(preview(page, '1/0/2'), 1, 2);
        await expectPlace(preview(page, '1/0/13'), 2, 1);
        await expect(
            setting(page, '1/0/1').locator('[data-test="faceplate-deduced"]'),
        ).toHaveCount(0);

        // One row has no numbering to choose.
        await setting(page, '1/0/1')
            .getByLabel('Rangées du bloc')
            .selectOption({ label: 'Une rangée' });
        await expect(
            setting(page, '1/0/1').locator('[data-test="faceplate-numbering"]'),
        ).toHaveCount(0);
        await expectPlace(preview(page, '1/0/24'), 1, 24);
        await setting(page, '1/0/1')
            .getByLabel('Rangées du bloc')
            .selectOption({ label: 'Deux rangées' });
        await setting(page, '1/0/1')
            .locator('[data-test="faceplate-numbering"]')
            .selectOption('rows');

        // The last copper port, set apart; then joined, and cut again.
        const cut = async (first: string, port: string): Promise<void> => {
            await setting(page, first)
                .locator('[data-test="faceplate-cut"]')
                .click();
            await page
                .getByRole('menuitem', { name: port, exact: true })
                .click();
        };

        await cut('1/0/1', '1/0/24');
        await expect(settings).toHaveCount(3);
        await expect(setting(page, '1/0/24')).toContainText(
            '1/0/24 · RJ45 · 1 port',
        );
        await expect(setting(page, '1/0/1')).toContainText(
            '1/0/1 à 1/0/23 · RJ45 · 23 ports',
        );
        await setting(page, '1/0/24')
            .getByRole('button', { name: 'Rattacher au bloc précédent' })
            .click();
        await expect(settings).toHaveCount(2);
        await expect(
            setting(page, '1/0/1').getByLabel('Rangées du bloc'),
        ).toBeFocused();
        await cut('1/0/1', '1/0/24');

        // From the keyboard, a cut that leaves one port takes the button of
        // its menu away: the new block gets the focus.
        await setting(page, '1/1/1')
            .locator('[data-test="faceplate-cut"]')
            .focus();
        await page.keyboard.press('Enter');
        await expect(
            page.getByRole('menuitem', { name: '1/1/2', exact: true }),
        ).toBeFocused();
        await page.keyboard.press('Enter');
        await expect(
            setting(page, '1/1/2').getByLabel('Rangées du bloc'),
        ).toBeFocused();
        await setting(page, '1/1/2')
            .locator('[data-test="faceplate-join"]')
            .click();
        await expect(settings).toHaveCount(3);
        await expectPlace(preview(page, '1/0/24'), 1, 1);
        await expectPlace(preview(page, '1/0/13'), 2, 1);

        await dialog(page).locator('[data-test="save-faceplate"]').click();
        await expect(page.getByText('Façade enregistrée.')).toBeVisible();
        await expect(dialog(page)).toHaveCount(0);

        // The faceplate follows.
        const blocks = faceplate(page).locator('[data-test="faceplate-block"]');

        await expect(blocks).toHaveCount(3);
        await expect(blocks.nth(0)).toHaveAttribute('data-numbering', 'rows');
        await expectPlace(cell(page, '1/0/2'), 1, 2);
        await expectPlace(cell(page, '1/0/12'), 1, 12);
        await expectPlace(cell(page, '1/0/13'), 2, 1);
        await expectPlace(cell(page, '1/0/24'), 1, 1);

        // So do the arrows: from the end of the row above to the row below.
        await cell(page, '1/0/12').focus();
        await page.keyboard.press('ArrowRight');
        await expect(cell(page, '1/0/13')).toBeFocused();
        await page.keyboard.press('ArrowUp');
        await expect(cell(page, '1/0/1')).toBeFocused();

        // And the activity log tells both.
        await page.goto('/activity-log?event=device_member.faceplate_arranged');

        const entry = page.locator('[data-test^="activity-row-"]').first();

        await expect(entry).toContainText('Façade disposée');
        await expect(entry).toContainText('sw-etage-1 (Siège) › Membre 1');
        await expect(entry).toContainText(
            '1/0/1 à 1/0/24 · 24 ports · Deux rangées · En colonnes : 1 en haut, 2 en dessous · Déduit',
        );
        await expect(entry).toContainText(
            '1/0/1 à 1/0/23 · 23 ports · Deux rangées · En rangées : la première moitié en haut · Réglé à la main',
        );

        // Back to what the ports tell, once confirmed.
        await openDevice(page, 'sw-etage-1');
        await page.locator('[data-test="arrange-faceplate"]').click();
        await dialog(page)
            .getByRole('button', { name: 'Rétablir la disposition déduite' })
            .click();

        const confirmation = page.locator('[data-test="confirm-dialog"]');

        await expect(confirmation).toContainText(
            'Rétablir la disposition déduite ?',
        );
        await confirmation.getByRole('button', { name: 'Annuler' }).click();
        await expect(dialog(page)).toBeVisible();
        await expect(settings).toHaveCount(3);
        await dialog(page).locator('[data-test="faceplate-reset"]').click();
        await confirmation.locator('[data-test="confirm-button"]').click();

        await expect(
            page.getByText('La façade est de nouveau déduite des ports.'),
        ).toBeVisible();
        await expect(dialog(page)).toHaveCount(0);
        await expect(blocks).toHaveCount(2);
        await expectPlace(cell(page, '1/0/2'), 2, 1);
    });

    test('a menu that fades out gives the focus back to its button, unless it went elsewhere meanwhile', async ({
        page,
        logIn,
    }) => {
        await logIn('editor');
        await openDevice(page, 'sw-etage-1');
        await page.locator('[data-test="arrange-faceplate"]').click();

        const menus = page.locator('[data-slot="dropdown-menu-content"]');
        const rows = (first: string): Locator =>
            setting(page, first).locator('[data-test="faceplate-rows"]');
        const cutButton = (first: string): Locator =>
            setting(page, first).locator('[data-test="faceplate-cut"]');
        const join = (first: string): Locator =>
            setting(page, first).locator('[data-test="faceplate-join"]');
        const choice = (port: string): Locator =>
            page.getByRole('menuitem', { name: port, exact: true });

        // The menu of the cages, from the keyboard: its first port has the
        // focus.
        const openMenuOfCages = async (): Promise<void> => {
            await cutButton('1/1/1').focus();
            await page.keyboard.press('Enter');
            await expect(choice('1/1/2')).toBeFocused();
        };

        // Nothing else is done: the button has the focus again, whether a
        // port was chosen or not.
        await openMenuOfCages();
        await page.keyboard.press('Escape');
        await expect(menus).toHaveCount(0);
        await expect(cutButton('1/1/1')).toBeFocused();
        await openMenuOfCages();
        await page.keyboard.press('End');
        await expect(choice('1/1/4')).toBeFocused();
        await page.keyboard.press('Enter');
        await expect(menus).toHaveCount(0);
        await expect(cutButton('1/1/1')).toBeFocused();
        await join('1/1/4').click();
        await expect(rows('1/1/1')).toBeFocused();

        // A menu fades out in 150 ms, and a quick hand does its next gesture
        // before the end. The fade is all but stopped for that gesture, then
        // let go.
        const session = await page.context().newCDPSession(page);
        const setSpeed = (playbackRate: number): Promise<unknown> =>
            session.send('Animation.setPlaybackRate', { playbackRate });
        const fading = page.locator(
            '[data-slot="dropdown-menu-content"][data-state="closed"]',
        );

        const cutAndStopTheFade = async (): Promise<void> => {
            await cutButton('1/0/1').click();
            await choice('1/0/24').click({ trial: true });
            await setSpeed(0.01);
            await choice('1/0/24').click();
            await expect(setting(page, '1/0/24')).toBeVisible();
        };

        const expectToKeepTheFocus = async (target: Locator): Promise<void> => {
            await expect(target).toBeFocused();
            await expect(fading).toHaveCount(1);
            await setSpeed(1);
            await expect(menus).toHaveCount(0);
            await expect(target).toBeFocused();
        };

        await session.send('Animation.enable');

        // Joined again at once: the rows of the block keep the focus.
        await cutAndStopTheFade();
        await join('1/0/24').click();
        await expectToKeepTheFocus(rows('1/0/1'));

        // Another block cut at once, from the keyboard, with no button left
        // for its menu: so do the rows of the new one.
        await cutAndStopTheFade();
        await openMenuOfCages();
        await page.keyboard.press('Enter');
        await expectToKeepTheFocus(rows('1/1/2'));
    });

    test('a window opened before the faceplate was arranged elsewhere is refused, and says to open it again', async ({
        page,
        logIn,
    }) => {
        await logIn('editor');
        await openDevice(page, 'sw-serveurs');

        const open = (member: number): Promise<void> =>
            page
                .getByRole('button', {
                    name: `Disposer la façade du membre ${member}`,
                })
                .click();

        // The second member is arranged in another tab meanwhile.
        await open(2);

        const other = await page.context().newPage();

        await openDevice(other, 'sw-serveurs');
        await other
            .getByRole('button', { name: 'Disposer la façade du membre 2' })
            .click();
        await setting(other, '2/1/1')
            .getByLabel('Rangées du bloc')
            .selectOption({ label: 'Deux rangées' });
        await dialog(other).locator('[data-test="save-faceplate"]').click();
        await expect(other.getByText('Façade enregistrée.')).toBeVisible();

        const refusal = dialog(page).locator('[data-test="faceplate-refused"]');
        const save = dialog(page).locator('[data-test="save-faceplate"]');

        await save.click();
        await expect(refusal).toHaveText(
            'Les ports ou la façade de ce membre ont changé entre-temps : rouvrez la fenêtre.',
        );
        // Saved again as it is, the window is refused again.
        await save.click();
        await expect(save).toBeEnabled();
        await expect(refusal).toBeVisible();

        // Open again, it starts from what is stored.
        await dialog(page).getByRole('button', { name: 'Annuler' }).click();
        await open(2);
        await expect(refusal).toHaveCount(0);
        await expect(
            setting(page, '2/1/1').locator('[data-test="faceplate-rows"]'),
        ).toHaveValue('2');

        // The second member is given back to what its ports tell.
        await dialog(page).locator('[data-test="faceplate-reset"]').click();
        await page.locator('[data-test="confirm-button"]').click();
        await expect(dialog(page)).toHaveCount(0);
        await expect(
            faceplate(page, 2).locator(
                '[data-test="faceplate-block"][data-rows="2"]',
            ),
        ).toHaveCount(1);
        await other.close();
    });

    test('the window holds in the screen, its settings in reach and its buttons in sight', async ({
        page,
        logIn,
    }) => {
        await logIn('editor');

        for (const viewport of [
            { width: 1280, height: 600 },
            { width: 1280, height: 500 },
            { width: 360, height: 640 },
            // A telephone held sideways.
            { width: 844, height: 390 },
        ]) {
            await page.setViewportSize(viewport);
            await openDevice(page, 'sw-coeur-01');
            await page.locator('[data-test="arrange-faceplate"]').click();

            // Four blocks: more than the window can show at once.
            for (const port of ['1/0/25', '1/0/41']) {
                await dialog(page)
                    .locator('[data-test="faceplate-cut"]')
                    .nth(port === '1/0/25' ? 0 : 1)
                    .click();
                await page
                    .getByRole('menuitem', { name: port, exact: true })
                    .click();
            }

            const bounds = await boundsOf(dialog(page));

            expect(bounds.y).toBeGreaterThanOrEqual(0);
            expect(bounds.y + bounds.height).toBeLessThanOrEqual(
                viewport.height,
            );
            await expect(
                dialog(page).locator('[data-test="save-faceplate"]'),
            ).toBeInViewport({ ratio: 1 });
            await expect(
                dialog(page).getByRole('button', { name: 'Annuler' }),
            ).toBeInViewport({ ratio: 1 });
            expect(
                await page.evaluate(
                    () =>
                        document.documentElement.scrollWidth >
                        document.documentElement.clientWidth,
                ),
            ).toBe(false);

            // Each setting can be reached: the drawing covers none. A list
            // of ports holds in the screen down to its last one.
            for (const first of ['1/0/1', '1/0/25', '1/0/41', '1/1/1']) {
                await setting(page, first)
                    .locator('[data-test="faceplate-rows"]')
                    .click({ trial: true, timeout: 3_000 });
                await setting(page, first)
                    .locator('[data-test="faceplate-cut"]')
                    .click();
                await page.keyboard.press('End');
                await expect(page.getByRole('menuitem').last()).toBeInViewport({
                    ratio: 1,
                });
                await page.keyboard.press('Escape');
                await expect(page.getByRole('menuitem')).toHaveCount(0);
            }

            // Nothing is saved.
            await page.keyboard.press('Escape');
            await expect(dialog(page)).toHaveCount(0);
            await expect(
                page.locator('[data-test="faceplate-block"]'),
            ).toHaveCount(2);
        }
    });

    test('a reader is not offered to arrange a faceplate', async ({
        page,
        logIn,
    }) => {
        await logIn('reader');
        await openDevice(page, 'sw-serveurs');

        await expect(page.locator('[data-test="faceplate"]')).toHaveCount(2);
        await expect(
            page.locator('[data-test="arrange-faceplate"]'),
        ).toHaveCount(0);
    });
});
