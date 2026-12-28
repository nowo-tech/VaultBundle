import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { bindRevealButtons, bindStrengthFeedback, REVEAL_BOUND_ATTRIBUTE } from './vault-reveal';

const fetchMock = vi.fn();
// Generated per run: placeholder values only (no real secret).
const TOKEN = crypto.randomUUID(); // ggignore: random per-run test value, not a credential
const VALUE = `placeholder-${crypto.randomUUID()}`;
const URL = '/tools/vault/items/00000000-0000-4000-8000-000000000000/reveal/FIELD';

/** The item fragment as the bundle renders it (2.12.0, _item_form_dialog.html.twig), reduced to what the script reads. */
function fragment(autoHide = 0): string {
    return `
        <form id="vault-item-dialog-form" class="vault-form">
            <div data-vault-item-dialog-content>
                <div hidden data-vault-reveal data-vault-reveal-url="${URL}" data-vault-reveal-csrf="${TOKEN}"
                     data-vault-reveal-show="Show" data-vault-reveal-hide="Hide" data-vault-reveal-error="Error"
                     data-vault-reveal-auto-hide="${autoHide}"></div>
                <input type="password" name="vault_item_form[password]" value="" data-vault-secret-field="password">
                <div data-password-strength-field><input type="password" name="other"><p data-password-strength-feedback></p></div>
            </div>
            <div data-nowo-ui-dialog-actions><button type="submit" form="vault-item-dialog-form">Save</button></div>
        </form>`;
}

const SHELL = `
    <dialog id="vault-new-item-dialog" open>
        <a href="/tools/vault/items/new/login" data-vault-item-dialog-opener="new" data-nowo-ui-dialog-replace>Login</a>
    </dialog>
    <dialog id="vault-item-dialog" open><div data-nowo-ui-dialog-body></div></dialog>
`;

async function flush(): Promise<void> {
    for (let i = 0; i < 5; i++) {
        await Promise.resolve();
    }
}

function okResponse(value: unknown): Response {
    return { ok: true, json: async () => ({ encoding: 'plain', value }) } as unknown as Response;
}

async function boot(): Promise<typeof import('./vault')> {
    document.body.innerHTML = SHELL;
    vi.resetModules();
    const mod = await import('./vault');
    document.dispatchEvent(new Event('DOMContentLoaded'));

    return mod;
}

/** Puts a new fragment in the item dialog body and emits the UiKit event, as the remote form session does. */
function load(name = 'nowo-ui:remote-form:loaded', autoHide = 0): HTMLElement {
    const dialog = document.getElementById('vault-item-dialog') as HTMLDialogElement;
    const body = dialog.querySelector('[data-nowo-ui-dialog-body]') as HTMLElement;
    body.innerHTML = fragment(autoHide);
    dialog.dispatchEvent(new CustomEvent(name, { bubbles: true }));

    return body.querySelector('[data-vault-item-dialog-content]') as HTMLElement;
}

