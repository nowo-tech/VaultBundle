import { test, expect } from '@playwright/test';

/**
 * 2.7 (Beacon VA-SCOPE-LAYOUT + CARD-PRIMARY) — the demo project vault mounted at /projects/1/vault: the old
 * /tools/vault/scopes/… URL redirects there, the page sits inside the host's project header (its page-actions menu
 * opens the vault dialogs), the list has one toolbar card and the list card repeats "New item".
 */
test.describe('Project vault (scope mount)', () => {
  test('the fallback scope URL redirects to the project mount inside the host header', async ({ page }) => {
    const response = await page.goto('/tools/vault/scopes/project-1');
    expect(response?.ok()).toBeTruthy();
    await expect(page).toHaveURL(/\/projects\/1\/vault$/);
    await expect(page.getByTestId('demo-project-header')).toBeVisible();
    await expect(page.getByRole('heading', { level: 1, name: 'Demo project' })).toBeVisible();
    await expect(page.getByTestId('vault-scope-items')).toBeVisible();
  });

  test('a member creates an item and a folder from the host menu and the list card', async ({ page }) => {
    const suffix = Date.now().toString(36);
    await page.goto('/projects/1/vault');
    const menu = page.getByTestId('demo-page-actions');

    // New item from the host menu: the type chooser dialog, then (2.12.0) the item form in the item dialog.
    await menu.getByTestId('vault-new-item').click();
    const chooser = page.locator('dialog#vault-new-item-dialog');
    await expect(chooser).toBeVisible();
    await chooser.getByTestId('vault-scope-new-login').click();
    const itemDialog = page.locator('dialog#vault-item-dialog');
    await expect(itemDialog.locator('input[name="vault_item_form[title]"]')).toBeVisible();
    await expect(chooser).toBeHidden();
    await expect(page).toHaveURL(/\/projects\/1\/vault$/);
    await itemDialog.locator('input[name="vault_item_form[title]"]').fill(`Demo portal login ${suffix}`);
    await itemDialog.locator('input[name="vault_item_form[password]"]').fill(`Not-a-secret-fixture-${suffix}1!`);
    await itemDialog.getByRole('button', { name: 'Save' }).click();
    await expect(itemDialog).toBeHidden();
    await expect(page).toHaveURL(/\/projects\/1\/vault(\?.*)?$/);
    await expect(page.locator('table a', { hasText: `Demo portal login ${suffix}` })).toBeVisible();
    await expect(page.locator('body')).not.toContainText(`Not-a-secret-fixture-${suffix}1!`);

    // One toolbar card; the list card repeats "New item" (same dialog).
    const toolbar = page.getByTestId('vault-scope-toolbar');
    await expect(toolbar).toBeVisible();
    await expect(toolbar.locator('form[role="search"]')).toBeVisible();
    const cardPrimary = toolbar.getByTestId('vault-new-item-card');
    await expect(cardPrimary).toBeVisible();
    await cardPrimary.click();
    await expect(chooser).toBeVisible();
    await chooser.locator('[data-nowo-ui-dialog-close]').first().click();
    await expect(chooser).toBeHidden();

    // Add folder: a dialog with the folder form, back on the mount with the new folder chip.
    await menu.getByTestId('vault-add-folder').click();
    const folderDialog = page.locator('dialog#vault-folder-dialog');
    await expect(folderDialog).toBeVisible();
    await folderDialog.locator('input[name="name"]').fill(`Ops ${suffix}`);
    await folderDialog.getByTestId('vault-folder-submit').click();
    await expect(page).toHaveURL(/\/projects\/1\/vault$/);
    const chip = toolbar.getByTestId('vault-folder').filter({ hasText: `Ops ${suffix}` });
    await expect(chip).toBeVisible();
    await chip.locator('a').click();
    await expect(page).toHaveURL(/\/projects\/1\/vault\?folder=/);

    // Password health from the host menu, on the mount.
    await menu.getByTestId('vault-health-link').click();
    await expect(page).toHaveURL(/\/projects\/1\/vault\/health$/);
    await expect(page.getByTestId('vault-health')).toBeVisible();
  });

  test('an unknown project answers 404', async ({ page }) => {
    const response = await page.goto('/projects/2/vault');
    expect(response?.status()).toBe(404);
  });
});
