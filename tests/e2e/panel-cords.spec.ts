// torsade/tests/e2e/panel-cords.spec.ts
import type { Locator, Page } from '@playwright/test';
import { expect, test } from './support/fixtures';

// The cords between panels, on the workshop of the demonstration network:
// two panels made for them in one room, ports patched from one to the other
// as a series, read from either panel, changed, then taken away.
//
// The scenarios follow one another: each one uses what the one before made.
// The cabling of the demonstration is left as it is.

const NEAR = 'PB-X1';
const FAR = 'PB-X2';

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

const front = (page: Page, number: number): Locator =>
    page
        .locator(`[data-test="panel-port-row"][data-port="${number}"]`)
        .locator('[data-test="panel-port-opposite"]');

const cell = (page: Page, number: number): Locator =>
    page.locator(`[data-test="panel-cell"][data-port="${number}"]`);

const confirmation = (page: Page, title: string): Locator =>
    page.getByRole('dialog').filter({ hasText: title });

test('ports of a panel are patched to a panel of the site as a series, and each panel shows the other end', async ({
    page,
    logIn,
}) => {
    await logIn('editor');

    for (const name of [NEAR, FAR]) {
        await openSite(page);
        await page.locator('[data-test^="create-panel-"]').first().click();

        const creation = page.locator('[data-test="patch-panel-dialog"]');

        await creation.getByLabel('Nom', { exact: true }).fill(name);
        await creation.getByLabel('Nombre de ports').fill('6');
        await creation.locator('[data-test="save-patch-panel"]').click();
        await expect(page.getByText('Panneau créé.')).toBeVisible();
    }

    await openPanel(page, NEAR);

    for (const number of [1, 2]) {
        await page.locator(`[data-test="select-panel-port-${number}"]`).check();
    }

    await page.locator('[data-test="patch-series-to-panel"]').click();

    const window = page.locator('[data-test="panel-cord-dialog"]');
    const port = window.locator('[data-test="panel-cord-port"]');
    const save = window.locator('[data-test="save-panel-cord"]');

    await expect(window).toContainText('Brasser 2 ports vers un panneau');

    // The same panel is offered too: the ports ticked are not.
    await window
        .locator('[data-test="panel-cord-panel"]')
        .selectOption({ label: `${NEAR} — RJ45` });
    await expect(port.locator('option')).toHaveText(['—', '3', '4', '5', '6']);

    await window
        .locator('[data-test="panel-cord-panel"]')
        .selectOption({ label: `${FAR} — RJ45` });
    await expect(port.locator('option')).toHaveCount(7);

    // Past the last port of the panel in front: told before anything is
    // sent.
    await port.selectOption('6');
    await expect(window.locator('[data-test="panel-cord-hint"]')).toHaveText(
        `La série finirait sur le port 7 de ${FAR}, au-delà de son dernier port, le 6.`,
    );
    await expect(save).toBeDisabled();

    await port.selectOption('3');
    await expect(
        window.locator('[data-test="panel-cord-preview-line"]'),
    ).toHaveText([/PB-X1 1\s*→\s*PB-X2 3/, /PB-X1 2\s*→\s*PB-X2 4/]);
    await window.getByLabel('Couleur').fill('Jaune');
    await save.click();

    await expect(page.getByText('2 ports brassés.')).toBeVisible();
    await expect(page.locator('[data-test="selected-panel-ports"]')).toHaveText(
        'Aucun port sélectionné',
    );
    await expect(front(page, 1)).toHaveText(/vers\s*PB-X2 3/);
    await expect(cell(page, 1)).toHaveAttribute('data-state', 'cord');
    await expect(page.locator('[data-test="patch-to-panel-1"]')).toBeDisabled();

    // The name of the port in front leads to its panel.
    await front(page, 1)
        .getByRole('link', { name: `${FAR} 3`, exact: true })
        .click();
    await expect(
        page.getByRole('heading', { name: FAR, exact: true }),
    ).toBeVisible();
    await expect(front(page, 3)).toHaveText(/vers\s*PB-X1 1/);
});

