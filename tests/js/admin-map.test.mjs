import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { setImmediate } from 'node:timers/promises';

const source = readFileSync(new URL('../../public/js/admin.js', import.meta.url), 'utf8');

// Only DOM/Leaflet/network boundaries are doubled; dashboard functions run unchanged.
class Element {
    constructor(tagName = 'div') {
        this.tagName = tagName;
        this.dataset = {};
        this.style = {};
        this.children = [];
        this.listeners = new Map();
        this.value = '';
        this.classes = new Set();
        this.classList = {
            add: name => this.classes.add(name),
            remove: name => this.classes.delete(name),
            contains: name => this.classes.has(name),
            toggle: (name, enabled) => enabled ? this.classes.add(name) : this.classes.delete(name),
        };
    }

    set textContent(value) {
        this.textWrites = (this.textWrites ?? 0) + 1;
        this.text = String(value);
        this.html = undefined;
        this.children = [];
    }

    get textContent() { return this.text ?? ''; }
    set innerHTML(value) { this.html = value; }
    get innerHTML() {
        return this.html ?? this.textContent.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    }
    addEventListener(type, callback) {
        this.listeners.set(type, [...(this.listeners.get(type) ?? []), callback]);
    }
    emit(type, event = {}) {
        for (const callback of this.listeners.get(type) ?? []) callback(event);
    }
    appendChild(child) { this.children.push(child); return child; }
    append(...children) { this.children.push(...children); }
    insertBefore(child, reference) {
        const index = this.children.indexOf(reference);
        assert.notEqual(index, -1, 'stylesheet override anchor must exist');
        this.children.splice(index, 0, child);
    }
    querySelector() { return null; }
    querySelectorAll() { return []; }
}

