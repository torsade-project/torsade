// torsade/tests/e2e/trunk-paths.spec.ts
import type { Locator, Page } from '@playwright/test';
import { expect, test } from './support/fixtures';

// The cabled path of a link through a trunk, on the workshop of the
// demonstration network: the uplink of the quay patched at one end of a
// trunk laid here, the deviation that says the other end is not patched,
// the port in front patched from it, and the whole path shown on the link,
// on the port and on the page of the trunk.
//
// Each scenario leaves the demonstration as it found it: the scenarios of
// the other files, and the pictures of the screens, count on it.

const PANEL = 'PB-Q';
const TRUNK = 'R-Q-1';

const openSite = async (page: Page): Promise<void> => {
    await page.goto('/sites');
    await page.getByRole('link', { name: 'Atelier', exact: true }).click();
    await expect(
        page.getByRole('heading', { name: 'Site Atelier', exact: true }),
    ).toBeVisible();
};

const openPanel = async (page: Page, name: string): Promise<void> => {
    await openSite(page);
    await page
        .locator(`[data-test="place-panel"][data-panel="${name}"]`)
        .getByRole('link', { name, exact: true })
        .click();
    await expect(
        page.getByRole('heading', { name, exact: true }),
    ).toBeVisible();
};

const openDevice = async (page: Page, name: string): Promise<void> => {
    await page.goto('/devices');
    await page.getByRole('link', { name, exact: true }).click();
    await expect(
        page.getByRole('heading', { name, exact: true }),
    ).toBeVisible();
};

const openTrunk = async (page: Page): Promise<void> => {
    await page.goto('/trunks');
    await page.getByRole('link', { name: TRUNK, exact: true }).click();
    await expect(
        page.getByRole('heading', { name: TRUNK, exact: true }),
    ).toBeVisible();
};

const portRow = (page: Page, name: string): Locator =>
    page.locator(`[data-test="port-row"][data-port="${name}"]`);

const confirmation = (page: Page, title: string): Locator =>
    page.getByRole('dialog').filter({ hasText: title });

test('the other end of a trunk is patched from the deviation of a link, which then shows its whole path', async ({
    page,
    logIn,
}) => {
    await logIn('editor');

    // A panel beside the one of the workshop, and a trunk of one link
    // between the two.
    await openSite(page);
    await page.locator('[data-test^="create-panel-"]').first().click();

    const creation = page.locator('[data-test="patch-panel-dialog"]');

    await creation.getByLabel('Nom', { exact: true }).fill(PANEL);
    await creation.getByLabel('Nombre de ports').fill('4');
    await creation.locator('[data-test="save-patch-panel"]').click();
    await expect(page.getByText('Panneau créé.')).toBeVisible();

    await openPanel(page, 'PB-A');
    await page.locator('[data-test="lay-trunk"]').click();

    const laying = page.locator('[data-test="trunk-dialog"]');

    await laying.getByLabel('Nom', { exact: true }).fill(TRUNK);
    await laying
        .getByLabel('Second panneau')
        .selectOption({ label: `${PANEL} — RJ45` });
    await laying.getByLabel('Type de câble').selectOption('copper');
    await laying.getByLabel('Catégorie').selectOption({ label: 'Cat. 6A' });
    await laying.locator('[data-test="save-trunk"]').click();
    await expect(page.getByText('Rocade créée.')).toBeVisible();

    await page.locator('[data-test="add-trunk-links"]').click();
    await page.locator('[data-test="links-first-a"]').fill('20');
    await page.locator('[data-test="save-trunk-links"]').click();
    await expect(page.getByText('1 lien ajouté à la rocade.')).toBeVisible();

    // The switch of the workshop patched to the first end.
    await openPanel(page, 'PB-A');
    await page.locator('[data-test="patch-20"]').click();

    const patching = page.locator('[data-test="patch-cord-dialog"]');
    const device = patching.locator('[data-test="cord-device"]');

    await device.selectOption(
        (await device
            .locator('option', { hasText: /^\s*sw-atelier-01/ })
            .getAttribute('value')) ?? '',
    );

    const port = patching.locator('[data-test="cord-port"]');

    await expect(
        port.locator('option', { hasText: /^\s*1\/0\/24/ }),
    ).toHaveCount(1);
    await port.selectOption(
        (await port
            .locator('option', { hasText: /^\s*1\/0\/24/ })
            .getAttribute('value')) ?? '',
    );
    await patching.locator('[data-test="save-patch-cord"]').click();
    await expect(page.getByText('1 port brassé.')).toBeVisible();

    // Linked to the switch of the quay, its cabling stops at the other end:
    // told on the port of the panel, on the link and on the port.
    const reason =
        "sw-atelier-01 1/0/24 est relié à sw-quai 8 ; son câblage s'arrête à PB-Q 1, non brassé";

    await openPanel(page, PANEL);
    await expect(
        page.locator('[data-deviation="linked_without_patch"]'),
    ).toContainText(reason);

    await openDevice(page, 'sw-atelier-01');

    const row = portRow(page, '1/0/24');

    await expect(
        row.locator('[data-deviation="linked_without_patch"]'),
    ).toContainText(reason);
    await expect(row.locator('[data-test="port-cord"]')).toHaveText(
        /brassé vers\s*PB-A 20 › R-Q-1 › PB-Q 1/,
    );

    await row.locator('[data-test="patch-linked-port"]').click();
    await expect(page.getByText('1 port brassé.')).toBeVisible();

    // The page is the one the action was asked from, and the cabling is now
    // the path of the link.
    await expect(
        page.getByRole('heading', { name: 'sw-atelier-01', exact: true }),
    ).toBeVisible();
    await expect(
        row.locator('[data-deviation="linked_without_patch"]'),
    ).toHaveCount(0);

    const path = page
        .locator('[data-test="device-links"] [data-test="link-path"]')
        .filter({ hasText: TRUNK });

    await expect(path).toHaveText(/par\s*PB-A 20 › R-Q-1 › PB-Q 1/);

    // Each step leads to its page, and says where it is.
    await expect(
        path.getByRole('link', { name: 'PB-Q 1', exact: true }),
    ).toHaveAttribute('title', / › Hall de production › PB-Q 1$/);
    await expect(
        path.getByRole('link', { name: TRUNK, exact: true }),
    ).toHaveAttribute('title', /^Cuivre Cat\. 6A — /);
    await path.getByRole('link', { name: TRUNK, exact: true }).click();
    await expect(page.locator('[data-test="trunk-path"]')).toHaveText(
        /sw-atelier-01\s*›\s*1\/0\/24\s*›\s*PB-A 20 › R-Q-1 › PB-Q 1\s*›\s*sw-quai\s*›\s*8/,
    );
});