describe('vault-reveal 2.12.0 scoped binding', () => {
    beforeEach(() => {
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    it('binds only inside the given root, once', () => {
        document.body.innerHTML = `<input data-vault-secret-field="password" id="outside"><div id="root">${fragment()}</div>`;
        const root = document.getElementById('root') as HTMLElement;

        expect(bindRevealButtons(root)).toHaveLength(1);
        expect(bindRevealButtons(root)).toEqual([]);
        expect(root.getAttribute(REVEAL_BOUND_ATTRIBUTE)).toBe('reveal');
        expect(document.querySelectorAll('[data-vault-reveal-button]')).toHaveLength(1);
        expect(document.getElementById('outside')?.nextElementSibling?.hasAttribute('data-vault-reveal-button') ?? false).toBe(false);

        bindStrengthFeedback(root);
        bindStrengthFeedback(root);
        expect(root.getAttribute(REVEAL_BOUND_ATTRIBUTE)).toBe('reveal strength');
    });

    it('binds nothing with an aborted signal', () => {
        document.body.innerHTML = fragment();
        const controller = new AbortController();
        controller.abort();
        const content = document.querySelector('[data-vault-item-dialog-content]') as HTMLElement;
        expect(bindRevealButtons(content, controller.signal)).toEqual([]);
        bindStrengthFeedback(content, controller.signal);
        expect(content.hasAttribute(REVEAL_BOUND_ATTRIBUTE)).toBe(false);
    });

    it('abort wipes the revealed value, clears the auto-hide timer and removes the listeners', async () => {
        vi.useFakeTimers();
        document.body.innerHTML = fragment(5);
        const content = document.querySelector('[data-vault-item-dialog-content]') as HTMLElement;
        const controller = new AbortController();
        bindRevealButtons(content, controller.signal);
        bindStrengthFeedback(content, controller.signal);
        const input = content.querySelector('input[data-vault-secret-field]') as HTMLInputElement;
        const button = content.querySelector('[data-vault-reveal-button="password"]') as HTMLButtonElement;

        fetchMock.mockResolvedValue(okResponse(VALUE));
        button.click();
        await flush();
        expect(input.value).toBe(VALUE);
        expect(input.type).toBe('text');
        const clearSpy = vi.spyOn(globalThis, 'clearTimeout');

        controller.abort();
        expect(input.value).toBe('');
        expect(input.type).toBe('password');
        expect(button.getAttribute('aria-pressed')).toBe('false');
        expect(clearSpy).toHaveBeenCalled();
        expect(content.hasAttribute(REVEAL_BOUND_ATTRIBUTE)).toBe(false);

        // The listeners are gone: a click fetches nothing, pagehide and the timer change nothing.
        fetchMock.mockClear();
        button.click();
        await flush();
        expect(fetchMock).not.toHaveBeenCalled();
        input.value = 'typed';
        window.dispatchEvent(new Event('pagehide'));
        vi.advanceTimersByTime(10_000);
        expect(input.value).toBe('typed');
    });

    it('never shows a value that arrives after the binding was aborted', async () => {
        document.body.innerHTML = fragment();
        const content = document.querySelector('[data-vault-item-dialog-content]') as HTMLElement;
        const controller = new AbortController();
        bindRevealButtons(content, controller.signal);
        const input = content.querySelector('input[data-vault-secret-field]') as HTMLInputElement;
        let resolve: (response: Response) => void = () => undefined;
        fetchMock.mockReturnValueOnce(new Promise<Response>((r) => { resolve = r; }));

        (content.querySelector('[data-vault-reveal-button="password"]') as HTMLButtonElement).click();
        controller.abort();
        resolve(okResponse(VALUE));
        await flush();
        expect(input.value).toBe('');

        // Copy: the value fetched after the abort never reaches the clipboard.
        const writeText = vi.fn();
        vi.stubGlobal('navigator', { clipboard: { writeText } });
        const second = new AbortController();
        document.body.innerHTML = fragment();
        const fresh = document.querySelector('[data-vault-item-dialog-content]') as HTMLElement;
        bindRevealButtons(fresh, second.signal);
        fetchMock.mockReturnValueOnce(new Promise<Response>((r) => { resolve = r; }));
        (fresh.querySelector('[data-vault-copy-button="password"]') as HTMLButtonElement).click();
        second.abort();
        resolve(okResponse(VALUE));
        await flush();
        expect(writeText).not.toHaveBeenCalled();
    });
});

describe('vault.ts 2.12.0 item dialog', () => {
    beforeEach(() => {
        fetchMock.mockReset();
        fetchMock.mockResolvedValue(okResponse(VALUE));
        vi.stubGlobal('fetch', fetchMock);
        HTMLDialogElement.prototype.close = function close(this: HTMLDialogElement): void {
            this.removeAttribute('open');
            this.dispatchEvent(new Event('close'));
        };
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    it('binds each new fragment once, with no duplicate buttons after an invalid re-render', async () => {
        await boot();
        load();
        expect(document.querySelectorAll('[data-vault-reveal-button]')).toHaveLength(1);

        // The same content again (a second event): nothing more.
        document.getElementById('vault-item-dialog')?.dispatchEvent(new CustomEvent('nowo-ui:remote-form:loaded', { bubbles: true }));
        expect(document.querySelectorAll('[data-vault-reveal-button]')).toHaveLength(1);

        for (const name of ['nowo-ui:remote-form:invalid', 'nowo-ui:remote-form-dialog:loaded', 'nowo-ui:remote-form-dialog:invalid']) {
            load(name);
            expect(document.querySelectorAll('[data-vault-reveal-button]')).toHaveLength(1);
        }
    });

    it('ignores events of other dialogs and dialogs without the fragment', async () => {
        const mod = await boot();
        document.body.insertAdjacentHTML('beforeend', '<dialog id="other" open><p>x</p></dialog>');
        document.getElementById('other')?.dispatchEvent(new CustomEvent('nowo-ui:remote-form:loaded', { bubbles: true }));
        document.dispatchEvent(new CustomEvent('nowo-ui:remote-form:loaded'));
        expect(document.querySelectorAll('[data-vault-reveal-button]')).toHaveLength(0);
        expect(mod.bindItemDialogContent(document.getElementById('vault-item-dialog') as HTMLElement)).toBe(false);
    });

    it('wipes the revealed value on close before the body is emptied, and drops the listeners', async () => {
        await boot();
        const content = load();
        const dialog = document.getElementById('vault-item-dialog') as HTMLDialogElement;
        const input = content.querySelector('input[data-vault-secret-field]') as HTMLInputElement;
        (content.querySelector('[data-vault-reveal-button="password"]') as HTMLButtonElement).click();
        await flush();
        expect(input.value).toBe(VALUE);

        // UiKit's session empties the body in its own close listener on the dialog (target phase, after capture).
        let seenOnClose: string | null = null;
        dialog.addEventListener('close', () => {
            seenOnClose = input.value;
            (dialog.querySelector('[data-nowo-ui-dialog-body]') as HTMLElement).replaceChildren();
            dialog.dispatchEvent(new CustomEvent('nowo-ui:remote-form:closed', { bubbles: true }));
        });
        dialog.close();
        expect(seenOnClose).toBe('');
        expect(input.value).toBe('');
        expect(content.hasAttribute('data-vault-reveal-bound')).toBe(false);
    });

    it('releases on the closed event alone too', async () => {
        const mod = await boot();
        const content = load();
        const dialog = document.getElementById('vault-item-dialog') as HTMLDialogElement;
        dialog.dispatchEvent(new CustomEvent('nowo-ui:remote-form:closed', { bubbles: true }));
        expect(content.hasAttribute('data-vault-reveal-bound')).toBe(false);
        mod.releaseItemDialog(dialog);
    });

    it('closes the type chooser once the item dialog loaded and keeps focus in the item dialog', async () => {
        vi.useFakeTimers();
        await boot();
        const chooser = document.getElementById('vault-new-item-dialog') as HTMLDialogElement;
        const opener = chooser.querySelector('a') as HTMLAnchorElement;
        opener.addEventListener('click', (event) => event.preventDefault());
        opener.click();
        expect(chooser.open).toBe(true);

        const content = load();
        const title = content.querySelector('input[name="vault_item_form[password]"]') as HTMLInputElement;
        title.focus();
        // The chooser's own focus return (UiKit) would move focus back to its opener: undone.
        chooser.addEventListener('close', () => opener.focus());
        expect(chooser.open).toBe(false);
        vi.runAllTimers();
        expect(document.activeElement).toBe(title);
    });

    it('leaves the chooser alone when the load failed or UiKit already closed it', async () => {
        const mod = await boot();
        const chooser = document.getElementById('vault-new-item-dialog') as HTMLDialogElement;
        const opener = chooser.querySelector('a') as HTMLAnchorElement;
        opener.addEventListener('click', (event) => event.preventDefault());

        opener.click();
        document.getElementById('vault-item-dialog')?.dispatchEvent(new CustomEvent('nowo-ui:remote-form:failed', { bubbles: true }));
        load();
        expect(chooser.open).toBe(true);

        opener.click();
        chooser.removeAttribute('open');
        load();
        expect(chooser.open).toBe(false);
        mod.closeChooserAfterLoad();

        // An opener outside the chooser is not remembered.
        document.body.insertAdjacentHTML('beforeend', '<a href="#" id="row" data-vault-item-dialog-opener="edit">Edit</a>');
        chooser.setAttribute('open', '');
        (document.getElementById('row') as HTMLAnchorElement).click();
        load();
        expect(chooser.open).toBe(true);
    });
});