async function dashboard({ hasMap = true, tileFailureOnAdd = false, holdFetch = false } = {}) {
    const nodes = Object.fromEntries([
        'incidentMap', 'mapTileStatus', 'adminStyles', 'alertsGrid', 'historyGrid', 'activityLog',
        'activeCount', 'respondersCount', 'resolvedCount', 'avgResponseTime', 'facility',
    ].map(id => [id, new Element()]));
    nodes.facility.value = 'all';
    nodes.incidentMap.dataset.tileUrl = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
    if (!hasMap) delete nodes.incidentMap;
    const tab = new Element();
    tab.dataset.tab = 'dashboard';
    const content = new Element();
    content.id = 'dashboardTab';
    const document = new Element();
    document.head = new Element('head');
    document.head.appendChild(nodes.adminStyles);
    document.body = new Element('body');
    document.getElementById = id => nodes[id] ?? null;
    document.createElement = tag => new Element(tag);
    document.querySelectorAll = selector => ({
        '.nav-tab': [tab], '.tab-content': [content],
    })[selector] ?? [];
    document.querySelector = selector => selector === 'meta[name="csrf-token"]'
        ? { content: 'test-csrf' }
        : document.body.children.find(child => selector === '.toast' && child.className === 'toast') ?? null;

    const payload = {
        data: [{
            id: 7, facility: 'MCC MAIN', type: 'Medical', location: 'Test location',
            details: 'Harmless test incident details', status: 'active',
            latitude: 15.241652673917553, longitude: 120.56758437427484,
            location_source: 'manual_pin', location_accuracy: null,
            created_at: '2026-11-17T00:00:00Z', resolved_at: null, response_seconds: null,
        }],
        history: [],
        stats: { active: 1, responding: 0, resolved_today: 0, avg_response_seconds: null },
    };
    document.hidden = false;
    const requests = [];
    const deferred = [];
    const intervals = [];
    const warnings = [];
    let nextIntervalId = 1;
    const respond = (body, { ok = true, status = 200 } = {}) => ({
        ok,
        status,
        json: async () => body,
    });
    const context = vm.createContext({
        document, window: {}, console: { warn: (...args) => warnings.push(args) },
        setTimeout: () => 1,
        setInterval: (callback, ms) => {
            const timer = { id: nextIntervalId++, callback, ms };
            intervals.push(timer);
            return timer.id;
        },
        clearInterval: id => {
            const index = intervals.findIndex(timer => timer.id === id);
            if (index !== -1) intervals.splice(index, 1);
        },
        fetch: async (url, options) => {
            requests.push({ url, options });
            if (holdFetch) {
                return new Promise(resolve => deferred.push({ url, options, resolve }));
            }
            return respond(options?.method === 'PATCH' ? {} : payload);
        },
    });
    vm.runInContext(source, context, { filename: 'admin.js' });
    document.emit('DOMContentLoaded');
    await setImmediate();

    const maps = [];
    const tiles = [];
    const markers = [];
    function provideLeaflet() {
        context.window.L = {
            map: (container, options) => {
                assert.equal(container.textContent, '', 'remove only owned fallback before creating map');
                const map = {
                    container, options, invalidations: 0,
                    setView(center, zoom) { this.center = center; this.zoom = zoom; return this; },
                    invalidateSize() { this.invalidations++; },
                    getZoom() { return this.zoom; },
                };
                maps.push(map);
                return map;
            },
            tileLayer: (url, options) => {
                const layer = {
                    url, options, listeners: new Map(),
                    on(types, callback) {
                        for (const type of types.split(' ')) {
                            this.listeners.set(type, [...(this.listeners.get(type) ?? []), callback]);
                        }
                        return this;
                    },
                    fire(type, event = {}) {
                        for (const callback of this.listeners.get(type) ?? []) callback(event);
                        return this;
                    },
                    addTo(map) {
                        this.map = map;
                        if (tileFailureOnAdd) {
                            const tile = {};
                            this.fire('tileloadstart', { tile });
                            this.fire('tileerror', { tile, error: new Error('private diagnostic') });
                        }
                        return this;
                    },
                };
                tiles.push(layer);
                return layer;
            },
            divIcon: options => options,
            marker: (coordinates, options) => {
                const marker = {
                    coordinates, options,
                    addTo(map) { this.map = map; return this; },
                    on() { return this; },
                    bindPopup(popup) { this.popup = popup; return this; },
                    setPopupContent(popup) { this.popup = popup; },
                    setLatLng(value) { this.coordinates = value; },
                    setIcon(value) { this.options.icon = value; },
                    remove() { this.removed = true; },
                };
                markers.push(marker);
                return marker;
            },
        };
    }
    function assets() {
        const found = document.head.children.filter(el => (el.href || el.src || '').startsWith('https://unpkg.com/leaflet@1.9.4/'));
        assert.equal(found.length, 2, 'load both optional assets dynamically, once');
        return {
            css: found.find(el => el.tagName === 'link'),
            js: found.find(el => el.tagName === 'script'),
        };
    }
    async function complete(asset, result = 'load') {
        if (asset.tagName === 'script' && result === 'load') provideLeaflet();
        asset.emit(result);
        await setImmediate();
    }
    return {
        nodes, document, tab, content, context, requests, deferred, intervals, warnings,
        payload, maps, tiles, markers, assets, complete, respond,
        refresh: () => context.refresh(),
    };
}

function assertCoreUsable(h) {
    assert.match(h.nodes.alertsGrid.innerHTML, /Harmless test incident details/);
    assert.match(h.nodes.alertsGrid.innerHTML, /Test location/);
    assert.match(h.nodes.alertsGrid.innerHTML, /<article/);
    assert.match(h.nodes.alertsGrid.innerHTML, /data-next-status/);
    assert.equal(h.nodes.activeCount.textContent, '1');
    assert.equal(h.nodes.alertsGrid.listeners.get('click').length, 1);
    assert.equal(h.intervals.length, 1);
    assert.equal(h.intervals[0].ms, 5000);
    h.tab.emit('click');
    assert.equal(h.content.style.display, 'block');
    assert.equal(h.warnings.length, 0);
}

