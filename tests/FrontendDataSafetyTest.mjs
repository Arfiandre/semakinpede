import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';
import { transformWithOxc } from 'vite';

let moduleSequence = 0;

async function moduleUrl(path, imports = {}) {
    const source = await readFile(new URL(`../resources/js/${path}`, import.meta.url), 'utf8');
    let { code } = await transformWithOxc(source, path);
    for (const [alias, target] of Object.entries(imports)) {
        code = code.replaceAll(JSON.stringify(alias), JSON.stringify(target));
    }
    return `data:text/javascript;base64,${Buffer.from(code).toString('base64')}#${moduleSequence++}`;
}

function memoryStorage() {
    const items = new Map();
    return {
        getItem: (key) => items.get(key) ?? null,
        setItem: (key, value) => items.set(key, String(value)),
        removeItem: (key) => items.delete(key),
    };
}

function browserStorage() {
    const tables = new Map();
    const database = {
        transaction(name) {
            if (!tables.has(name)) {
                tables.set(name, new Map());
            }
            const table = tables.get(name);
            const transaction = {
                objectStore: () => ({
                    put(value) {
                        table.set(value.id, structuredClone(value));
                    },
                    getAll() {
                        const request = { result: [...table.values()] };
                        queueMicrotask(() => request.onsuccess?.());
                        return request;
                    },
                    get(id) {
                        const request = { result: table.get(id) };
                        queueMicrotask(() => request.onsuccess?.());
                        return request;
                    },
                }),
            };
            setImmediate(() => transaction.oncomplete?.());
            return transaction;
        },
    };
    globalThis.localStorage = memoryStorage();
    globalThis.sessionStorage = memoryStorage();
    globalThis.window = {
        indexedDB: {
            open() {
                const request = { result: database };
                queueMicrotask(() => request.onsuccess());
                return request;
            },
        },
        dispatchEvent() {},
    };
    return tables;
}

const lead = {
    id: 'lead-original',
    name: 'Peserta',
    contactType: 'wa',
    contact: '081234567890',
    level: 'Pemula',
    source: 'event',
    eventId: 'event-a',
    timestamp: '2026-10-22T01:00:00Z',
};

test('a rejected server submission never creates a local successful lead', async () => {
    const tables = browserStorage();
    window.axios = { post: async () => { throw new Error('server unavailable'); } };
    const database = await import(await moduleUrl('lib/db.ts'));

    await assert.rejects(database.insertLeadDB(lead), /server unavailable/);
    assert.equal(tables.has('leads'), false);
});

test('a saved submission caches the canonical server id', async () => {
    const tables = browserStorage();
    window.axios = { post: async () => ({ data: { lead: { id: 'lead-server' } } }) };
    const database = await import(await moduleUrl('lib/db.ts'));

    await database.insertLeadDB(lead);
    assert.equal(tables.get('leads').has('lead-server'), true);
    assert.equal(tables.get('leads').has('lead-original'), false);
});

test('migrating browser storage and importing a local snapshot never replay leads to the server', async () => {
    const tables = browserStorage();
    let posts = 0;
    window.axios = { post: async () => { posts++; } };
    localStorage.setItem('kfi_leads', JSON.stringify([lead]));
    const database = await import(await moduleUrl('lib/db.ts'));

    await database.syncStorageWithIndexedDB();
    assert.equal(await database.importFullDatabase({ tables: { leads: [lead] } }), true);
    assert.equal(posts, 0);
    assert.equal(tables.get('leads').size, 1);
});

test('deduplication preserves distinct full contacts and participants sharing a demo account', async () => {
    const database = await import(await moduleUrl('lib/db.ts'));
    const leads = [
        { ...lead, id: 'a', contact: '081234567890', demoAccountNumber: '123456' },
        { ...lead, id: 'b', contact: '089234567890', demoAccountNumber: '123456' },
        { ...lead, id: 'c', eventId: 'event-b', demoAccountNumber: '123456' },
    ];
    assert.equal(database.deduplicateDBLeads(leads).length, 3);
    assert.equal(database.deduplicateDBLeads([lead, { ...lead, id: 'other', contact: '+62 812 3456 7890' }]).length, 1);
});

test('an authoritative empty event cache stays empty and legacy event data is preserved', async () => {
    browserStorage();
    const databaseUrl = await moduleUrl('lib/db.ts');
    const events = await import(await moduleUrl('lib/eventStorage.ts', { '@/lib/db': databaseUrl }));
    const legacy = JSON.stringify([{ id: 'legacy-event', title: 'Existing event' }]);
    localStorage.setItem('kfi_events_v3', legacy);
    localStorage.setItem(events.EVENT_STORAGE_KEY, '[]');

    assert.deepEqual(events.getStoredEvents(), []);
    assert.equal(localStorage.getItem('kfi_events_v3'), legacy);
    localStorage.removeItem(events.EVENT_STORAGE_KEY);
    assert.equal(events.getStoredEvents()[0].id, 'legacy-event');
});

