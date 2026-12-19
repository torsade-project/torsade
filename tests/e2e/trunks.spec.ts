// torsade/tests/e2e/trunks.spec.ts
import type { Locator, Page } from '@playwright/test';
import { expect, test } from './support/fixtures';

// The trunks, on the workshop of the demonstration network: two panels made
// for them, a trunk laid from the page of the first one, its links added as
// a series, refused where a port is taken, read from the panels, then taken
// away; and what a reader sees of them.
//
// The scenarios follow one another: each one uses what the one before made.
// The cabling of the demonstration is left as it is.

const NEAR = 'ODF-1';
const FAR = 'ODF-2';
const TRUNK = 'R-AT-1';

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

const openTrunk = async (page: Page): Promise<void> => {
    await page.goto('/trunks');
    await page.getByRole('link', { name: TRUNK, exact: true }).click();
    await expect(
        page.getByRole('heading', { name: TRUNK, exact: true }),
    ).toBeVisible();
};

const panelRow = (page: Page, number: number): Locator =>
    page.locator(`[data-test="panel-port-row"][data-port="${number}"]`);

const links = (page: Page): Locator =>
    page.locator('[data-test="trunk-link-row"]');

const confirmation = (page: Page, title: string): Locator =>
    page.getByRole('dialog').filter({ hasText: title });

test('a trunk is laid from the page of a panel, with the panels of its site by room and the grades of its cable', async ({
    page,
    logIn,
}) => {
    await logIn('editor');

    // Two fibre panels, in the room of the workshop.
    for (const name of [NEAR, FAR]) {
        await openSite(page);
        await page.locator('[data-test^="create-panel-"]').first().click();

        const window = page.locator('[data-test="patch-panel-dialog"]');

        await window.getByLabel('Nom', { exact: true }).fill(name);
        await window.getByLabel('Nombre de ports').fill('6');
        await window
            .getByLabel('Connecteur')
            .selectOption({ label: 'Fibre LC' });
        await window.locator('[data-test="save-patch-panel"]').click();
        await expect(page.getByText('Panneau créé.')).toBeVisible();
    }

    await openPanel(page, NEAR);
    await page.locator('[data-test="lay-trunk"]').click();

    const window = page.locator('[data-test="trunk-dialog"]');

    // This panel is the first one, and is not offered as the second.
    await expect(window.getByLabel('Premier panneau')).toHaveText(/ODF-1/);
    await expect(
        window.getByLabel('Premier panneau').locator('option:checked'),
    ).toHaveText(/ODF-1/);
    await expect(
        window.getByLabel('Second panneau').locator('option', {
            hasText: 'ODF-1',
        }),
    ).toHaveCount(0);

    await window.getByLabel('Nom', { exact: true }).fill(TRUNK);
    await window
        .getByLabel('Second panneau')
        .selectOption({ label: 'ODF-2 — Fibre LC' });

    // A DAC is not laid in a wall; the grades follow the type of cable.
    await expect(
        window.getByLabel('Type de câble').locator('option'),
    ).toHaveText([
        'Choisissez un type de câble',
        'Cuivre',
        'Fibre multimode',
        'Fibre monomode',
    ]);
    await window.getByLabel('Type de câble').selectOption('fiber_multimode');
    await window.getByLabel('Catégorie').selectOption({ label: 'OM4' });
    await window.getByLabel('Capacité').fill('12');
    await window.getByLabel('Longueur (m)').fill('45');
    await window.locator('[data-test="save-trunk"]').click();

    await expect(page.getByText('Rocade créée.')).toBeVisible();
    await expect(
        page.getByRole('heading', { name: TRUNK, exact: true }),
    ).toBeVisible();
    await expect(page.getByText('Fibre multimode OM4')).toBeVisible();
    await expect(page.getByText('12 brins')).toBeVisible();
    await expect(page.locator('[data-test="no-trunk-link"]')).toBeVisible();
});