test('a second alert poll cannot start while the first is pending', async () => {
    const h = await dashboard({ holdFetch: true });
    assert.equal(h.requests.length, 1);
    assert.equal(h.requests[0].url, '/admin/alerts');

    h.intervals[0].callback();
    h.intervals[0].callback();
    h.context.refresh();
    await setImmediate();

    assert.equal(h.requests.length, 1, 'overlapping polls must be skipped');

    h.deferred[0].resolve(h.respond(h.payload));
    await setImmediate();
});

test('polling resumes after success and still renders new alerts', async () => {
    const h = await dashboard({ holdFetch: true });
    h.deferred.shift().resolve(h.respond(h.payload));
    await setImmediate();

    h.payload.data[0].location = 'Latest test location';
    h.intervals[0].callback();
    assert.equal(h.requests.length, 2, 'the next timer tick starts a new poll');
    h.deferred.shift().resolve(h.respond(h.payload));
    await setImmediate();

    assert.match(h.nodes.alertsGrid.innerHTML, /Latest test location/);
    assert.equal(h.nodes.activeCount.textContent, '1');
});

test('polling resumes after failure and keeps the error feedback', async () => {
    const h = await dashboard({ holdFetch: true });
    h.deferred.shift().resolve(h.respond({}, { ok: false, status: 500 }));
    await setImmediate();

    assert.match(h.document.querySelector('.toast').textContent, /Could not reach the server/);

    h.intervals[0].callback();
    assert.equal(h.requests.length, 2, 'a failed poll must not stop future polls');
    h.deferred.shift().resolve(h.respond(h.payload));
    await setImmediate();

    assert.equal(h.nodes.activeCount.textContent, '1');
});

test('polling pauses while hidden and resumes with a single timer', async () => {
    const h = await dashboard();
    assert.equal(h.intervals.length, 1);

    h.document.hidden = true;
    h.document.emit('visibilitychange');
    h.document.emit('visibilitychange');
    assert.equal(h.intervals.length, 0);

    h.document.hidden = false;
    h.document.emit('visibilitychange');
    h.document.emit('visibilitychange');
    assert.equal(h.intervals.length, 1, 'resuming must not duplicate the polling timer');
    assert.equal(h.intervals[0].ms, 5000);
});

test('core dashboard starts while both optional Leaflet assets are pending', async () => {
    const h = await dashboard();
    assertCoreUsable(h);
    const { css, js } = h.assets();
    assert.equal(js.async, true);
    assert.equal(css.rel, 'stylesheet');
    assert.ok(h.document.head.children.indexOf(css) < h.document.head.children.indexOf(h.nodes.adminStyles));
    assert.equal(h.maps.length, 0);
    assert.match(h.nodes.incidentMap.textContent, /loading/i);
});