test('a cord between panels is changed, and taken away from either panel', async ({
    page,
    logIn,
}) => {
    await logIn('editor');
    await openPanel(page, FAR);

    await page.locator('[data-test="edit-cord-3"]').click();

    const window = page.locator('[data-test="patch-cord-edit-dialog"]');

    await expect(window.locator('[data-test="cord-ends"]')).toContainText(
        `${NEAR} 1`,
    );
    await expect(window.getByLabel('Couleur')).toHaveValue('Jaune');
    await window.getByLabel('Couleur').fill('Violet');
    await window.locator('[data-test="save-cord"]').click();
    await expect(page.getByText('Cordon modifié.')).toBeVisible();
    await expect(
        page.locator('[data-test="panel-port-row"][data-port="3"]'),
    ).toContainText('Violet');

    // One from the panel in front, the other from the first one, with the
    // ports ticked.
    await page.locator('[data-test="unpatch-3"]').click();
    await expect(confirmation(page, 'Débrasser ce port ?')).toContainText(
        `Le cordon de ${FAR} 3 vers ${NEAR} 1 est retiré`,
    );
    await confirmation(page, 'Débrasser ce port ?')
        .getByRole('button', { name: 'Débrasser' })
        .click();
    await expect(page.getByText('Port débrassé.')).toBeVisible();
    await expect(front(page, 3)).toHaveCount(0);

    await openPanel(page, NEAR);
    await expect(front(page, 1)).toHaveCount(0);

    for (const number of [1, 2]) {
        await page.locator(`[data-test="select-panel-port-${number}"]`).check();
    }

    await page.locator('[data-test="unpatch-series"]').click();
    await expect(
        confirmation(page, 'Débrasser les ports cochés ?'),
    ).toContainText(`1 cordon sera retiré : ${NEAR} 2 ↔ ${FAR} 4.`);
    await confirmation(page, 'Débrasser les ports cochés ?')
        .getByRole('button', { name: 'Débrasser' })
        .click();
    await expect(page.getByText('1 cordon supprimé.')).toBeVisible();
    await expect(cell(page, 2)).toHaveAttribute('data-state', 'free');

    // Between two ports of the panel, both ticked: one cord, named once.
    await page.locator('[data-test="patch-to-panel-4"]').click();

    const laying = page.locator('[data-test="panel-cord-dialog"]');

    await laying
        .locator('[data-test="panel-cord-panel"]')
        .selectOption({ label: `${NEAR} — RJ45` });
    await laying.locator('[data-test="panel-cord-port"]').selectOption('6');
    await laying.locator('[data-test="save-panel-cord"]').click();
    await expect(page.getByText('1 port brassé.')).toBeVisible();

    for (const number of [4, 6]) {
        await page.locator(`[data-test="select-panel-port-${number}"]`).check();
    }

    await page.locator('[data-test="unpatch-series"]').click();
    await expect(
        confirmation(page, 'Débrasser les ports cochés ?'),
    ).toContainText(`1 cordon sera retiré : ${NEAR} 4 ↔ ${NEAR} 6.`);
    await confirmation(page, 'Débrasser les ports cochés ?')
        .getByRole('button', { name: 'Débrasser' })
        .click();
    await expect(cell(page, 6)).toHaveAttribute('data-state', 'free');
});

test('a reader sees no way to patch a port to a panel, and the panels made here are deleted', async ({
    page,
    logIn,
}) => {
    await logIn('reader');
    await openPanel(page, NEAR);
    await expect(page.locator('[data-test="patch-to-panel-1"]')).toHaveCount(0);
    await expect(
        page.locator('[data-test="patch-series-to-panel"]'),
    ).toHaveCount(0);

    await page.context().clearCookies();
    await logIn('editor');

    for (const name of [NEAR, FAR]) {
        await openPanel(page, name);
        await page.locator('[data-test="delete-patch-panel"]').click();
        await confirmation(page, 'Supprimer ce panneau ?')
            .getByRole('button', { name: 'Supprimer' })
            .click();
        await expect(page.getByText('Panneau supprimé.')).toBeVisible();
    }
});
