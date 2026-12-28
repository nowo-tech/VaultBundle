/**
 * Vault manage UI: password generator dialog and folder form toggle.
 *
 * No inline script (CSP, REQ-UI-003): the generator endpoint URL and CSRF token are data attributes of the
 * generator content (data-vault-password-url / data-vault-password-csrf), which UiKit's remote form dialog fetches when it opens
 * (owner rule 2026-11-23); this script's listeners are delegated.
 */

import './vault.css';
import { fetchGeneratedPassword, readGeneratorOptionsFromDom } from './vault-password-client';
import { bindRevealButtons, bindStrengthFeedback } from './vault-reveal';
import { createBundleLogger } from './logger';

declare const __VAULT_BUILD_TIME__: string;

createBundleLogger('vault', {
    buildTime: typeof __VAULT_BUILD_TIME__ !== 'undefined' ? __VAULT_BUILD_TIME__ : undefined,
}).scriptLoaded();

/** Endpoint and CSRF token of the generator, read from its dialog. */
export interface GeneratorConfig {
    url: string;
    csrfToken?: string;
}

/**
 * Read the generator endpoint from the dialog data attributes.
 */
export function readGeneratorConfig(dialog: HTMLElement | null): GeneratorConfig | null {
    const url = dialog?.dataset.vaultPasswordUrl;
    if (!dialog || !url) {
        return null;
    }

    return { url, csrfToken: dialog.dataset.vaultPasswordCsrf || undefined };
}

/**
 * Call the server password generator configured on the dialog.
 */
export async function generatePassword(dialog: HTMLElement | null): Promise<{ password: string; strength: string }> {
    const config = readGeneratorConfig(dialog);
    if (!config) {
        throw new Error('Password generator URL is not configured.');
    }

    return fetchGeneratedPassword(config.url, readGeneratorOptionsFromDom(document), config.csrfToken);
}

/** The content of the generator dialog (it is loaded when the dialog opens: the root element carries the endpoint and the token). */
function generatorRoot(): HTMLElement | null {
    return document.querySelector('[data-vault-password-modal]') as HTMLElement | null;
}

/** Ask the server for a new password with the options of the form and show it. */
async function refresh(root: HTMLElement): Promise<void> {
    const output = root.querySelector('[data-vault-password-output]') as HTMLInputElement | null;
    const strength = root.querySelector('[data-vault-password-strength]') as HTMLElement | null;
    const result = await generatePassword(root);
    if (output) {
        output.value = result.password;
    }
    if (strength) {
        strength.textContent = result.strength;
    }
}

/**
 * Bind the generator dialog (owner rule 2026-11-23: its content is fetched when it opens, so every listener is delegated):
 * regenerate, copy, fill the item password field; the form is never submitted.
 */
function bindPasswordDialog(): void {
    document.addEventListener('submit', (event) => {
        if (event.target instanceof Element && event.target.matches('[data-vault-password-form]')) {
            event.preventDefault();
        }
    });

    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const root = generatorRoot();
        if (!target || !root) {
            return;
        }
        if (target.closest('[data-vault-password-regenerate]')) {
            void refresh(root);
        } else if (target.closest('[data-vault-password-copy]')) {
            const output = root.querySelector('[data-vault-password-output]') as HTMLInputElement | null;
            if (output?.value) {
                void navigator.clipboard.writeText(output.value);
            }
        } else if (target.closest('[data-vault-password-fill]')) {
            const output = root.querySelector('[data-vault-password-output]') as HTMLInputElement | null;
            const passwordField = document.querySelector('[name="vault_item_form[password]"]') as HTMLInputElement | null;
            if (passwordField && output?.value) {
                passwordField.value = output.value;
            }
            const dialog = root.closest('dialog');
            if (dialog instanceof HTMLDialogElement && dialog.open) {
                dialog.close();
            }
        }
    });
}

/** 2.12.0: id of the item dialog shell (`web_ui.item_form_dialog`, VaultPages::ITEM_DIALOG). */
export const ITEM_DIALOG_ID = 'vault-item-dialog';

/** 2.12.0: id of the item type chooser (`web_ui.header_actions: page_actions`, VaultPages::NEW_ITEM_DIALOG). */
export const NEW_ITEM_DIALOG_ID = 'vault-new-item-dialog';

/** 2.12.0: UiKit remote form events after which the item dialog holds new content (2.28 ancestor-mode names too). */
export const ITEM_DIALOG_CONTENT_EVENTS = [
    'nowo-ui:remote-form:loaded',
    'nowo-ui:remote-form:invalid',
    'nowo-ui:remote-form-dialog:loaded',
    'nowo-ui:remote-form-dialog:invalid',
];

/** 2.12.0: the binding of the content currently in each item dialog (aborted on close and on every new content). */
const itemDialogBindings = new WeakMap<Element, { content: Element; controller: AbortController }>();