for (const first of ['css', 'js']) {
    test(`core remains usable when only Leaflet ${first} has loaded`, async () => {
        const h = await dashboard();
        await h.complete(h.assets()[first]);
        await h.refresh();
        assertCoreUsable(h);
        assert.equal(h.maps.length, 0, 'do not create a map without both assets');
    });

    test(`Leaflet ${first} failure is map-only and does not retry assets`, async () => {
        const h = await dashboard();
        const assets = h.assets();
        await h.complete(assets[first], 'error');
        await h.complete(assets[first === 'css' ? 'js' : 'css']);
        await h.refresh();
        await h.refresh();
        assertCoreUsable(h);
        assert.equal(h.maps.length, 0);
        assert.match(h.nodes.incidentMap.textContent, /Map unavailable/);
        assert.ok(h.nodes.incidentMap.classList.contains('map-unavailable'));
        assert.equal(h.nodes.mapTileStatus.textContent, '', 'CDN fallback must not compete with tile status');
        assert.equal(h.assets()[first], assets[first]);

        await h.context.updateStatus(7, 'acknowledged');
        const patch = h.requests.find(request => request.options.method === 'PATCH');
        assert.equal(patch.url, '/admin/alerts/7/status');
        assert.equal(patch.options.headers['X-CSRF-TOKEN'], 'test-csrf');
        assert.equal(patch.options.body, '{"status":"acknowledged"}');
        assertCoreUsable(h);
    });

    test(`late assets (${first} first) create one map using the latest alert data`, async () => {
        const h = await dashboard();
        const assets = h.assets();
        await h.complete(assets[first]);
        await h.complete(assets[first === 'css' ? 'js' : 'css']);
        h.payload.data[0].location = 'Updated test location';
        await h.refresh();
        await h.refresh();
        assert.equal(h.maps.length, 1);
        assert.equal(h.tiles.length, 1);
        assert.equal(h.markers.length, 1);
        assert.equal(JSON.stringify(h.maps[0].center), '[15.241652673917553,120.56758437427484]');
        assert.equal(h.maps[0].zoom, 16);
        assert.equal(h.maps[0].options.scrollWheelZoom, false);
        assert.equal(h.tiles[0].url, 'https://tile.openstreetmap.org/{z}/{x}/{y}.png');
        assert.match(h.tiles[0].options.attribution, /OpenStreetMap/);
        assert.equal(h.tiles[0].options.maxZoom, 19);
        assert.equal(h.nodes.incidentMap.dataset.mapFallback, undefined);
        assert.equal(h.nodes.incidentMap.classList.contains('map-unavailable'), false);
        assert.match(h.nodes.alertsGrid.innerHTML, /Updated test location/);
        h.tab.emit('click');
        assert.equal(h.maps[0].invalidations, 1);
        assert.equal(h.intervals.length, 1);
        assert.equal(h.warnings.length, 0);
    });
}

test('a script load without window.L still leaves a graceful map fallback', async () => {
    const h = await dashboard();
    const assets = h.assets();
    assets.js.emit('load');
    await h.complete(assets.css);
    await h.refresh();
    assertCoreUsable(h);
    assert.equal(h.maps.length, 0);
    assert.match(h.nodes.incidentMap.textContent, /Map unavailable/);
});

test('missing map container does not block dashboard startup or request map assets', async () => {
    const h = await dashboard({ hasMap: false });
    assertCoreUsable(h);
    assert.equal(h.maps.length, 0);
    assert.equal(h.document.head.children.length, 1);
});

async function readyDashboard(options) {
    const h = await dashboard(options);
    const assets = h.assets();
    await h.complete(assets.js);
    await h.complete(assets.css);
    await h.refresh();
    return h;
}

test('normal and pending tiles leave tile status empty without duplicate subscriptions', async () => {
    const h = await readyDashboard();
    const layer = h.tiles[0];
    const tile = {};
    layer.fire('tileloadstart', { tile });
    assert.equal(h.nodes.mapTileStatus.textContent, '');
    layer.fire('tileload', { tile }).fire('load');
    await h.refresh();
    await h.refresh();
    assert.equal(h.nodes.mapTileStatus.textContent, '');
    for (const type of ['tileloadstart', 'tileerror', 'tileload', 'tileunload', 'tileabort']) {
        assert.equal(layer.listeners.get(type)?.length, 1, `${type} must be attached once`);
    }
    assert.equal(h.maps.length, 1);
    assert.equal(h.tiles.length, 1);
    assert.equal(h.markers.length, 1);
    assertCoreUsable(h);
});

test('multiple tile errors produce one map-only message without raw diagnostics', async () => {
    const h = await readyDashboard();
    const layer = h.tiles[0];
    const a = {}, b = {};
    layer.fire('tileloadstart', { tile: a }).fire('tileloadstart', { tile: b });
    layer.fire('tileerror', { tile: a, error: new Error('https://private.invalid/?key=secret') });
    const status = h.nodes.mapTileStatus;
    assert.match(status.textContent, /map tiles.*could not load/i);
    assert.match(status.textContent, /Alert information remains accessible/);
    assert.doesNotMatch(status.textContent, /secret|private\.invalid|Error|stack/);
    const writes = status.textWrites;
    layer.fire('tileerror', { tile: a }).fire('tileerror', { tile: b }).fire('load');
    assert.equal(status.textWrites, writes, 'do not repeatedly announce the same warning');
    assert.equal(h.nodes.incidentMap.dataset.mapFallback, undefined);
    assertCoreUsable(h);

    await h.context.updateStatus(7, 'acknowledged');
    const patch = h.requests.find(request => request.options.method === 'PATCH');
    assert.equal(patch.url, '/admin/alerts/7/status');
    assert.equal(patch.options.headers['X-CSRF-TOKEN'], 'test-csrf');
    assert.equal(patch.options.body, '{"status":"acknowledged"}');
    assert.match(status.textContent, /could not load/);
    assert.equal(h.markers[0].removed, undefined);
    assertCoreUsable(h);
});