test('the physical diagram draws the trunk between its two panels, placed by hand or not', async ({
    page,
    logIn,
}) => {
    await logIn('reader');
    await page.goto('/diagrams/physical');
    await page
        .getByLabel('Site', { exact: true })
        .selectOption({ label: 'Atelier' });

    const diagram = page.locator('[data-test="diagram"]');
    const line = diagram.locator(`[data-trunk="${TRUNK}"]`);

    // The site is placed by hand: the panel of the demonstration keeps its
    // place, the one made here is on the row of those not placed.
    await expect(diagram.locator('a[data-panel="PB-A"]')).not.toHaveAttribute(
        'data-unplaced',
        'true',
    );
    await expect(diagram.locator(`a[data-panel="${PANEL}"]`)).toHaveAttribute(
        'data-unplaced',
        'true',
    );

    // One line for the trunk, named by it, between the two cords.
    await expect(line).toHaveCount(1);
    await expect(line).toHaveAttribute('data-segment', 'trunk');
    await expect(diagram.locator('[data-test="trunk-label"]')).toHaveText(
        TRUNK,
    );
    await expect(line.locator('title')).toContainText(
        `Rocade ${TRUNK} — Cuivre Cat. 6A`,
    );
    await expect(line.locator('title')).toContainText(
        'par PB-A 20 › R-Q-1 › PB-Q 1',
    );

    const connection = (await line.getAttribute('data-link'))?.replace(
        /-trunk-\d+$/,
        '',
    );

    for (const end of ['rack', 'rack-2']) {
        await expect(
            diagram.locator(`[data-link="${connection}-${end}"]`),
        ).toHaveAttribute('data-segment', 'rack');
    }

    // Its line goes in right angles from a port of one panel to a port of
    // the other, in two sides and not in one stroke.
    const points = (
        (await line.locator('polyline').last().getAttribute('points')) ?? ''
    )
        .split(' ')
        .map((point) => point.split(',').map(Number));

    expect(points.length).toBeGreaterThan(1);

    for (const [index, [x, y]] of points.slice(1).entries()) {
        expect(x === points[index][0] || y === points[index][1]).toBe(true);
    }

    await expect(line.locator('polyline.stroke-sunken')).toHaveCount(1);

    // The legend tells the two new lines.
    const legend = page.locator('[data-test="diagram-legend"]');

    await expect(legend).toContainText('Rocade');
    await expect(legend).toContainText('Cordon entre panneaux');
});

test('a reader is offered no cord to lay, and the cabling made here is taken away', async ({
    page,
    logIn,
}) => {
    await logIn('editor');

    // One end unpatched again: the deviation is back, read by a reader
    // without its action.
    await openPanel(page, PANEL);
    await page.locator('[data-test="unpatch-1"]').click();
    await confirmation(page, 'Débrasser ce port ?')
        .getByRole('button', { name: 'Débrasser' })
        .click();
    await expect(page.getByText('Port débrassé.')).toBeVisible();

    await page.context().clearCookies();
    await logIn('reader');
    await page.goto('/links');
    await expect(
        page
            .locator('[data-deviation="linked_without_patch"]')
            .filter({ hasText: `${PANEL} 1` }),
    ).toHaveCount(1);
    await expect(page.locator('[data-test="patch-linked-port"]')).toHaveCount(
        0,
    );

    await page.context().clearCookies();
    await logIn('editor');
    await openPanel(page, 'PB-A');
    await page.locator('[data-test="unpatch-20"]').click();
    await confirmation(page, 'Débrasser ce port ?')
        .getByRole('button', { name: 'Débrasser' })
        .click();
    await expect(page.getByText('Port débrassé.')).toBeVisible();

    await openTrunk(page);
    await page.locator('[data-test="delete-trunk"]').click();
    await confirmation(page, 'Supprimer cette rocade ?')
        .getByRole('button', { name: 'Supprimer' })
        .click();
    await expect(page.getByText('Rocade supprimée.')).toBeVisible();

    await openPanel(page, PANEL);
    await page.locator('[data-test="delete-patch-panel"]').click();
    await confirmation(page, 'Supprimer ce panneau ?')
        .getByRole('button', { name: 'Supprimer' })
        .click();
    await expect(page.getByText('Panneau supprimé.')).toBeVisible();
});