test('links are added as a series, shown before they are saved and refused where a port is taken', async ({
    page,
    logIn,
}) => {
    await logIn('editor');
    await openTrunk(page);

    const window = page.locator('[data-test="trunk-links-dialog"]');
    const preview = window.locator('[data-test="links-preview-line"]');
    const save = window.locator('[data-test="save-trunk-links"]');

    await page.locator('[data-test="add-trunk-links"]').click();
    await window.locator('[data-test="links-first-b"]').fill('3');
    await window.locator('[data-test="links-quantity"]').fill('2');
    await expect(preview).toHaveText([
        /ODF-1 1\s*↔\s*ODF-2 3/,
        /ODF-1 2\s*↔\s*ODF-2 4/,
    ]);
    await save.click();
    await expect(page.getByText('2 liens ajoutés à la rocade.')).toBeVisible();
    await expect(links(page)).toHaveCount(2);
    await expect(
        links(page).first().locator('[data-test="trunk-front"]'),
    ).toHaveText(['Non brassé', 'Non brassé']);

    // The first ports still free are proposed; a port taken, or past the
    // last one, is told before anything is sent.
    await page.locator('[data-test="add-trunk-links"]').click();
    await expect(window.locator('[data-test="links-first-a"]')).toHaveValue(
        '3',
    );
    await expect(window.locator('[data-test="links-first-b"]')).toHaveValue(
        '1',
    );
    await window.locator('[data-test="links-quantity"]').fill('3');
    await expect(preview.last()).toContainText('ODF-2 3 (R-AT-1)');
    await expect(window.locator('[data-test="links-hint"]')).toBeVisible();
    await expect(save).toBeDisabled();
    await window.locator('[data-test="links-quantity"]').fill('2');
    await save.click();
    await expect(links(page)).toHaveCount(4);

    // Its panels are told, and no longer chosen.
    await page.locator('[data-test="edit-trunk"]').click();
    await expect(
        page.locator('[data-test="trunk-panels-locked"]'),
    ).toContainText("retirez d'abord ses liens");
    await page.keyboard.press('Escape');

    // From a panel, each port names the trunk and the port at its other
    // end; no jack is offered to it.
    await openPanel(page, FAR);
    await expect(
        panelRow(page, 3).locator('[data-test="panel-port-trunk"]'),
    ).toHaveText(/R-AT-1\s*›\s*ODF-1 1/);
    await expect(page.locator('[data-test="attach-jack-3"]')).toBeDisabled();
    await expect(
        page.locator('[data-test="panel-cell"][data-port="3"]'),
    ).toHaveAttribute('data-state', 'jack');
    await panelRow(page, 3)
        .getByRole('link', { name: TRUNK, exact: true })
        .click();
    await expect(
        page.getByRole('heading', { name: TRUNK, exact: true }),
    ).toBeVisible();
});

test('a reader reads the trunks, filtered by site, and is offered nothing to change', async ({
    page,
    logIn,
}) => {
    await logIn('reader');
    await page.goto('/');
    await page.goto('/trunks');

    await expect(page.locator('[data-test="create-trunk"]')).toHaveCount(0);

    const row = page.locator(`[data-test="trunk-row"][data-trunk="${TRUNK}"]`);

    await expect(row).toContainText('Fibre multimode OM4');
    await page.getByLabel('Site').selectOption({ label: 'Siège' });
    await expect(row).toHaveCount(0);
    await page.getByLabel('Site').selectOption({ label: 'Atelier' });
    await row.getByRole('link', { name: TRUNK, exact: true }).click();

    await expect(links(page)).toHaveCount(4);

    for (const name of [
        'edit-trunk',
        'delete-trunk',
        'add-trunk-links',
        'remove-trunk-links',
        'remove-link-1',
    ]) {
        await expect(page.locator(`[data-test="${name}"]`)).toHaveCount(0);
    }
});

test('links are taken away, then the trunk is deleted and its panels are free', async ({
    page,
    logIn,
}) => {
    await logIn('editor');
    await openTrunk(page);

    await page.locator('[data-test="select-link-1"]').check();
    await page.locator('[data-test="select-link-2"]').check();
    await page.locator('[data-test="remove-trunk-links"]').click();

    const removal = confirmation(page, 'Retirer ces liens ?');

    await expect(removal).toContainText(
        '2 liens seront retirés : ODF-1 1 ↔ ODF-2 3, ODF-1 2 ↔ ODF-2 4.',
    );
    await removal.getByRole('button', { name: 'Retirer' }).click();
    await expect(page.getByText('2 liens retirés de la rocade.')).toBeVisible();
    await expect(links(page)).toHaveCount(2);

    // A panel where the trunk ends is not deleted.
    await openPanel(page, NEAR);
    await page.locator('[data-test="delete-patch-panel"]').click();
    await confirmation(page, 'Supprimer ce panneau ?')
        .getByRole('button', { name: 'Supprimer' })
        .click();
    await expect(
        page.getByText('La rocade R-AT-1 aboutit à ce panneau'),
    ).toBeVisible();

    await openTrunk(page);
    await page.locator('[data-test="delete-trunk"]').click();
    await confirmation(page, 'Supprimer cette rocade ?')
        .getByRole('button', { name: 'Supprimer' })
        .click();
    await expect(page.getByText('Rocade supprimée.')).toBeVisible();

    for (const name of [NEAR, FAR]) {
        await openPanel(page, name);
        await page.locator('[data-test="delete-patch-panel"]').click();
        await confirmation(page, 'Supprimer ce panneau ?')
            .getByRole('button', { name: 'Supprimer' })
            .click();
        await expect(page.getByText('Panneau supprimé.')).toBeVisible();
    }
});