test('success cannot clear another failed or pending tile and later failure can recur', async () => {
    const h = await readyDashboard();
    const layer = h.tiles[0];
    const a = {}, b = {}, pending = {};
    for (const tile of [a, b, pending]) layer.fire('tileloadstart', { tile });
    layer.fire('tileerror', { tile: a }).fire('tileerror', { tile: b }).fire('load');
    layer.fire('tileload', { tile: a });
    assert.match(h.nodes.mapTileStatus.textContent, /could not load/);
    layer.fire('tileload', { tile: b }).fire('load');
    assert.match(h.nodes.mapTileStatus.textContent, /could not load/, 'pending sibling is not recovery');
    layer.fire('tileload', { tile: pending });
    assert.equal(h.nodes.mapTileStatus.textContent, '');
    layer.fire('tileloadstart', { tile: b }).fire('tileerror', { tile: b });
    assert.match(h.nodes.mapTileStatus.textContent, /could not load/);
    layer.fire('tileload', { tile: a }).fire('load');
    assert.match(h.nodes.mapTileStatus.textContent, /could not load/);
});

for (const removal of ['tileunload', 'tileabort']) {
    test(`${removal} removes obsolete tiles without stale-event resurrection`, async () => {
        const h = await readyDashboard();
        const layer = h.tiles[0];
        const old = {}, replacement = {};
        // Deliberately share coordinates: lifetime is defined by the image element.
        const coords = { x: 1, y: 1, z: 16 };
        layer.fire('tileloadstart', { tile: old, coords }).fire('tileerror', { tile: old, coords });
        layer.fire('tileloadstart', { tile: replacement, coords });
        layer.fire(removal, { tile: old, coords });
        assert.match(h.nodes.mapTileStatus.textContent, /could not load/);
        layer.fire('tileload', { tile: old, coords });
        assert.match(h.nodes.mapTileStatus.textContent, /could not load/);
        layer.fire('tileload', { tile: replacement, coords });
        assert.equal(h.nodes.mapTileStatus.textContent, '');
        layer.fire('tileerror', { tile: old, coords });
        assert.equal(h.nodes.mapTileStatus.textContent, '');
    });
}

test('empty or failed-only completion is not recovery but a clean replacement is', async () => {
    const h = await readyDashboard();
    const layer = h.tiles[0];
    const old = {}, fresh = {};
    layer.fire('tileloadstart', { tile: old }).fire('tileerror', { tile: old }).fire('load');
    assert.match(h.nodes.mapTileStatus.textContent, /could not load/);
    layer.fire('tileunload', { tile: old }).fire('load');
    assert.match(h.nodes.mapTileStatus.textContent, /could not load/);
    layer.fire('loading').fire('tileloadstart', { tile: fresh });
    assert.match(h.nodes.mapTileStatus.textContent, /could not load/);
    layer.fire('tileload', { tile: fresh }).fire('load');
    assert.equal(h.nodes.mapTileStatus.textContent, '');
});

test('tile handlers are present before layer addTo can report an initial error', async () => {
    const h = await readyDashboard({ tileFailureOnAdd: true });
    assert.match(h.nodes.mapTileStatus.textContent, /could not load/);
    assert.equal(h.nodes.incidentMap.dataset.mapFallback, undefined);
    assert.equal(h.markers.length, 1);
    assertCoreUsable(h);
});
