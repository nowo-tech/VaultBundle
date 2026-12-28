import { test, expect } from '@playwright/test';

/**
 * 2.12.0 (`web_ui.item_form_dialog: {enabled: true, view: true}`) — the item form in a UiKit remote dialog: an invalid
 * save stays in the dialog (422), a valid one closes it and lists the item, Edit and View open the same dialog, a
 * revealed value is gone once the dialog closes, and a link opened in a new tab is still the full page.
 */
test.describe('Item form dialog', () => {
  test('create, edit and view an item without leaving the list', async ({ page, context }) => {
    const suffix = Date.now().toString(36);
    const secret = `Not-a-secret-fixture-${suffix}1!`;
    await page.goto('/projects/1/vault');
    const menu = page.getByTestId('demo-page-actions');
    const itemDialog = page.locator('dialog#vault-item-dialog');

    await menu.getByTestId('vault-new-item').click();
    await page.locator('dialog#vault-new-item-dialog').getByTestId('vault-scope-new-login').click();
    const title = itemDialog.locator('input[name="vault_item_form[title]"]');
    await expect(title).toBeVisible();

    // Invalid (empty title): the errors render inside the dialog, which stays open on the list.
    await itemDialog.getByRole('button', { name: 'Save' }).click();
    await expect(itemDialog).toBeVisible();
    await expect(title).toBeVisible();
    await expect(page).toHaveURL(/\/projects\/1\/vault$/);

    await title.fill(`Dialog login ${suffix}`);
    await itemDialog.locator('input[name="vault_item_form[password]"]').fill(secret);
    await itemDialog.getByRole('button', { name: 'Save' }).click();
    await expect(itemDialog).toBeHidden();
    const row = page.locator('tr', { hasText: `Dialog login ${suffix}` });
    await expect(row).toBeVisible();
    await expect(page.locator('body')).not.toContainText(secret);

    // Edit: the dialog, the stored secret behind a reveal button; closing wipes what was revealed.
    await row.locator('[data-vault-item-dialog-opener="edit"]').click();
    await expect(itemDialog.locator('input[name="vault_item_form[title]"]')).toHaveValue(`Dialog login ${suffix}`);
    const password = itemDialog.locator('input[data-vault-secret-field="password"]');
    await expect(password).toHaveValue('');
    await itemDialog.locator('[data-vault-reveal-button="password"]').click();
    await expect(password).toHaveValue(secret);
    await page.keyboard.press('Escape');
    await expect(itemDialog).toBeHidden();
    await expect(page.locator('dialog#vault-item-dialog input[data-vault-secret-field]')).toHaveCount(0);

    // View: the read-only fragment, Close only.
    await row.locator('[data-vault-item-dialog-opener="view"]').click();
    await expect(itemDialog.locator('[data-vault-item-dialog-content]')).toBeVisible();
    await expect(itemDialog.getByRole('button', { name: 'Save' })).toHaveCount(0);
    await itemDialog.locator('[data-nowo-ui-dialog-close]').last().click();
    await expect(itemDialog).toBeHidden();

    // The href is unchanged: a new tab gets the full page.
    const href = await row.locator('[data-vault-item-dialog-opener="edit"]').getAttribute('href');
    const tab = await context.newPage();
    await tab.goto(href ?? '/');
    await expect(tab.getByTestId('demo-project-header')).toBeVisible();
    await expect(tab.locator('input[name="vault_item_form[title]"]')).toHaveValue(`Dialog login ${suffix}`);
    await tab.close();
  });
});