test('network failures cannot authenticate from cached browser credentials', async () => {
    browserStorage();
    window.axios = { post: async () => { throw new Error('offline'); } };
    const auth = await import(await moduleUrl('lib/authStorage.ts'));
    localStorage.setItem(auth.AUTH_SECURITY_KEY, JSON.stringify({ username: 'cached-user', passwordHash: 'cached-hash' }));

    assert.equal((await auth.authenticateSuperadmin('cached-user', 'anything', false)).success, false);
    assert.equal(auth.getActiveSession(), null);
});

test('server-confirmed login creates only a session hint and no password hash', async () => {
    browserStorage();
    window.axios = { post: async () => ({ data: { success: true, user: { username: 'server-user' } } }) };
    const auth = await import(await moduleUrl('lib/authStorage.ts'));

    assert.equal((await auth.authenticateSuperadmin('server-user', 'private-password', false)).success, true);
    assert.equal(auth.getActiveSession().username, 'server-user');
    const stored = localStorage.getItem(auth.AUTH_SECURITY_KEY);
    assert.equal(stored.includes('private-password'), false);
    assert.equal(JSON.parse(stored).passwordHash, '');
});

test('password change failures preserve the existing session username', async () => {
    browserStorage();
    const auth = await import(await moduleUrl('lib/authStorage.ts'));
    auth.createAdminSession('existing-user');
    window.axios = { post: async () => { throw new Error('rejected'); } };

    const result = await auth.changeSuperadminPassword('old-password', 'new-password', 'new-user');
    assert.equal(result.success, false);
    assert.equal(auth.getActiveSession().username, 'existing-user');
});

test('an authoritative empty server list never reads stale browser or initial data', async (context) => {
    context.mock.method(globalThis, 'fetch', async () => ({ ok: true, json: async () => [] }));
    const database = await import(await moduleUrl('lib/db.ts'));

    const loaded = await database.loadAuthoritativeLeads('/api/leads', async () => {
        assert.fail('A successful server response must not read fallback data.');
    });
    assert.deepEqual(loaded, []);
});

test('server participant records replace stale data and preserve email and evidence URLs', async (context) => {
    context.mock.method(globalThis, 'fetch', async () => ({
        ok: true,
        json: async () => [{
            ...lead,
            id: 'server-record',
            email: 'peserta@example.com',
            screenshot_real_account: '/api/participants/server-record/evidence/real-account',
        }],
    }));
    const database = await import(await moduleUrl('lib/db.ts'));

    const loaded = await database.loadAuthoritativeLeads('/api/participants', async () => {
        assert.fail('Stale cached participants must not merge into server data.');
    });
    assert.deepEqual(loaded.map((participant) => participant.id), ['server-record']);
    assert.equal(loaded[0].email, 'peserta@example.com');
    assert.equal(loaded[0].screenshotRealAccount, '/api/participants/server-record/evidence/real-account');
});

test('offline refresh can preserve an already resolved empty list', async (context) => {
    context.mock.method(globalThis, 'fetch', async () => { throw new Error('offline'); });
    const database = await import(await moduleUrl('lib/db.ts'));

    const loaded = await database.loadAuthoritativeLeads('/api/participants', async () => []);
    assert.deepEqual(loaded, []);
});

test('rejected deletion leaves the browser cache intact', async (context) => {
    const tables = browserStorage();
    window.axios = { post: async () => ({ data: { lead: { id: lead.id } } }) };
    const database = await import(await moduleUrl('lib/db.ts'));
    await database.insertLeadDB(lead);
    window.axios = undefined;
    globalThis.document = { querySelector: () => null };
    context.mock.method(globalThis, 'fetch', async () => ({ ok: false, status: 500 }));

    await assert.rejects(database.deleteServerLeads(lead.id), /belum menghapus/);
    assert.equal(tables.get('leads').has(lead.id), true);
});

test('updateFavicon and site settings synchronization update browser tab bar icon', async () => {
    browserStorage();
    const links = [];
    globalThis.document = {
        querySelectorAll: (selector) => links.filter((l) => selector.includes(l.rel)),
        querySelector: (selector) => links.find((l) => selector.includes(l.rel)) ?? null,
        createElement: (tag) => {
            const el = { tag, rel: '', href: '', id: '' };
            return el;
        },
        head: {
            appendChild: (el) => {
                links.push(el);
            },
        },
    };

    const databaseUrl = await moduleUrl('lib/db.ts');
    const settingsModule = await import(await moduleUrl('lib/siteSettingsStorage.ts', { '@/lib/db': databaseUrl }));

    // Initial state: default icon
    settingsModule.updateFavicon('');
    assert.equal(links.some((l) => l.href === '/favicon.ico'), true);

    // Sync from server with custom logo
    const customLogo = 'data:image/png;base64,customIconData';
    settingsModule.syncSiteSettingsFromServer({ logo_url: customLogo });
    assert.equal(links.every((l) => l.href === customLogo), true);

    // Get site settings returns active logo
    const active = settingsModule.getSiteSettings();
    assert.equal(active.logoUrl, customLogo);
});