/** The item dialog an event concerns (its target or the target's dialog), when it holds the vault fragment. */
function itemDialogOf(target: EventTarget | null): HTMLDialogElement | null {
    const dialog = target instanceof Element ? target.closest('dialog') : null;

    return dialog instanceof HTMLDialogElement && (dialog.id === ITEM_DIALOG_ID || dialog.querySelector('[data-vault-item-dialog-content]')) ? dialog : null;
}

/**
 * 2.12.0: wipe the revealed values of an item dialog and remove its listeners and timers (abort of its binding). Runs on
 * the dialog's `close` (capture, so before UiKit empties the body) and on `nowo-ui:remote-form:closed`.
 */
export function releaseItemDialog(dialog: Element): void {
    itemDialogBindings.get(dialog)?.controller.abort();
    itemDialogBindings.delete(dialog);
}

/**
 * 2.12.0: bind the reveal buttons and the strength feedback of the item fragment now in `dialog`, scoped to its content
 * and to a new AbortController (the previous content's binding is aborted first; the same content stays bound as it
 * is). Returns false without content.
 */
export function bindItemDialogContent(dialog: Element): boolean {
    const content = dialog.querySelector('[data-vault-item-dialog-content]');
    if (!content) {
        return false;
    }
    if (itemDialogBindings.get(dialog)?.content === content) {
        return true;
    }
    releaseItemDialog(dialog);
    const controller = new AbortController();
    itemDialogBindings.set(dialog, { content, controller });
    bindRevealButtons(content, controller.signal);
    bindStrengthFeedback(content, controller.signal);

    return true;
}

/** The opener clicked inside the open type chooser, until the item dialog loaded (the chooser then closes). */
let chooserOpener: Element | null = null;

/**
 * 2.12.0 fallback until UiKit honours `data-nowo-ui-dialog-replace` on remote form openers: close the type chooser once
 * the item dialog has its content. Focus stays in the item dialog (the chooser's own focus return is undone).
 */
export function closeChooserAfterLoad(): void {
    const opener = chooserOpener;
    chooserOpener = null;
    const chooser = opener?.closest('dialog');
    if (!(chooser instanceof HTMLDialogElement) || chooser.id !== NEW_ITEM_DIALOG_ID || !chooser.open) {
        return;
    }
    const focused = document.activeElement;
    chooser.addEventListener('close', () => {
        setTimeout(() => {
            if (focused instanceof HTMLElement && focused.isConnected && focused.closest('dialog[open]')) {
                focused.focus();
            }
        }, 0);
    }, { once: true });
    chooser.close();
}

/**
 * 2.12.0 (`web_ui.item_form_dialog`): bind each new item fragment, release it on close, and close the type chooser when
 * one of its types opened the item dialog. Delegated on the document (the shell is filled on demand).
 */
export function bindItemDialog(root: Document = document): void {
    ITEM_DIALOG_CONTENT_EVENTS.forEach((name) => {
        root.addEventListener(name, (event) => {
            const dialog = itemDialogOf(event.target);
            if (!dialog || !bindItemDialogContent(dialog)) {
                return;
            }
            if (name.endsWith(':loaded')) {
                closeChooserAfterLoad();
            }
        });
    });
    root.addEventListener('nowo-ui:remote-form:failed', () => {
        chooserOpener = null;
    });
    root.addEventListener('close', (event) => {
        const dialog = itemDialogOf(event.target);
        if (dialog && event.target === dialog) {
            releaseItemDialog(dialog);
        }
    }, true);
    root.addEventListener('nowo-ui:remote-form:closed', (event) => {
        const dialog = itemDialogOf(event.target);
        if (dialog) {
            releaseItemDialog(dialog);
        }
    });
    root.addEventListener('click', (event) => {
        const opener = event.target instanceof Element ? event.target.closest('[data-vault-item-dialog-opener]') : null;
        if (opener && opener.closest(`dialog#${NEW_ITEM_DIALOG_ID}[open]`)) {
            chooserOpener = opener;
        }
    }, true);
}

/** Bind the Add folder toggle (shows the folder create form). */
function bindFolderForm(): void {
    const toggle = document.querySelector('[data-vault-folder-toggle]') as HTMLElement | null;
    const form = document.querySelector('[data-vault-folder-form]') as HTMLElement | null;
    if (!toggle || !form) {
        return;
    }

    toggle.addEventListener('click', () => {
        form.hidden = !form.hidden;
        toggle.setAttribute('aria-expanded', form.hidden ? 'false' : 'true');
        if (!form.hidden) {
            (form.querySelector('input:not([type="hidden"])') as HTMLInputElement | null)?.focus();
        }
    });
}

document.addEventListener('DOMContentLoaded', () => {
    bindPasswordDialog();
    bindFolderForm();
    bindItemDialog(document);
    bindRevealButtons(document);
    bindStrengthFeedback(document);
});