test('xlsxExporter generates a valid OpenXML spreadsheet buffer with correct zip signature', async () => {
    const exporter = await import(await moduleUrl('lib/xlsxExporter.ts'));
    const headers = ['No', 'Nama Peserta', 'Sumber Medsos'];
    const rows = [
        [1, 'Budi Santoso', 'Instagram'],
        [2, 'Siti Rahma', 'Telegram'],
    ];
    const bytes = exporter.generateXlsx({
        sheetName: 'Partisipan Kegiatan',
        headers,
        rows,
        colWidths: [6, 24, 16],
    });

    assert.ok(bytes instanceof Uint8Array);
    assert.ok(bytes.length > 500);

    // Verify ZIP magic header: PK\x03\x04 (0x50, 0x4B, 0x03, 0x04)
    assert.equal(bytes[0], 0x50);
    assert.equal(bytes[1], 0x4B);
    assert.equal(bytes[2], 0x03);
    assert.equal(bytes[3], 0x04);

    // Verify column letters helper
    assert.equal(exporter.getColumnLetter(0), 'A');
    assert.equal(exporter.getColumnLetter(25), 'Z');
    assert.equal(exporter.getColumnLetter(26), 'AA');

    // Verify XML escaping helper
    assert.equal(exporter.escapeXml('<Hello & World>'), '&lt;Hello &amp; World&gt;');
});

test('invitation keeps the introductory name inline and preserves line breaks in guest names and links', async () => {
    const html = await readFile(new URL('../resources/views/undangan/the_next_market_opportunity.html', import.meta.url), 'utf8');
    const invitationScript = [...html.matchAll(/<script\b[^>]*>([\s\S]*?)<\/script>/g)]
        .find(([, script]) => script.includes('function updateInvitationPersonalization'))[1];
    const name = { textContent: '' };
    const inlineName = { textContent: '' };
    const confirmation = { textContent: '' };
    const preview = { textContent: '' };
    const document = {
        readyState: 'loading',
        addEventListener() {},
        getElementById(id) {
            return {
                'guest-display-name': name,
                'guest-inline-name': inlineName,
                'confirm-guest-name': confirmation,
                'modal-share-url': preview,
            }[id] ?? null;
        },
    };
    const window = {
        location: new URL('https://example.com/undangan?to=Budi%20%26%20Ani%0ACitra'),
        open(url) { this.whatsAppUrl = url; },
    };

    runInNewContext(`${invitationScript}
        window.renderInvitation = () => updateInvitationPersonalization(resolveInitialSlugFromUrl(), false);
        copyTextToClipboard = url => { window.copiedUrl = url; };
    `, { document, window, URL, URLSearchParams });
    window.renderInvitation();
    window.copyInviteLink();
    window.shareToWhatsApp();

    assert.equal(name.textContent, 'Budi & Ani\nCitra');
    assert.equal(inlineName.textContent, 'Budi & Ani Citra');
    assert.equal(confirmation.textContent, 'Bapak/Ibu Budi & Ani\nCitra');
    const copiedUrl = new URL(window.copiedUrl);
    assert.equal(copiedUrl.origin, window.location.origin);
    assert.equal(copiedUrl.pathname, '/undangan');
    assert.equal(copiedUrl.searchParams.get('to'), 'Budi & Ani\nCitra');
    assert.equal(preview.textContent, window.copiedUrl);
    assert.ok(new URL(window.whatsAppUrl).searchParams.get('text').endsWith(window.copiedUrl));

    window.location.search = '?to=pak-budi%0A%26%20Ani';
    window.renderInvitation();
    assert.equal(name.textContent, 'Budi\n& Ani');
    assert.equal(inlineName.textContent, 'Bapak Budi & Ani');

    window.location.search = '?to=Dr.-Ani';
    window.renderInvitation();
    assert.equal(inlineName.textContent, 'Dr. Ani');

    window.location.search = '?to=%20Lisda%0A%26%20Delvin';
    window.renderInvitation();
    window.copyInviteLink();
    assert.equal(name.textContent, 'Lisda\n& Delvin');
    assert.equal(inlineName.textContent, 'Lisda & Delvin');
    assert.equal(new URL(window.copiedUrl).searchParams.get('to'), ' Lisda\n& Delvin');
});
