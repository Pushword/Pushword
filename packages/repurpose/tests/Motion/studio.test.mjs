import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {test} from 'node:test';

const source = readFileSync(new URL('../../src/Resources/public/repurpose.js', import.meta.url), 'utf8');
const origin = 'https://example.test';
const messages = {
  audioInvalid: 'Choose audio',
  canvasSlide: 'Slide',
  canvasTextLabel: 'New text',
  effectInherit: 'Inherit deck',
  effectInherited: 'Inherit — %effect%',
  exportFailed: 'Export failed',
  exportSvg: 'Export .svg',
  exportVideo: 'Slideshow .mp4',
  exportZip: 'Export .zip',
  ffmpegRequired: 'ffmpeg required',
  fields: {background: 'Background effect', bg: 'Background', images: 'Image', media: 'File', palette: 'Colours', slides: 'Slides', text: 'Text', texts: 'Free text', title: 'Title', width: 'Width'},
  inSync: 'in sync',
  invalidJson: 'invalid JSON',
  issues: '%count% to fix',
  issuesNotSaved: '%count% to fix — not saved',
  newSlide: 'New slide',
  notSaved: 'Not saved',
  pin: 'Pin to Pinterest',
  previewFailed: 'preview failed',
  previewLive: 'preview live',
  rendering: 'rendering…',
  save: 'Save',
  saved: 'Saved ✓',
  standalone: 'Standalone',
  switchNetwork: 'Discard unsaved changes and switch to %network%?',
  videoInvalid: 'Choose a video',
  words: {'intro-outro': 'First and last slides', left: 'Left'},
};
function studio(config = {}, fetch, confirm, globals = {}) {
  let factory;
  const window = {location: {origin}, confirm, localStorage: globals.localStorage, innerWidth: globals.innerWidth, innerHeight: globals.innerHeight, RP_STUDIO: {
    spec: {slides: [{title: 'Test', images: [{}]}]},
    urls: {mediaIndex: '/admin/media', mediaUpload: '/admin/media/new'},
    messages,
    ...config,
  }, Alpine: {data: (_, value) => { factory = value; }}, addEventListener() {}, removeEventListener() {}};
  const context = {
    __stryker__: {activeMutant: process.env.__STRYKER_ACTIVE_MUTANT__},
    window, fetch, document: {addEventListener: (_, callback) => callback()}, ...globals,
  };
  new Function(...Object.keys(context), source)(...Object.values(context));
  return factory();
}
function selection(fileName, eventOrigin = origin) {
  return {origin: eventOrigin, data: {type: 'pw-media-picker-select', media: {fileName}}};
}

function recoveryStorage() {
  return {
    getItem(key) { return this[key] ?? null; },
    setItem(key, value) { this[key] = value; },
    removeItem(key) { delete this[key]; },
  };
}

function studioWithRecovery(localStorage, config, fetch, globals = {}) {
  let specChanged;
  const state = studio({recoveryKey: 'carousel:1:', urls: {save: '/save', draft: '/draft'}, ...config},
    fetch, undefined, {localStorage, setInterval() {}, setTimeout() {}, ...globals});
  state.$watch = (_, listener) => { specChanged = listener; };
  state.init();
  return {state, specChanged, editTitle(title) {
    state.spec.slides[0].title = title;
    specChanged();
  }};
}

test('a revision check detects another save while keeping the local draft intact', async () => {
  let current = '"1-1"';
  const requests = [];
  const state = studio({revision: current, urls: {revision: '/revision', save: '/save'}}, async url => {
    requests.push(url);
    return {ok: true, json: async () => ({revision: current})};
  });

  await state.checkRevision();
  assert.equal(state.syncState, '');
  state.spec.slides[0].title = 'Local edit';
  state.dirty = true;
  current = '"1-2"';
  await state.checkRevision();
  assert.equal(state.syncState, 'changed');
  assert.equal(state.revision, '"1-1"');
  assert.equal(state.spec.slides[0].title, 'Local edit');
  assert.equal(state.dirty, true);
  await state.save();
  assert.deepEqual(requests, ['/revision', '/revision'], 'a stale tab cannot submit another save');
});

const savedPreview = {
  revision: '"1-3"',
  spec: {slides: [{title: 'Latest headline'}, {title: 'Second'}]},
  slides: ['<svg>Latest headline</svg>', '<svg>Second</svg>'],
  video: null,
  warnings: [{path: 'slides[0]', message: 'Contrast warning'}],
};
const jsonResponse = (body) => ({ok: true, json: async () => body});

for (const view of ['visual', 'source']) {
  test(`an untouched ${view} editor adopts the saved revision and preview in place`, async () => {
    const storage = recoveryStorage();
    const requests = [];
    const {state, specChanged, editTitle} = studioWithRecovery(storage, {
      revision: '"1-1"', urls: {revision: '/revision', preview: '/preview'}, slides: ['<svg>Old</svg>'],
    }, async (url, options) => {
      requests.push(url);
      assert.deepEqual(options, {cache: 'no-store'});
      return jsonResponse(url === '/revision' ? {revision: '"1-2"'} : structuredClone(savedPreview));
    });
    state.view = view;
    state.$refs = {source: {value: '{"slides":[{"title":"Test"}]}'}};
    state.slidesOpen = [false];
    state.zoom = 1.5;

    await state.checkRevision();
    specChanged();
    assert.deepEqual(requests, ['/revision', '/preview']);
    assert.equal(state.revision, savedPreview.revision);
    assert.deepEqual(state.slides, savedPreview.slides);
    assert.deepEqual(state.warnings, savedPreview.warnings);
    assert.equal(state.spec.slides[0].title, 'Latest headline');
    assert.equal(state.view, view);
    assert.deepEqual(state.slidesOpen, [false, false]);
    assert.equal(state.zoom, 1.5);
    assert.equal(state.syncState, '');
    assert.equal(state.dirty, false);
    assert.equal(studioWithRecovery(storage).state.recovery, null);
    if (view === 'source') {
      assert.equal(JSON.parse(state.sourceText()).slides[0].title, 'Latest headline');
    } else {
      assert.equal(state.previewSlideIndex(1), 1);
      editTitle('Local after refresh');
      assert.equal(state.dirty, true);
      assert.equal(studioWithRecovery(storage).state.recovery.revision, savedPreview.revision);
    }
  });
}

test('a local edit started during the saved preview request is preserved', async () => {
  let acceptPreview;
  const {state, editTitle} = studioWithRecovery(recoveryStorage(), {
    revision: '"1-1"', urls: {revision: '/revision', preview: '/preview'},
  }, url => url === '/revision'
    ? jsonResponse({revision: '"1-2"'})
    : new Promise(resolve => { acceptPreview = resolve; }));

  const checking = state.checkRevision();
  await new Promise(setImmediate);
  editTitle('Typed while fetching');
  acceptPreview(jsonResponse(savedPreview));
  await checking;

  assert.equal(state.spec.slides[0].title, 'Typed while fetching');
  assert.equal(state.revision, '"1-1"');
  assert.equal(state.syncState, 'changed');
});

test('a remote refresh waits for source composition and supersedes a pending render', async () => {
  let acceptRender;
  const requests = [];
  const state = studio({
    revision: '"1-1"', urls: {revision: '/revision', preview: '/preview'},
  }, (url, options) => {
    requests.push(url);
    if (options.method === 'POST') return new Promise(resolve => { acceptRender = resolve; });
    return jsonResponse(url === '/revision' ? {revision: savedPreview.revision} : structuredClone(savedPreview));
  });
  state.view = 'source';
  state.$refs = {source: {value: '{"slides":[{"title":"Test"}]}'}};
  const rendering = state.preview();
  state.draftComposition(true);
  await state.checkRevision();
  assert.deepEqual(requests, ['/preview', '/revision']);
  assert.equal(state.revision, '"1-1"');
  state.draftComposition(false);

  await state.checkRevision();
  acceptRender(jsonResponse({slides: ['<svg>Stale</svg>']}));
  await rendering;
  assert.equal(state.revision, savedPreview.revision);
  assert.deepEqual(state.slides, savedPreview.slides);
});

test('deletion between the revision check and the saved preview is reported', async () => {
  const state = studio({revision: '"1-1"', urls: {revision: '/revision', preview: '/preview'}}, async url =>
    url === '/revision' ? jsonResponse({revision: '"1-2"'}) : {ok: false, status: 404});
  await state.checkRevision();
  assert.equal(state.syncState, 'deleted');
  assert.equal(state.revision, '"1-1"');
});

test('a saved preview received after a local save cannot roll back that save', async () => {
  let acceptPreview;
  const {state, editTitle} = studioWithRecovery(recoveryStorage(), {
    revision: '"1-1"', urls: {revision: '/revision', preview: '/preview', save: '/save'},
  }, (url) => {
    if (url === '/preview') return new Promise(resolve => { acceptPreview = resolve; });
    return jsonResponse({revision: '"1-2"'});
  });
  const checking = state.checkRevision();
  await new Promise(setImmediate);
  editTitle('Locally saved');
  await state.save();
  acceptPreview(jsonResponse(savedPreview));
  await checking;

  assert.equal(state.revision, '"1-2"');
  assert.equal(state.spec.slides[0].title, 'Locally saved');
  assert.equal(state.dirty, false);
  assert.equal(state.syncState, '');
});

for (const dirty of [false, true]) {
  test(`an invalidated collaboration session ${dirty ? 'protects local edits' : 'rejoins at the new revision'}`, async () => {
    const draftModule = 'data:text/javascript,' + encodeURIComponent(`
      export const carouselModel = {};
      export const draftCarousel = spec => spec;
      export const equalJson = () => true;
      export const reconcileJson = Object.assign;
      let joined = false;
      export function openDraft({revision, status}) {
        if (joined) throw new Error('The previous session is still open');
        joined = true;
        status(revision === '"1-1"' ? 'connected' : 'updated');
        return {capture() {}, flush() { status('stale'); }, close() { joined = false; }};
      }
    `);
    const requests = [];
    const {state, editTitle} = studioWithRecovery(recoveryStorage(), {
      revision: '"1-1"', draftModule: draftModule + '#' + dirty, urls: {revision: '/revision', preview: '/preview'},
    }, async url => {
      requests.push(url);
      return jsonResponse(url === '/revision' ? {revision: savedPreview.revision} : structuredClone(savedPreview));
    });
    await state.toggleDraft();
    await state.checkRevision();
    assert.deepEqual(requests, [], 'an active draft already polls for updates');
    if (dirty) editTitle('Unsaved headline');
    await state.save();
    await new Promise(setImmediate);

    assert.equal(state.draftActive, true);
    assert.equal(state.syncState, dirty ? 'changed' : '');
    assert.equal(state.draftState, dirty ? 'stale' : 'updated');
    assert.equal(state.spec.slides[0].title, dirty ? 'Unsaved headline' : 'Latest headline');
    assert.deepEqual(requests, dirty ? [] : ['/revision', '/preview']);
  });
}

test('an edit received through the live room schedules a preview without creating a local draft', async () => {
  const draftModule = 'data:text/javascript,' + encodeURIComponent(`
    export const carouselModel = {};
    export const draftCarousel = spec => spec;
    export const reconcileJson = Object.assign;
    export function openDraft({view, status}) {
      return {capture() {}, flush() {
        view.apply({slides: [{title: 'Collaborator headline'}]});
        view.saved('"1-2"', true);
        status('updated');
      }};
    }
  `);
  const storage = recoveryStorage();
  const {state, specChanged} = studioWithRecovery(storage, {revision: '"1-1"', draftModule});
  state.slidesOpen = [false];
  let previews = 0;
  state.schedulePreview = () => ++previews;
  await state.toggleDraft();
  await state.save();
  specChanged();

  assert.equal(state.spec.slides[0].title, 'Collaborator headline');
  assert.equal(state.revision, '"1-2"');
  assert.equal(state.dirty, false);
  assert.deepEqual(state.slidesOpen, [false]);
  assert.equal(previews, 1);
  assert.equal(studioWithRecovery(storage).state.recovery, null);
});

test('leaving the source view without editing does not create local changes', () => {
  const {state, specChanged} = studioWithRecovery(recoveryStorage());
  state.view = 'source';
  state.$refs = {source: {value: JSON.stringify({slides: [{title: 'Test'}]})}};
  let previews = 0;
  state.schedulePreview = () => ++previews;

  state.setView('visual');
  specChanged();

  assert.equal(state.dirty, false);
  assert.equal(previews, 1);
});

test('a revision check retries after a network error and detects a deleted carousel', async () => {
  const requests = [];
  const state = studio({revision: '"1-1"', urls: {revision: '/revision', save: '/save'}}, async url => {
    requests.push(url);
    if (requests.length === 1) {
      throw new TypeError('Network error');
    }
    return {ok: false, status: 404};
  });
  state.spec.slides[0].title = 'Local edit';
  state.dirty = true;
  await state.checkRevision();
  assert.equal(state.syncState, '');
  await state.checkRevision();
  assert.equal(state.syncState, 'deleted');
  assert.equal(state.spec.slides[0].title, 'Local edit');
  assert.equal(state.dirty, true);
  await state.save();
  assert.deepEqual(requests, ['/revision', '/revision']);
});

for (const [status, syncState] of [[409, 'changed'], [404, 'deleted']]) {
  test(`save returning ${status} leaves the local draft available`, async () => {
    const revision = '"1-1"';
    const state = studio({revision, urls: {save: '/save'}}, async (url, options) => {
      assert.equal(url, '/save');
      assert.equal(options.headers['If-Match'], revision);
      assert.equal(JSON.parse(options.body).slides[0].title, 'Local edit');
      return {status};
    }, undefined, {setTimeout() {}});

    state.spec.slides[0].title = 'Local edit';
    state.dirty = true;
    await state.save();
    assert.equal(state.syncState, syncState);
    assert.equal(state.revision, revision);
    assert.equal(state.spec.slides[0].title, 'Local edit');
    assert.equal(state.dirty, true);
  });
}

test('a successful save keeps edits typed during the request and ignores an older revision check', async () => {
  let resolveCheck;
  let resolveSave;
  const state = studio({revision: '"1-1"', urls: {revision: '/revision', save: '/save'}}, url => {
    if (url === '/revision') {
      return new Promise(resolve => { resolveCheck = resolve; });
    }
    return new Promise(resolve => { resolveSave = resolve; });
  }, undefined, {setTimeout() {}});

  const check = state.checkRevision();
  const save = state.save();
  state.spec.slides[0].title = 'Typed during save';
  resolveSave({ok: true, json: async () => ({revision: '"1-2"'})});
  await save;
  resolveCheck({ok: true, json: async () => ({revision: '"1-1"'})});
  await check;

  assert.equal(state.syncState, '');
  assert.equal(state.revision, '"1-2"');
  assert.equal(state.spec.slides[0].title, 'Typed during save');
  assert.equal(state.dirty, true);
});

test('reopening Studio restores an edit typed during a successful classic save', async () => {
  const storage = recoveryStorage();
  let respond;
  const fetch = () => new Promise(resolve => { respond = resolve; });
  const {state, editTitle} = studioWithRecovery(storage, {revision: '"1-1"'}, fetch);

  editTitle('First edit');
  const firstSave = state.save();
  editTitle('Late edit');
  respond({ok: true, json: async () => ({revision: '"1-2"'})});
  await firstSave;

  const {state: reopened} = studioWithRecovery(storage, {revision: '"1-2"', spec: {slides: [{title: 'First edit'}]}}, fetch);
  assert.equal(reopened.recovery?.revision, '"1-2"');
  reopened.restoreRecovery();
  assert.equal(reopened.spec.slides[0].title, 'Late edit');
  assert.equal(reopened.dirty, true);

  const finalSave = reopened.save();
  respond({ok: true, json: async () => ({revision: '"1-3"'})});
  await finalSave;
  assert.equal(reopened.dirty, false);
  assert.equal(studioWithRecovery(storage, {revision: '"1-3"'}).state.recovery, null);
});

test('a partial live save keeps a pending revert recoverable at the acknowledged revision', async () => {
  const storage = recoveryStorage();
  const draftModule = 'data:text/javascript,' + encodeURIComponent(`
    export const carouselModel = {};
    export const draftCarousel = spec => spec;
    export const equalJson = () => false;
    export const reconcileJson = Object.assign;
    export function openDraft({view}) {
      let complete = false;
      return {capture() {}, flush() {
        view.saved(complete ? '"1-3"' : '"1-2"', complete);
        complete = true;
      }};
    }
  `);
  const {state, editTitle} = studioWithRecovery(storage, {revision: '"1-1"', draftModule});
  await state.toggleDraft();
  assert.equal(state.draftActive, true);

  editTitle('Acknowledged first');
  editTitle('Test');
  assert.equal(studioWithRecovery(storage, {revision: '"1-1"'}).state.recovery, null);
  await state.save();

  const saved = {revision: '"1-2"', spec: {slides: [{title: 'Acknowledged first'}]}};
  const {state: reopened} = studioWithRecovery(storage, saved);
  assert.equal(reopened.recovery?.revision, '"1-2"');
  assert.equal(JSON.parse(reopened.recovery.value).slides[0].title, 'Test');

  await state.save();
  assert.equal(state.dirty, false);
  assert.equal(studioWithRecovery(storage, {revision: '"1-3"'}).state.recovery, null);
});

for (const [view, shortcut] of [['visual', {key: 's', ctrlKey: true}], ['source', {key: 'S', metaKey: true}]]) {
  test(`the save shortcut submits the current ${view} edit`, async () => {
    const storage = recoveryStorage();
    const revision = '"1-1"';
    const requests = [];
    const {state} = studioWithRecovery(storage, {revision}, async (url, options) => {
      requests.push(url);
      assert.equal(options.headers['If-Match'], revision);
      assert.equal(JSON.parse(options.body).slides[0].title, 'Edited title');
      return {ok: true, json: async () => ({revision: '"1-2"'})};
    });
    state.view = view;
    if (view === 'source') {
      state.$refs = {source: {value: '{"slides":[{"title":"Edited title"}]}'}};
    } else {
      state.spec.slides[0].title = 'Edited title';
    }
    assert.equal(state.keepRecovery(), true);

    let prevented = false;
    await state.editorKey({...shortcut, preventDefault() { prevented = true; }});

    assert.equal(prevented, true);
    assert.deepEqual(requests, ['/save']);
    assert.equal(state.revision, '"1-2"');
    assert.equal(state.saveLabel, 'Saved ✓');
    assert.equal(studioWithRecovery(storage, {revision: '"1-2"'}).state.recovery, null);
  });
}

test('the save shortcut leaves other keys alone and ignores key repeats', () => {
  const state = studio();
  state.view = 'source';
  state.save = () => assert.fail('Unexpected save');
  let prevented = 0;
  const press = (key, modifiers) => state.editorKey({key, ...modifiers, preventDefault() { prevented += 1; }});

  press('s');
  press('a', {ctrlKey: true});
  press('s', {ctrlKey: true, altKey: true});
  press('S', {ctrlKey: true, shiftKey: true});
  assert.equal(prevented, 0);

  press('s', {ctrlKey: true, repeat: true});
  assert.equal(prevented, 1);
});

test('a selected block snaps to nearby guides on both axes unless Alt is held', async () => {
  const moved = {content: 'Move this', x: 0.1, y: 0.2, width: 0.3};
  const preview = ['<svg/>'];
  let overlay;
  const state = studio({spec: {slides: [{texts: [moved]}]}},
    async () => ({ok: true, json: async () => ({slides: preview})}), undefined, {
      document: {
        addEventListener: (_, callback) => callback(),
        createElement: () => ({style: {}, lines: [], setAttribute() {},
          classList: {toggle(name, on) { this[name] = on; }},
          append(line) { this.lines.push(line); }, remove() { overlay = undefined; }}),
      },
      performance: {now: () => 1000},
    });
  state.$nextTick = () => {};
  state._previewTargets = state.previewTargets();
  let transform;
  const block = {
    getAttribute: () => 'texts.0',
    getBBox: () => ({x: 120, y: 110, width: 150, height: 55}),
    setAttribute: (_, value) => { transform = value; },
    removeAttribute: () => { transform = undefined; },
    ownerSVGElement: {
      viewBox: {baseVal: {x: 0, y: 0, width: 1000, height: 500}},
      getScreenCTM: () => ({a: 0.5, d: 0.5}),
      querySelectorAll: () => [block,
        {getBBox: () => ({x: 200, y: 100, width: 400, height: 200})},
        {getBBox: () => ({x: 0, y: 0, width: 1000, height: 200})}],
      after: element => { overlay = element; },
    },
  };
  const start = {target: {closest: () => block}, currentTarget: {focus() {}}, button: 0, pointerId: 1,
    clientX: 100, clientY: 100, preventDefault() {}};
  const move = {pointerId: 1, clientX: 138, clientY: 115};
  state.deckTextDown(0, start);
  assert.equal(state.textSelection.outline.left, '12%', 'selection outlines the visible block before movement');
  assert.equal(state.textSelection.outline.width, '15%');
  state.deckTextMove({...move, clientX: 102, clientY: 100});
  assert.equal(overlay, undefined, 'clicks do not display guides');
  state.deckTextMove(move);
  assert.ok(overlay, 'the guides are visible after moving');
  assert.deepEqual(overlay.lines.map(line => line.style.left).filter(Boolean).sort(), ['20%', '40%', '50%', '60%']);
  assert.deepEqual(overlay.lines.map(line => line.style.top).filter(Boolean).sort(), ['20%', '40%', '60%']);
  const active = () => overlay.lines.filter(line => line.classList['is-snapped']).map(line => line.style.left || line.style.top);
  assert.deepEqual(active(), ['20%', '40%']);
  assert.equal(state.textSelection.outline.left, '20%');
  assert.equal(Math.round(parseFloat(state.textSelection.outline.top)), 29);
  const snapTransform = transform;
  state.deckTextMove({...move, altKey: true});
  assert.deepEqual(active(), []);
  assert.equal(parseFloat(state.textSelection.outline.left).toFixed(1), '19.6');
  state.deckTextMove(move);
  state.deckTextDown(0, {...start, pointerId: 2});
  state.deckTextMove({...move, pointerId: 2, clientX: 150});
  state.deckTextUp({pointerId: 2});
  assert.ok(overlay, 'a second pointer must not end the first drag');
  assert.equal(transform, snapTransform);
  await state.preview();
  assert.notEqual(state.slides, preview, 'a pending preview must not replace the slide during the drag');
  state.deckTextCancel({pointerId: 1});
  assert.equal(state.slides, preview);
  assert.equal(overlay, undefined);
  assert.equal(transform, undefined);
  assert.equal(state.textSelection.outline.left, '12%', 'cancelling restores the selected outline');
  assert.equal(state.spec.slides[0].texts[0].x, 0.1);

  state.deckTextDown(0, start);
  state.deckTextMove(move);
  state.deckTextUp({pointerId: 1});
  assert.equal(overlay, undefined);
  assert.equal(state.spec.slides[0].texts[0].x, 0.18);
  assert.equal(state.spec.slides[0].texts[0].y, 0.27);
  assert.equal(state.textSelection.outline.left, '20%');
});

function canvasSvg() {
  return {
    getScreenCTM: () => ({inverse: () => ({})}),
    createSVGPoint: () => ({matrixTransform() { return {x: (this.x - 100) * 2, y: (this.y - 70) * 2}; }}),
    viewBox: {baseVal: {x: 0, y: 0, width: 1000, height: 500}},
    getBoundingClientRect: () => ({left: 100, top: 70, width: 500, height: 250}),
  };
}

test('arrow keys move the keyboard-focused text in slide pixels and keep it selected through new previews', () => {
  const text = {content: 'Move me', x: 0.1, y: 0.949, width: 0.3};
  let active;
  const state = studio({spec: {slides: [{texts: [{content: ''}, text]}]}}, undefined, undefined, {
    document: {addEventListener: (_, callback) => callback(), querySelector: () => null, get activeElement() { return active; }},
  });
  state.$nextTick = callback => callback();
  state._previewTargets = state.previewTargets();
  let block;
  const canvas = {
    focus() { active = canvas; },
    querySelector: selector => selector === 'svg' ? block.ownerSVGElement : block,
    querySelectorAll: () => [block],
  };
  function renderBlock(x, y) {
    const element = {
      matches: () => true,
      getAttribute: () => 'texts.0',
      getBBox: () => ({x, y, width: 150, height: 26}),
      ownerSVGElement: canvasSvg(),
      setAttribute() {}, removeAttribute() {},
      focus() { active = element; },
    };
    return element;
  }
  block = renderBlock(100, 470);
  state.canvasTextFocus(0, {target: block});
  assert.equal(state.textSelection.text, text, 'empty text boxes do not consume a rendered index');
  let handled = 0;
  const press = (key, modifiers) => state.canvasKey(0, {key, currentTarget: canvas, preventDefault() { handled += 1; }, ...modifiers});
  press('ArrowRight');
  assert.equal(text.x, 0.101);
  const rendered = state.previewTargets();
  press('ArrowRight');
  press('ArrowDown', {shiftKey: true});
  press('ArrowLeft', {altKey: true});
  assert.equal(handled, 3);
  assert.equal(text.x, 0.102);
  assert.equal(text.y, 0.95);
  assert.equal(active, canvas);

  block = renderBlock(101, 470);
  state._previewTargets = rendered;
  state.syncCanvas(0, canvas, true);
  assert.equal(active, block, 'focus follows the replacement SVG element');
  assert.equal(state.textSelection.text, text);
  assert.equal(parseFloat(state.textSelection.outline.left).toFixed(1), '10.2', 'an older preview still shows the latest offset');
  press('ArrowUp', {shiftKey: true});
  assert.equal(text.y, 0.93);
});

test('text menus open at the keyboard focus, pointer or sidebar button', () => {
  const state = studio({spec: {slides: [{texts: [{content: 'Edit me'}]}]}}, undefined, undefined, {clearTimeout() {}});
  state.$nextTick = () => {};
  state._previewTargets = state.previewTargets();
  let focused;
  const canvas = {
    matches: () => true,
    querySelector: () => canvasSvg(),
    getBoundingClientRect: () => ({left: 100, bottom: 320}),
    focus(options) { focused = [canvas, options.preventScroll]; },
  };
  const block = {
    isConnected: true,
    closest: () => block,
    getAttribute: () => 'texts.0',
    getBoundingClientRect: () => ({left: 150, bottom: 190}),
    focus(options) { focused = [block, options.preventScroll]; },
  };
  const openWithKeyboard = () => state.canvasKey(0, {
    type: 'keydown', key: 'F10', shiftKey: true, target: block, currentTarget: canvas, preventDefault() {},
  });

  openWithKeyboard();
  assert.deepEqual(Array.from(state.actionMenu.items), ['duplicateText', 'copyText', 'textSettings', 'removeText']);
  assert.equal(state.actionMenu.left, 150);
  assert.equal(state.actionMenu.top, 194);
  state.closeActionMenu();
  assert.deepEqual(focused, [block, true]);

  openWithKeyboard();
  block.isConnected = false;
  state.closeActionMenu();
  assert.deepEqual(focused, [canvas, true], 'focus returns to the canvas if a preview replaced the text');

  state.openCanvasMenu(0, {
    type: 'contextmenu', target: block, currentTarget: canvas, clientX: 188, clientY: 170, preventDefault() {},
  });
  assert.equal(state.actionMenu.left, 188);
  assert.equal(state.actionMenu.top, 170);
  state.closeActionMenu();

  const button = {getBoundingClientRect: () => ({left: 340, bottom: 240})};
  state.openTextMenu(0, 0, {type: 'click', target: block, currentTarget: button, clientX: 350, clientY: 235});
  assert.equal(state.actionMenu.left, 340);
  assert.equal(state.actionMenu.top, 244);
});

test('placed text uses the SVG position, fits the edge and only exists while it has content', () => {
  const state = studio({spec: {slides: [{texts: []}]}}, undefined, undefined, {performance: {now: () => 1000}});
  state._previewTargets = state.previewTargets();
  let shown;
  state.showTextPop = (...args) => { shown = args; };
  const slide = state.spec.slides[0];
  const svg = canvasSvg();
  const event = {
    currentTarget: {querySelector: () => svg},
    clientX: 550, clientY: 318, stopPropagation() {},
  };

  state.placingText = true;
  state.deckTextClick(0, event);
  assert.deepEqual(shown, [{left: 550, right: 550, top: 307.5, bottom: 307.5}, 'new', svg.getBoundingClientRect()]);
  assert.equal(state.placingText, false);
  assert.equal(slide.texts.length, 0);
  state.closeTextPop();
  assert.equal(slide.texts.length, 0);

  state.placingText = true;
  state.deckTextClick(0, event);
  state.editValue = '   ';
  assert.equal(slide.texts.length, 0);
  state.editValue = 'Right edge';
  const inserted = slide.texts[0];
  assert.equal(state.openText, inserted, 'its settings open as soon as it exists');
  assert.equal(inserted.x, 0.54);
  assert.equal(inserted.y, 0.95);
  assert.equal(inserted.x + inserted.width, 0.9);
  assert.equal(inserted.align, 'right');
  state.editValue = '';
  assert.equal(slide.texts.length, 0);
  state.editValue = 'New text';
  state.closeTextPop();
  assert.equal(slide.texts.length, 1);
  assert.equal(slide.texts[0].content, 'New text');
});

test('copy and paste keep styling and paste an independent box inside the destination', () => {
  const original = {content: 'Caption', width: 0.8334, x: 0.08, y: 0.2, align: 'left', font: 'heading', size: 0.04, color: '#ff6600', highlight: '#112233'};
  const first = {texts: [original]};
  const second = {texts: []};
  const state = studio({spec: {slides: [first, second]}});
  const trigger = {focus() {}};
  state.actionMenu = {slide: first, text: original, trigger};
  state.runCanvasAction('copyText');
  original.content = 'Edited after copy';

  state.actionMenu = {slide: second, point: {x: 0.9, y: 0.4}, trigger};
  state.runCanvasAction('pasteHere');
  const pasted = second.texts[0];
  assert.equal(pasted.content, 'Caption');
  assert.equal(pasted.x, 0.9);
  assert.equal(pasted.x + pasted.width, 1);
  assert.equal(pasted.y, 0.4);
  assert.equal(pasted.color, '#ff6600');
  assert.equal(pasted.highlight, '#112233');
  assert.equal(pasted.font, 'heading');
  assert.equal(pasted.size, 0.04);
  assert.notEqual(pasted, state.copiedText);
});

test('a stale preview still targets the right slide and text after moves and deletion', () => {
  const first = {texts: [{content: 'Remove'}, {content: 'Keep', x: 0.1, y: 0.2, width: 0.36}]};
  const second = {texts: []};
  const state = studio({spec: {slides: [first, second]}});
  state.$nextTick = () => {};
  state._previewTargets = state.previewTargets();
  state.moveSlideTo(0, 1);
  state.removeText(first, 0);
  assert.equal(state.previewSlideIndex(0), 1);
  assert.equal(state.previewTextIndex(0, first, 0), -1);
  assert.equal(state.previewTextIndex(0, first, 1), 0);
  state.duplicateText(1, 0);
  state.undoRemoveText();
  assert.deepEqual(first.texts.map(text => text.content), ['Remove', 'Keep', 'Keep']);
  assert.equal(first.texts[2].x, 0.13);
  assert.equal(first.texts[2].y, 0.24);
  state.removeSlide(1);
  assert.equal(state.previewSlideIndex(0), -1);
});

test('slide duplication and insertion follow the target and respect the network limit', () => {
  const first = {title: 'First', texts: [{content: 'Keep'}], images: [{media: 'one.jpg', focusX: 0.5}]};
  const second = {title: 'Second'};
  const state = studio({slideLimit: 4, spec: {slides: [first, second]}});
  state.$nextTick = () => {};
  state.duplicateSlide(0);
  const copy = state.spec.slides[1];
  copy.texts[0].content = 'Copy';
  copy.images[0].focusX = 0.3;
  assert.equal(first.texts[0].content, 'Keep');
  assert.equal(first.images[0].focusX, 0.5);
  state.addSlide(1);
  assert.deepEqual(state.spec.slides.map(slide => slide.title), ['First', 'First', 'New slide', 'Second']);
  assert.equal(state.slidesOpen[2], true);
  assert.equal(state.actionUnavailable('duplicateSlide'), true);
  state.duplicateSlide(0);
  assert.equal(state.spec.slides.length, 4);
});

test('the slide menu deletes the slide it was opened on, even at the network limit', () => {
  const slides = ['First', 'Second', 'Third'].map(title => ({title, texts: []}));
  const state = studio({slideLimit: 3, spec: {slides: [...slides]}});
  state.$nextTick = () => {};
  state._previewTargets = state.previewTargets();
  state.slidesOpen = [false, false, true];
  const button = {getBoundingClientRect: () => ({left: 340, bottom: 240}), focus() {}};
  state.openPreviewSlideMenu(1, {type: 'click', currentTarget: button, preventDefault() {}});
  assert.deepEqual(Array.from(state.actionMenu.items), ['duplicateSlide', 'insertSlide', 'removeSlide']);
  state.moveSlideTo(1, 0);
  state.runCanvasAction('removeSlide');
  assert.deepEqual(state.spec.slides.map(slide => slide.title), ['First', 'Third']);
  assert.deepEqual(Array.from(state.slidesOpen), [false, true]);
  assert.equal(state.actionMenu, null);
  // A menu left open on a slide deleted meanwhile must not delete another one.
  state._previewTargets = state.previewTargets();
  state.openPreviewSlideMenu(0, {type: 'click', currentTarget: button, preventDefault() {}});
  state.removeSlide(0);
  state.runCanvasAction('removeSlide');
  assert.deepEqual(state.spec.slides.map(slide => slide.title), ['Third']);
});

test('opening crop scrolls the selected slide into view below the sticky header', () => {
  const slides = [{images: [{}]}, {images: [{media: 'photo.jpg'}]}];
  let canvasBox = {left: 420, right: 810, bottom: 320};
  let toolbarTop = -200;
  const toolbar = {getBoundingClientRect: () => ({top: toolbarTop})};
  const deck = {scrollLeft: 25, getBoundingClientRect: () => ({left: 16, right: 374})};
  const wrap = {querySelector: name => name === '.preview-toolbar' ? toolbar : null};
  const canvas = {getBoundingClientRect: () => canvasBox, closest: selector => ({'.deck': deck, '.deck-wrap': wrap})[selector]};
  const pageScroll = [];
  let finishedButtonFocused = false;
  const done = {focus: ({preventScroll}) => { finishedButtonFocused = preventScroll; }};
  const state = studio({spec: {slides}}, undefined, undefined, {
    innerHeight: 844,
    scrollBy: (x, y) => pageScroll.push([x, y]),
    document: {
      addEventListener: (_, callback) => callback(),
      getElementById: id => ({'rp-slide-canvas-1': canvas, 'rp-crop-done': done})[id],
      querySelector: selector => selector === 'header' ? {getBoundingClientRect: () => ({bottom: 138})} : null,
    },
  });
  state.$nextTick = callback => callback();
  state._previewTargets = state.previewTargets();

  state.beginCrop(1, 0);
  assert.equal(state.croppedImage, slides[1].images[0]);
  assert.equal(deck.scrollLeft, 429);
  assert.deepEqual(pageScroll, [[0, -354]]);
  assert.equal(finishedButtonFocused, true);
  assert.equal(state.scrollPreviewTo(0), null, 'an unrendered slide cannot scroll the page');

  canvasBox = {left: 18, right: 374, bottom: 844};
  toolbarTop = 138;
  assert.equal(state.scrollPreviewTo(1), canvas);
  assert.equal(deck.scrollLeft, 429, 'a fully visible preview keeps its horizontal position');
  assert.equal(pageScroll.length, 1, 'a fully visible preview keeps its vertical position');

  canvasBox = {left: 12, right: 368, bottom: 895};
  toolbarTop = 160;
  state.scrollPreviewTo(1);
  assert.equal(deck.scrollLeft, 425);
  assert.deepEqual(pageScroll[1], [0, 6]);
});

test('the image context menu and crop drag target the clicked cell even over the slide overlay', () => {
  const first = {media: 'first.jpg', focusX: 0.5, focusY: 0.5};
  const second = {media: 'second.jpg', focusX: 0.5, focusY: 0.6};
  const slide = {imageLayout: 'split-h', images: [first, second], texts: []};
  const state = studio({spec: {slides: [slide]}}, undefined, undefined, {performance: {now: () => 1000}});
  state._previewTargets = state.previewTargets();
  let openedMenu;
  state.openActionMenu = (_, menu) => { openedMenu = menu; };
  let transform;
  const image = {
    width: {baseVal: {value: 750}}, height: {baseVal: {value: 500}},
    setAttribute: (_, value) => { transform = value; },
    removeAttribute: () => { transform = undefined; },
  };
  const svg = {...canvasSvg(), querySelector: selector => selector.startsWith('[data-rp-image="1"]') ? image : null};
  const event = {
    target: {closest: () => null}, currentTarget: {querySelector: () => svg},
    clientX: 508, clientY: 180, pointerId: 4, button: 0, preventDefault() {},
  };

  state.openCanvasMenu(0, event);
  assert.equal(openedMenu.cell, 1);
  assert.deepEqual(Array.from(openedMenu.items), ['textHere', 'replaceImage', 'cropImage', 'freeImageLayout']);
  state.crop = {slide, cell: 1};
  state.deckTextDown(0, {...event, clientX: 200});
  assert.equal(state._drag, null, 'the other cell cannot drag the selected crop');
  state.deckTextDown(0, event);
  state.deckTextMove({...event, clientX: 558, clientY: 200});
  assert.match(transform, /^translate\(100(?:\.0+)? 0\)$/);
  state.deckTextCancel(event);
  assert.equal(transform, undefined);
  assert.equal(second.focusX, 0.5);

  state.deckTextDown(0, event);
  state.deckTextMove({...event, clientX: 758, clientY: 200});
  state.deckTextUp(event);
  assert.equal(second.focusX, 0);
  assert.equal(second.focusY, 0.6, 'a fitted axis stays fixed');
  assert.equal(first.focusX, 0.5);
  state.crop = null;
  state.actionMenu = {...openedMenu, trigger: {focus() {}}};
  state.runCanvasAction('freeImageLayout');
  assert.equal(slide.imageLayout, 'free');
  assert.equal(second.x, 0.55);
});

test('switching from a split gives both images room to move and preserves existing frames', () => {
  const slide = {imageLayout: 'split-h', overlay: 0.35, images: [{media: 'a.jpg'}, {media: 'b.jpg', x: 0.4, width: 0.32}]};
  const state = studio({spec: {slides: [slide]}});
  state.setImageLayout(slide, 'free');
  assert.deepEqual(slide.images.map(({x, y, width, height}) => [x, y, width, height]), [[0.05, 0.25, 0.4, 0.5], [0.4, 0.25, 0.32, 0.5]]);
  state.addImage(slide);
  assert.deepEqual(Array.from(state.imageSlots(slide)), [0, 1, 2]);
  assert.equal(slide.images[2].height, 0.5);
  state.clearMedia(0, 0);
  assert.equal(slide.images[0].media, 'b.jpg');
  assert.equal(slide.overlay, 0.35);
  assert.equal(state.payload().slides[0].images.length, 1);
  state.setImageLayout(slide, 'split-v');
  assert.deepEqual(Array.from(state.imageSlots(slide)), [0, 1]);
  state.setImageLayout(slide, 'free');
  assert.equal(slide.images[0].x, 0.4);
  assert.equal(slide.images[0].y, 0.25);
  state.clearMedia(0, 0);
  assert.equal('overlay' in state.payload().slides[0], false, 'nothing is left to darken');
  assert.deepEqual(Array.from(state.imageSlots(slide)), [0]);

  const vertical = {imageLayout: 'split-v', images: [{media: 'a.jpg'}, {media: 'b.jpg'}]};
  state.setImageLayout(vertical, 'free');
  assert.deepEqual(vertical.images.map(({x, y, width, height}) => [x, y, width, height]), [[0.25, 0.05, 0.5, 0.4], [0.25, 0.55, 0.5, 0.4]]);
});

test('clicking an image among several selects it, while a full-frame image is the background', () => {
  const click = clientX => ({
    target: {closest: () => null}, currentTarget: {querySelector: () => canvasSvg()}, clientX, clientY: 180,
  });
  const images = [{media: 'a.jpg'}, {media: 'b.jpg'}];
  const {state, panel} = studioWithPanel([{title: 'Cover'}, {imageLayout: 'split-h', images}, {images: [{media: 'c.jpg'}]}, {imageLayout: 'split-h', images: [{media: 'd.jpg'}]}]);
  state.textSelection = {slide: state.spec.slides[0]};

  state.deckTextClick(1, click(508));
  assert.equal(state.textSelection, null);
  assert.equal(state.imageSelection.image, images[1]);
  assert.deepEqual(Array.from(state.slidesOpen), [false, true, false, false]);
  assert.equal(panel.scrollTop, 1414, 'its settings come into view');
  state.deckTextClick(1, click(200));
  assert.equal(state.imageSelection.image, images[0]);

  for (const [index, x, reason] of [[2, 508, 'a full-frame image'], [3, 508, 'an empty slot']]) {
    state.deckTextClick(index, click(x));
    assert.equal(state.imageSelection, null, reason);
    assert.equal(state.slidesOpen.indexOf(true), index, 'a slide still opens from its background');
  }
});

test('the selected image is outlined on its own slide, in every layout', () => {
  const images = [{media: 'a.jpg'}, {media: 'b.jpg', x: 0.1, y: 0.2, width: 0.3, height: 0.4}];
  const {state} = studioWithPanel([{title: 'Cover'}, {imageLayout: 'free', images}]);
  const slide = state.spec.slides[1];
  const frame = (index = 1) => JSON.parse(JSON.stringify(state.selectionFrame(index)));
  assert.equal(frame(), null);
  state.selectImage(slide, images[1]);
  assert.deepEqual(frame(), {left: '10%', top: '20%', width: '30%', height: '40%'});
  assert.equal(frame(0), null);
  slide.imageLayout = 'split-h';
  assert.deepEqual(frame(), {left: '50%', top: '0', width: '50%', height: '100%'});
  slide.imageLayout = 'split-v';
  assert.deepEqual(frame(), {left: '0', top: '50%', width: '100%', height: '50%'});
  slide.imageLayout = 'full';
  assert.deepEqual(frame(), {left: '0', top: '0', width: '100%', height: '100%'});

  state.crop = {slide, cell: 1};
  assert.equal(frame(), null, 'the crop draws its own frame');
  state.crop = null;
  images[1].media = '';
  assert.equal(frame(), null, 'an emptied slot shows nothing');

  state.textSelection = {slide, outline: {left: '1%'}};
  assert.deepEqual(frame(), {left: '1%'});
  state.view = 'source';
  assert.equal(frame(), null);
});

test('an image or a slide removed by a collaborator leaves no outline or actions behind', () => {
  const {state} = studioWithPanel([{title: 'Cover'}, {imageLayout: 'free', images: [{media: 'a.jpg'}, {media: 'b.jpg'}]}]);
  const slide = state.spec.slides[1];
  state.selectImage(slide, slide.images[1]);
  assert.equal(state.selectedCell, 1);
  slide.images.length = 1;
  assert.equal(state.selectionFrame(1), null);
  assert.equal(state.selectedCell, -1);

  state.selectImage(slide, slide.images[0]);
  assert.equal(state.selectedCell, 0);
  assert.notEqual(state.selectionFrame(1), null, 'the first image has an outline too');
  state.spec.slides.length = 1;
  assert.equal(state.selectedCell, -1);
  state.clearSelection();
  assert.equal(state.selectedCell, -1);
});

test('focusing the settings of an image outlines it and keeps the panel on them', () => {
  const images = [{media: 'a.jpg'}, {media: 'b.jpg'}];
  const {state, deck, canvases, draw, elapse} = studioWithPanel([{title: 'Cover'}, {imageLayout: 'split-h', images, title: 'Split'}]);
  canvases[1].rect = box(844, 220, 390, 488);
  state.revealSlide(1, false);
  state.placingText = true;
  state.selectImageFromPanel(1, 1);
  assert.equal(state.imageSelection, null, 'placing a text ignores the panel');
  state.placingText = false;
  state.view = 'source';
  state.selectImageFromPanel(1, 1);
  assert.equal(state.imageSelection, null);
  state.view = 'visual';

  state.selectFromPanel(1, null, 'title');
  deck.scrollLeft = 0;
  state.selectImageFromPanel(1, 1);
  assert.equal(state.textSelection, null);
  assert.equal(state.imageSelection.image, images[1]);
  assert.equal(deck.scrollLeft, 820, 'its slide comes into view');
  const selection = state.imageSelection;
  state.selectImageFromPanel(1, 1);
  assert.equal(state.imageSelection, selection, 'moving between its own settings changes nothing');

  state.hoverSlide(0);
  elapse();
  assert.deepEqual(Array.from(state.slidesOpen), [false, true], 'crossing another slide leaves the panel alone');

  state.selectFromPanel(1, null, 'title');
  assert.equal(state.imageSelection, null);
  state.selectImageFromPanel(1, 0);
  state.selectText(1, draw(1, 'title'));
  assert.equal(state.imageSelection, null);

  state._previewTargets = null;
  state.selectImageFromPanel(1, 0);
  assert.equal(state.imageSelection.image, images[0], 'a preview still to come does not prevent the selection');
});

test('the actions under the preview reach the settings and the crop of the selected image', () => {
  const images = [{media: 'a.jpg'}, {media: 'b.jpg'}];
  const {state} = studioWithPanel([{title: 'Cover'}, {imageLayout: 'split-h', images}]);
  const slide = state.spec.slides[1];
  let revealed;
  state.revealControl = (...args) => { revealed = args; };
  state.selectImage(slide, images[1]);
  state.openSelectedImage();
  assert.deepEqual(revealed, [1, '.image-cell', 1, '.image-pick']);
  state.scrollPreviewTo = () => {};
  state.cropSelectedImage();
  assert.equal(state.crop.slide, slide);
  assert.equal(state.crop.cell, 1);
  state.imageSelection = null;
  state.beginCrop(1, 0);
  assert.equal(state.imageSelection.image, images[0], 'cropping marks the settings of the image');
});

test('an image that is removed, laid out again or left behind is no longer selected', () => {
  const images = [{media: 'a.jpg'}, {media: 'b.jpg'}];
  const {state} = studioWithPanel([{title: 'Cover'}, {imageLayout: 'free', images}]);
  const slide = state.spec.slides[1];
  const [first, second] = images;
  state.selectImage(slide, second);
  state.clearMedia(1, 0);
  assert.equal(state.imageSelection.image, second, 'removing another image keeps the selection');
  state.clearMedia(1, 0);
  assert.equal(state.imageSelection, null);
  assert.equal(slide.images.includes(first), false);

  for (const leave of [
    () => state.setImageLayout(slide, 'full'),
    () => state.editorKey({key: 'Escape'}),
    () => state.togglePlaceText(),
    () => state.setPreviewMode('video'),
  ]) {
    state.selectImage(slide, slide.images[0]);
    leave();
    assert.equal(state.imageSelection, null, leave.toString());
  }
  state.selectImage(slide, slide.images[0]);
  state.removeSlide(0);
  assert.equal(state.imageSelection.slide, slide, 'removing another slide keeps the selection');
  state.removeSlide(0);
  assert.equal(state.imageSelection, null);
});

test('the image darkening is stored only with an image, and comes back with the next one', () => {
  const slide = {title: 'Cover', imageLayout: 'full', overlay: 0.6, images: [{media: 'a.jpg'}]};
  const state = studio({spec: {slides: [slide]}});
  state.normalize();
  const stored = () => state.payload().slides[0].overlay;
  assert.equal(stored(), 0.6);
  state.clearMedia(0, 0);
  assert.equal(stored(), undefined, 'the server refuses a darkening without an image');
  slide.images[0].media = 'b.jpg';
  assert.equal(stored(), 0.6);
  slide.overlay = 0;
  assert.equal(stored(), 0, 'an explicit 0 over an image is a choice');
  slide.overlay = 0.35;
  assert.equal(stored(), undefined, 'the factory applies its default');
});

test('an issue leads to the settings it is about', () => {
  const state = studio({spec: {slides: [{}, {
    title: 'Cover', tagline: 'Kicker', paragraph: 'Body', imageLayout: 'free',
    images: [{}, {media: 'a.jpg'}, {media: 'b.jpg'}], texts: [{content: ' '}, {content: 'First'}, {content: 'Second'}],
  }]}});
  state.normalize();
  const slide = state.spec.slides[1];
  let revealed;
  state.revealControl = (...args) => { revealed = args; };
  const stack = '.stack-text > .field :is(input, textarea)';
  for (const [path, contrast, expected] of [
    ['slides[1].texts[0].width', false, [1, '.free-text', 1, '.free-text__toggle']],
    ['slides[1].texts[1]', true, [1, '.free-text', 2, '.color-field']],
    ['slides[1].images[1].width', false, [1, '.image-cell', 2, '.image-pick']],
    ['slides[1].images', false, [1, '.image-cell', 0, '.image-pick']],
    ['slides[1].title', false, [1, stack, 0]],
    ['slides[1].tagline', false, [1, stack, 1]],
    ['slides[1].paragraph', false, [1, stack, 2]],
    ['slides[1].title', true, [1, '[data-rp-palette="text"]', 0]],
    ['slides[1].paragraph', true, [1, '[data-rp-palette="text"]', 0]],
    ['slides[1].tagline', true, [1, '[data-rp-palette="accent"]', 0]],
    ['slides[1].palette.bg', false, [1, '.slide-item__toggle', 0]],
    ['slides[1]', false, [1, '.slide-item__toggle', 0]],
  ]) {
    revealed = null;
    assert.equal(state.opensSettings(path), true, path);
    state.openPlace(path, contrast);
    assert.deepEqual(revealed, expected, path);
  }
  assert.equal(state.openText, slide.texts[2]);
  state.spec.slides.push(...Array.from({length: 9}, () => ({})), {texts: Array.from({length: 11}, (_, k) => ({content: `Text ${k}`}))});
  state.openPlace('slides[11].texts[10]', false);
  assert.deepEqual(revealed, [11, '.free-text', 10, '.free-text__toggle']);

  revealed = null;
  state.openPlace('slides[40].title', false);
  assert.equal(revealed, null, 'the slide may be gone since the last preview');
  for (const path of ['caption', 'creator', 'slides', 'audio.music.media', 'old.slides[0]']) {
    assert.equal(state.opensSettings(path), false, path);
  }
  state.view = 'source';
  assert.equal(state.opensSettings('slides[1].title'), false, 'the source has no settings to open');
});

test('an issue about a text or an image removed since the preview focuses nothing', () => {
  let focused = 0;
  const control = {scrollIntoView() {}, focus() { focused++; }};
  const rows = [{querySelector: () => control}];
  const state = studio({spec: {slides: [{texts: [{content: 'One'}], images: [{media: 'a.jpg'}]}]}}, undefined, undefined, {
    document: {addEventListener: (_, callback) => callback(), getElementById: () => ({querySelectorAll: () => rows})},
  });
  state.$nextTick = callback => callback();

  for (const path of ['slides[0].texts[3]', 'slides[0].images[3]', 'slides[0].images']) {
    state.openPlace(path);
    assert.equal(focused, 0, path);
  }
  state.openPlace('slides[0].texts[0]');
  assert.equal(focused, 1);
});

test('opening the source or adopting a saved revision drops the selected image', async () => {
  const image = {media: 'a.jpg'};
  const state = studio({revision: '"1-1"', urls: {revision: '/revision', preview: '/preview'}}, async url =>
    jsonResponse(url === '/revision' ? {revision: '"1-2"'} : structuredClone(savedPreview)));
  const select = () => state.selectImage(state.spec.slides[0], image);

  select();
  await state.checkRevision();
  assert.equal(state.revision, savedPreview.revision);
  assert.equal(state.imageSelection, null);

  select();
  state.$nextTick = () => {};
  state.setView('source');
  assert.equal(state.imageSelection, null);
});

test('removing an image from a split only closes the crop for the removed image', () => {
  const slide = {imageLayout: 'split-h', images: [{media: 'a.jpg'}, {media: 'b.jpg'}]};
  const document = {addEventListener: (_, callback) => callback(), querySelectorAll: () => []};
  const state = studio({spec: {slides: [slide]}}, undefined, undefined, {document});
  state.crop = {slide, cell: 1};

  state.clearMedia(0, 0);
  assert.equal(slide.images[0].media, '');
  assert.equal(state.croppedImage.media, 'b.jpg');

  state.clearMedia(0, 1);
  assert.equal(slide.images[1].media, '');
  assert.equal(state.crop, null);
});

test('dragging a free image moves the topmost rendered frame within the slide', () => {
  const first = {media: 'a.jpg', x: 0.2, y: 0.2, width: 0.4, height: 0.4};
  const second = {media: 'b.jpg', x: 0.3, y: 0.3, width: 0.5, height: 0.5};
  const slide = {imageLayout: 'free', images: [first, {}, second]};
  let now = 1000;
  const state = studio({spec: {slides: [slide]}}, undefined, undefined, {performance: {now: () => now}});
  state._previewTargets = state.previewTargets();
  state.$nextTick = () => {};
  let revealed = 0;
  state.revealSelection = () => { revealed++; };
  let openedMenu;
  state.openActionMenu = (_, menu) => { openedMenu = menu; };
  const svgValue = value => ({baseVal: {value}});
  const blocks = [first, second].map(({x, y, width, height}, index) => {
    const rect = {x: svgValue(x * 1000), y: svgValue(y * 500), width: svgValue(width * 1000), height: svgValue(height * 500)};
    const picture = {width: svgValue(750), height: svgValue(350), setAttribute(name, value) { this[name] = value; }};
    const block = {
      getAttribute(name) {
        if (name === 'data-rp-free-image') return String(index);
        return name === 'transform' ? this.transformAttribute : null;
      },
      querySelector: selector => ({'image': picture, '[data-rp-guide="image"]': rect})[selector],
      setAttribute(name, value) { if (name === 'transform') this.transformAttribute = value; },
      removeAttribute(name) { if (name === 'transform') delete this.transformAttribute; },
      transform: {baseVal: {
        get numberOfItems() { return Number(Boolean(block.transformAttribute)); },
        getItem() {
          const [e, f] = block.transformAttribute.match(/-?[\d.]+/g).map(Number);
          return {matrix: {e, f}};
        },
      }},
    };
    return block;
  });
  const svg = {
    ...canvasSvg(), getScreenCTM: () => ({a: 0.5, d: 0.5, inverse: () => ({})}),
    querySelectorAll: selector => selector === '[data-rp-free-image]' ? blocks : [],
  };
  const event = {
    target: {closest: () => null}, currentTarget: {querySelector: selector => selector === 'svg' ? svg : null, focus() {}},
    clientX: 300, clientY: 170, pointerId: 5, button: 0, preventDefault() {},
  };
  state.openCanvasMenu(0, event);
  assert.equal(openedMenu.cell, 2);
  assert.deepEqual(Array.from(openedMenu.items), ['textHere', 'replaceImage', 'cropImage']);
  state.crop = {slide, cell: 2};
  assert.equal(state.cropFrame(slide).top, '30%');
  state.crop = null;
  state.openCanvasMenu(0, {...event, clientX: 115});
  assert.deepEqual(Array.from(openedMenu.items), ['textHere']);
  for (const outside of [{clientX: 530}, {clientY: 95}, {clientY: 285}]) {
    state.openCanvasMenu(0, {...event, ...outside});
    assert.deepEqual(Array.from(openedMenu.items), ['textHere']);
  }

  state.textSelection = {slide};
  state.deckTextDown(0, {...event, clientX: 115});
  assert.equal(state._drag, null);
  state.deckTextDown(0, event);
  assert.equal(state.textSelection, null);
  state.deckTextMove({...event, clientX: 301});
  assert.equal(blocks[1].transformAttribute, undefined);
  state.deckTextCancel({...event, pointerId: 6});
  assert.equal(state._drag.pointerId, 5, 'another pointer cannot cancel the drag');
  state.deckTextCancel(event);
  assert.equal(state._drag, null);
  state.deckTextDown(0, event);
  state.deckTextMove({...event, clientX: 350, clientY: 145});
  assert.equal(blocks[0].transformAttribute, undefined);
  assert.deepEqual(blocks[1].transformAttribute.match(/-?[\d.]+/g).map(value => Math.round(Number(value))), [100, -50]);
  state.editorKey({key: 'Escape'});
  assert.equal(blocks[1].transformAttribute, undefined);
  assert.deepEqual([second.x, second.y], [0.3, 0.3]);

  state.deckTextDown(0, event);
  state.deckTextMove({...event, clientY: 600});
  assert.equal(Math.round(Number(blocks[1].transformAttribute.match(/-?[\d.]+/g)[1])), 100);
  state.deckTextMove({...event, clientX: 600, clientY: 10});
  assert.equal(state.imageSelection, null, 'the outline waits for the drop');
  state.deckTextUp(event);
  assert.deepEqual([second.x, second.y], [0.5, 0]);
  assert.equal(state.imageSelection.image, second);
  assert.equal(revealed, 1, 'a dropped image shows its settings');
  assert.deepEqual([first.x, first.y], [0.2, 0.2]);
  assert.deepEqual(JSON.parse(JSON.stringify(state.payload().slides[0].images[1])), {media: 'b.jpg', x: 0.5, y: 0, width: 0.5, height: 0.5});

  const moved = {...event, clientX: 540, clientY: 95};
  now = 2000;
  state.deckTextClick(0, {...event, clientX: 115});
  assert.equal(state.imageSelection, null, 'the room around the images selects nothing');
  assert.equal(revealed, 1);
  state.deckTextClick(0, moved);
  assert.equal(state.imageSelection.image, second);
  assert.equal(revealed, 2);
  const movedTransform = blocks[1].transformAttribute;
  state.deckTextDown(0, moved);
  state.deckTextMove({...moved, clientX: 525, clientY: 120});
  state.deckTextCancel(moved);
  assert.equal(blocks[1].transformAttribute, movedTransform, 'cancelling a second drag keeps the previously moved frame');
  assert.equal(state.imageSelection, null, 'a cancelled drag selects nothing');
  assert.equal(revealed, 2);

  state.ensureCells(slide);
  state.crop = {slide, cell: 2};
  assert.deepEqual(JSON.parse(JSON.stringify(state.cropFrame(slide))), {left: '50%', top: '0%', width: '50%', height: '50%'});
  state.deckTextDown(0, event);
  assert.equal(state._drag, null, 'crop ignores other images');
  state.deckTextDown(0, moved);
  state.deckTextMove({...moved, clientX: 590, clientY: 105});
  state.deckTextUp(moved);
  assert.equal(second.focusX, 0.1);
  assert.equal(second.focusY, 0.3);
  assert.equal(second.x, 0.5);
  state.crop = null;
  state.clearMedia(0, 2);
  state.deckTextDown(0, moved);
  assert.equal(state._drag, null, 'an old preview cannot drag a deleted image');
});

test('audio errors stay attached to the exact track and field and clear after validation', () => {
  const state = studio();
  state.violations = [
    {path: 'slides[0].title', message: 'Add a title'},
    {path: 'audio.voice.volume', message: 'Voice volume is out of range'},
    {path: 'audio.music.fadeOut', message: 'Music fade is out of range'},
  ];
  assert.equal(state.audioError('voice', 'volume'), 'Voice volume is out of range');
  assert.equal(state.audioError('music', 'fadeOut'), 'Music fade is out of range');
  assert.equal(state.audioError('music', 'volume'), '');
  assert.equal(state.audioError('voice', 'fadeOut'), '');
  state.violations = [];
  assert.equal(state.audioError('voice', 'volume'), '');
});

test('a video export refused for an audio file shows the error on that track', async () => {
  const violation = {path: 'audio.voice.media', message: 'Audio media is missing or unsupported: gone.wav'};
  const state = studio({urls: {exportVideo: '/export-video'}},
    async () => ({ok: false, status: 422, json: async () => ({violations: [violation]})}), undefined, {
      document: {addEventListener: (_, callback) => callback(), querySelectorAll: () => [{getAttribute: () => '64'}],
        createElement: () => ({getContext: () => ({drawImage() {}}), toDataURL: () => 'data:image/png;base64,AA=='})},
      XMLSerializer: class { serializeToString() { return '<svg/>'; } },
      btoa: value => Buffer.from(value, 'binary').toString('base64'),
      Image: class { set src(_) { this.onload(); } },
      setTimeout() {},
    });
  await state.exportVideo();
  assert.equal(state.audioError('voice', 'media'), violation.message);
  assert.equal(state.notice, violation.message);
});

test('network switching names the destination and preserves edits when cancelled', () => {
  let message;
  const state = studio({network: 'instagram', networkUrls: {youtube: '/youtube'}, vocab: {networkLabels: {youtube: 'YouTube Shorts'}}}, undefined,
    value => { message = value; return false; });
  state.dirty = true;
  const event = {target: {value: 'youtube'}};
  state.switchNetwork(event);
  assert.equal(message, 'Discard unsaved changes and switch to YouTube Shorts?');
  assert.equal(event.target.value, 'instagram');
  assert.equal(state.dirty, true);
  assert.equal(state.spec.slides[0].title, 'Test');
});

test('voice and music pickers keep independent levels, fades and mute in the saved payload', () => {
  const state = studio();
  state.normalize();
  assert.equal(state.payload().audio, undefined, 'empty controls must not create audio tracks');
  state.pickAudio('voice', 'choose');
  state.onMediaMessage(selection('narration.wav'));
  state.spec.audio.voice.volume = 0;
  state.spec.audio.voice.fadeOut = 0.5;
  state.pickAudio('music', 'upload');
  state.onMediaMessage(selection('picture.jpg'));
  assert.equal(state.notice, 'Choose audio');
  assert.equal(state.mediaModal.open, true);
  state.onMediaMessage(selection('music.MP3', 'https://other.test'));
  assert.equal(state.spec.audio.music.media, '');
  state.onMediaMessage(selection('music.MP3'));
  assert.equal(state.spec.audio.music.volume, 0.3);
  assert.equal(state.spec.audio.voice.media, 'narration.wav');
  assert.equal(state.payload().audio.voice.volume, 0);
  assert.equal(state.payload().audio.voice.fadeOut, 0.5);
  assert.equal(state.payload().audio.ducking, true);
  state.spec.audio.voice.media = '';
  state.spec.audio.ducking = false;
  assert.equal(state.payload().audio.voice, undefined);
  assert.equal(state.payload().audio.music.media, 'music.MP3');
  assert.equal(state.payload().audio.ducking, false);
  assert.equal(state.spec.slides[0].images[0].media, undefined);
});

test('choosing a rendered video switches preview without changing slide images', () => {
  const state = studio();
  state.pickVideo('choose');
  assert.equal(state.mediaModal.src, '/admin/media');
  state.onMediaMessage(selection('reel.mp4'));
  assert.equal(state.spec.video, 'reel.mp4');
  assert.equal(state.selectedVideo, 'reel.mp4');
  assert.equal(state.previewMode, 'video');
  assert.equal(state.mediaModal.open, false);
  assert.equal(state.spec.slides[0].images[0].media, undefined);
  assert.equal(state.payload().video, 'reel.mp4');
  state.clearVideo();
  assert.equal(state.video, null);
  assert.equal(state.selectedVideo, '');
  assert.equal(state.payload().video, undefined);
});

test('video picker rejects unsupported media and messages from other origins', () => {
  const state = studio();
  state.pickVideo('upload');
  assert.equal(state.mediaModal.src, '/admin/media/new');
  state.onMediaMessage(selection('picture.jpg'));
  assert.equal(state.notice, 'Choose a video');
  assert.equal(state.mediaModal.open, true);
  assert.equal(state.spec.video, undefined);
  state.onMediaMessage(selection('reel.mp4', 'https://other.test'));
  assert.equal(state.spec.video, undefined);
  state.onMediaMessage(selection('reel.WEBM'));
  assert.equal(state.spec.video, 'reel.WEBM');
});

test('image picker still writes its own cell and ignores late selections', () => {
  const state = studio();
  state.pickMedia(0, 0, 'choose');
  state.onMediaMessage(selection('photo.jpg'));
  assert.equal(state.spec.slides[0].images[0].media, 'photo.jpg');
  assert.equal(state.spec.video, undefined);
  state.onMediaMessage(selection('late.jpg'));
  assert.equal(state.spec.slides[0].images[0].media, 'photo.jpg');
});

test('an attached render opens in video mode and preview refreshes its media URL', async () => {
  const video = {name: 'reel.mp4', url: '/media/reel.mp4'};
  let nextVideo = video;
  const state = studio({spec: {video: 'reel.mp4', slides: [{title: 'Test'}]}, video},
    async () => ({ok: true, json: async () => ({slides: ['<svg/>'], video: nextVideo})}));
  assert.equal(state.previewMode, 'video');
  assert.equal(state.video.url, '/media/reel.mp4');
  state.videoError = true;
  await state.preview();
  assert.equal(state.live.state, 'ok');
  assert.equal(state.videoError, true, 'editing slides must not hide an existing playback error');
  nextVideo = {name: 'replacement.webm', url: '/media/replacement.webm'};
  state.spec.video = 'replacement.webm';
  await state.preview();
  assert.equal(state.video.url, '/media/replacement.webm');
  assert.equal(state.selectedVideo, 'replacement.webm');
  assert.equal(state.videoError, false);
  nextVideo = null;
  state.spec.video = 'missing.mp4';
  await state.preview();
  assert.equal(state.video, null);
  assert.equal(state.selectedVideo, 'missing.mp4');
  assert.equal(state.slides.length, 1);
});

const draftModule = 'data:text/javascript,' + encodeURIComponent(`
  export const draftCarousel = spec => spec;
  export const reconcileJson = (target, spec) => spec.slides.forEach((slide, i) => Object.assign(target.slides[i], slide));
  export const equalJson = (a, b) => JSON.stringify(a) === JSON.stringify(b);
  export const historyDirection = event => event.inputType === 'historyUndo' ? 'undo' : undefined;
  export const mapOffset = (old, next) => index => index + next.length - old.length;
  export const calls = {};
  export function openDraft({view, status}) {
    Object.assign(calls, {view, status, closed: false, saved: false, flushed: false, direction: null});
    status('connected');
    return {
      capture() { if (!view.wait()) view.read(); },
      history: async direction => { calls.direction = direction; return calls.changed; },
      flush: async () => { calls.flushed = true; return calls.saved; },
      close() { calls.closed = true; },
    };
  }
`);

test('automatic entry respects the site setting and defers to recovery', async () => {
  const storage = recoveryStorage();
  const classic = studioWithRecovery(storage, {draftModule});
  const enabled = studioWithRecovery(storage, {draftModule, autoJoin: true});
  classic.editTitle('To recover');
  const pending = studioWithRecovery(storage, {draftModule, autoJoin: true});
  await new Promise(setImmediate);
  assert.equal(classic.state.draftActive, false);
  assert.equal(enabled.state.draftActive, true);
  assert.equal(enabled.state.draftState, 'connected');
  assert.equal(pending.state.draftActive, false);
  assert.equal(JSON.parse(pending.state.recovery.value).slides[0].title, 'To recover');
});

test('idle live polls reuse a snapshot, invalidate it on edit, and wait for gestures', async () => {
  const {state, editTitle} = studioWithRecovery(null, {draftModule, recoveryKey: null});
  const original = state.payload.bind(state);
  let clones = 0;
  state.payload = () => { ++clones; return original(); };
  await state.toggleDraft();
  const {calls: {view}} = await import(draftModule);
  const initial = view.read();
  for (let poll = 0; poll < 10; poll++) {
    assert.equal(view.wait(), false);
    assert.equal(view.read(), initial);
  }
  assert.equal(clones, 1);
  editTitle('Local');
  assert.equal(view.read().slides[0].title, 'Local');
  assert.equal(initial.slides[0].title, 'Test');
  assert.equal(clones, 2);
  for (const [object, key, active, inactive] of [
    [state, 'dragIndex', 0, null], [state, '_drag', {}, null],
    [state.mediaModal, 'open', true, false], [state.effectModal, 'open', true, false],
  ]) {
    object[key] = active;
    assert.equal(view.wait(), true);
    object[key] = inactive;
    assert.equal(view.wait(), false);
  }
  state.draftComposition(true);
  assert.equal(view.wait(), true);
  state.draftComposition(false);
  assert.equal(view.wait(), false);
});

test('a remote reorder follows the open slide and preserves its selection through Alpine rendering', async () => {
  const field = {
    value: 'Title', selectionStart: 1, selectionEnd: 3, selectionDirection: 'backward', scrollTop: 16,
    isConnected: true, setSelectionRange(...range) { this.range = range; },
  };
  const document = {addEventListener: (_, listener) => listener(), activeElement: field, body: {}};
  field.focus = options => {
    assert.deepEqual(options, {preventScroll: true});
    document.activeElement = field;
  };
  const {state, specChanged} = studioWithRecovery(recoveryStorage(), {
    draftModule, spec: {slides: [{title: 'Title'}, {title: 'Other'}]},
  }, undefined, {document});
  await state.toggleDraft();
  const key = state.slideKey(state.spec.slides[0]);
  state._editObj = state.spec.slides[0];
  state.textPop.open = true;
  const {calls: {view}} = await import(draftModule);
  state.$nextTick = fn => {
    document.activeElement = document.body;
    field.value = 'New Title';
    field.scrollTop = 0;
    fn();
  };
  view.apply({slides: [{title: 'Other'}, {title: 'New Title'}]}, [1, 0]);
  specChanged();
  assert.equal(state.slideKey(state.spec.slides[1]), key);
  assert.equal(state.textPop.open, true);
  assert.notEqual(state.slideKey(state.spec.slides[0]), key);
  assert.deepEqual(state.slidesOpen, [false, true]);
  assert.deepEqual(field.range, [5, 7, 'backward']);
  assert.equal(field.scrollTop, 16);
  assert.equal(state.dirty, false);
  assert.equal(view.read().slides[1].title, 'New Title');

  field.isConnected = false;
  view.apply({slides: [{title: 'Other'}]}, [0]);
  assert.equal(document.activeElement, document.body);
  assert.equal(state.textPop.open, false);
  assert.deepEqual(state.slidesOpen, [false]);
  state.view = 'source';
  state.$refs = {source: {value: ''}};
  view.apply({slides: [{title: 'Other'}, {title: 'New'}]}, [0, -1]);
  assert.equal(JSON.parse(state.sourceText()).slides[1].title, 'New');
  assert.deepEqual(state.slidesOpen, [false, false]);
  assert.equal(state.spec.slides.length, 1, 'source edits are adopted on return to the visual editor');
  state.slidesOpen[1] = true;
  state.setView('visual');
  assert.deepEqual(state.slidesOpen, [false, true]);
  view.apply({slides: [{title: 'Other'}, {title: 'Newer'}, {title: 'New'}]}, [0, -1, 1]);
  assert.deepEqual(state.slidesOpen, [false, false, true]);
  view.apply({slides: [{title: 'Other'}, {title: 'New'}, {title: 'Newer'}]}, [0, 2, 1]);
  assert.deepEqual(state.slidesOpen, [false, true, false]);
});

test('a broken source document waits for repair, and failed exit keeps the local copy until saved', async () => {
  const storage = recoveryStorage();
  const {state} = studioWithRecovery(storage, {revision: '1', draftModule}, () => jsonResponse({revision: '2'}));
  await state.toggleDraft();
  const {calls} = await import(draftModule);
  const source = new EventTarget();
  state.$refs = {source};
  state.view = 'source';
  state.ensureSourceEditor();
  source.value = '{';
  source.dispatchEvent(new Event('input'));
  assert.equal(calls.view.wait(), true);
  assert.equal(state.draftState, 'invalid');
  let prevented = false;
  const event = {inputType: 'historyUndo', target: {matches: () => true}, preventDefault() { prevented = true; }};
  await state.draftHistory(event);
  assert.equal(prevented, false);
  source.value = '{"slides":[{"title":"Repaired"}]}';
  source.dispatchEvent(new Event('input'));
  assert.equal(calls.view.wait(), false);
  assert.equal(calls.view.read().slides[0].title, 'Repaired');
  calls.status('pending');
  await state.draftHistory(event);
  assert.equal(prevented, true);
  assert.equal(calls.direction, 'undo');
  await state.toggleDraft();
  assert.equal(calls.closed, true);
  assert.equal(calls.flushed, true);
  assert.equal(state.draftActive, false);
  assert.equal(state.draftState, 'localOnly');
  assert.equal(studioWithRecovery(storage).state.recovery.value, source.value);
  await state.save();
  assert.equal(state.draftState, '');
  assert.equal(studioWithRecovery(storage).state.recovery, null);
});

test('only a local undo in an editable field creates a recovery copy', async () => {
  const storage = recoveryStorage();
  const {state} = studioWithRecovery(storage, {draftModule});
  await state.toggleDraft();
  const {calls} = await import(draftModule);
  const event = {
    inputType: 'historyUndo', target: {matches: selector => selector.includes('textarea')},
    preventDefault() { this.defaultPrevented = true; },
  };
  calls.changed = false;
  for (const skip of [{isComposing: true}, {defaultPrevented: true}, {target: {matches: () => false}}, {inputType: 'insertText'}]) {
    await state.draftHistory({...event, ...skip});
    assert.equal(calls.direction, null);
  }
  state.draftState = 'stale';
  await state.draftHistory({...event});
  assert.equal(calls.direction, null);
  state.draftState = 'connected';
  await state.draftHistory({...event});
  assert.equal(calls.direction, 'undo');
  assert.equal(state.dirty, false);
  calls.changed = true;
  state.spec.slides[0].title = 'Restored';
  await state.draftHistory(event);
  assert.equal(event.defaultPrevented, true);
  assert.equal(state.dirty, true);
  assert.equal(JSON.parse(studioWithRecovery(storage).state.recovery.value).slides[0].title, 'Restored');
});

test('repairing JSON to the saved value clears recovery even without a new server revision', async () => {
  const storage = recoveryStorage();
  const {state} = studioWithRecovery(storage, {draftModule});
  await state.toggleDraft();
  const {calls} = await import(draftModule);
  const source = new EventTarget();
  source.value = JSON.stringify(calls.view.read());
  state.$refs = {source};
  state.view = 'source';
  state.ensureSourceEditor();
  source.dispatchEvent(new Event('input'));
  assert.equal(state.dirty, true);
  calls.status('offline');
  assert.equal(state.dirty, true);
  calls.status('connected');
  assert.equal(state.dirty, false);
  assert.equal(studioWithRecovery(storage).state.recovery, null);
  calls.status('updated');
  calls.status('connected');
  assert.equal(state.draftState, 'updated');
  const violations = [{path: 'slides', message: 'A slide is required'}];
  calls.status('invalid', violations);
  assert.equal(state.draftState, 'invalid');
  assert.deepEqual(state.violations, violations);
});

test('leaving a clean room or a successful flush shows no local-only warning', async () => {
  const {state, editTitle} = studioWithRecovery(recoveryStorage(), {draftModule});
  await state.toggleDraft();
  const {calls} = await import(draftModule);
  await state.toggleDraft();
  assert.equal(state.draftState, '');
  await state.toggleDraft();
  editTitle('Local changes');
  calls.saved = true;
  await state.toggleDraft();
  assert.equal(state.draftState, '');
  await state.toggleDraft();
  calls.status('stale');
  await state.toggleDraft();
  assert.equal(calls.flushed, false);
  assert.equal(state.draftState, 'localOnly');
});

test('Studio releases live presence on navigation but keeps it across back-forward cache suspension', async () => {
  const {state} = studioWithRecovery(null, {draftModule});
  state._draftHide({persisted: false});
  await state.toggleDraft();
  const {calls} = await import(draftModule);
  state._draftHide({persisted: true});
  assert.equal(calls.closed, false);
  state._draftHide({persisted: false});
  assert.equal(calls.closed, true);
});

test('moving a title converts it to a bounded text box in the shared deck', async () => {
  const {state, specChanged} = studioWithRecovery(recoveryStorage(), {draftModule});
  await state.toggleDraft();
  const {calls} = await import(draftModule);
  const slide = state.spec.slides[0];
  const selection = {
    slide, field: 'title', geom: {width: 0.75, size: 0.08, color: ''}, x0: 0.1, y0: 0.2,
    block: {ownerSVGElement: {viewBox: {baseVal: {width: 1000, height: 1000}}}, setAttribute() {}},
    bounds: {x: 0.1, y: 0.2, width: 0.75, height: 0.08},
  };
  state.commitTextPosition(selection, {x: 0.4, y: 1});
  specChanged();
  const shared = calls.view.read().slides[0];
  assert.equal(shared.title, undefined);
  assert.deepEqual(shared.texts, [{content: 'Test', x: 0.25, y: 0.95, width: 0.75, size: 0.08, font: 'heading'}]);
});

test('a save during the module import cannot race automatic entry with a classic write', async () => {
  const requests = [];
  const {state} = studioWithRecovery(null, {draftModule, autoJoin: true}, url => requests.push(url));
  await state.save();
  await new Promise(setImmediate);
  assert.equal(state.draftActive, true);
  assert.deepEqual(requests, []);
});

test('an issue is placed in the words of the form, whatever its depth', () => {
  const {placeOf} = studio();

  assert.equal(placeOf('slides[1].texts[0].width'), 'Slide 2 · Free text 1 · Width');
  assert.equal(placeOf('slides[0].title'), 'Slide 1 · Title');
  assert.equal(placeOf('slides'), 'Slides');
  assert.equal(placeOf('palette.bg'), 'Colours · Background');
  assert.equal(placeOf('slides[10].unheardOf'), 'Slide 11 · unheardOf', 'a field without words goes by its own name');
});

test('a value reads as a word, or as itself until it has one', () => {
  const {word} = studio();

  assert.equal(word('intro-outro'), 'First and last slides');
  assert.equal(word('diagonal'), 'diagonal');
  assert.equal(studio({messages: undefined}).word('left'), 'left');
});

test('the studio names what it edits like the form does', () => {
  const state = studio({backgroundEffects: [{key: 'none', label: 'None', category: 'Basic'}, {key: 'dots', label: 'Dots', category: 'Dots & Lines'}]});

  const labels = ['new', 'title', 'texts.2'].map((ref) => { state.textPop.ref = ref; return state.textPopLabel; });
  assert.deepEqual(labels, ['New text', 'Title', 'Free text 3']);

  assert.equal(state.slideEffectLabel({}), 'Inherit — None');
  assert.equal(state.slideEffectLabel({background: 'dots'}), 'Dots');
  state.effectModal.target = 0;
  assert.deepEqual(state.effectsInTab.map((effect) => effect.label), ['Inherit deck', 'None', 'Dots']);

  state.spec.palette = {bg: '#ffffff'};
  assert.deepEqual(state.suggestedColors.map((color) => color.name), ['Colours · Background']);

  state.$nextTick = () => {};
  const slide = state.spec.slides[0];
  delete slide.texts;
  state.addText(slide);
  assert.equal(slide.texts[0].content, 'Text');
  assert.equal(state.openText, slide.texts[0], 'a new text opens on its settings');
});

function box(left, top, width, height) {
  return {left, top, right: left + width, bottom: top + height, width, height};
}

/** A studio with two rendered slides beside a panel that scrolls on its own. */
function studioWithPanel(slides, globals = {}) {
  const panel = {scrollTop: 100, getBoundingClientRect: () => box(800, 170, 450, 600)};
  const settings = {rect: box(820, 1500, 400, 300), closest: selector => selector === 'aside' ? panel : null, getBoundingClientRect() { return this.rect; }};
  const deck = {scrollLeft: 0, getBoundingClientRect: () => box(24, 200, 760, 520)};
  const blocks = {};
  const canvases = slides.map((_, index) => ({
    rect: box(24 + index * 410, 220, 390, 488),
    closest: () => deck,
    getBoundingClientRect() { return this.rect; },
    querySelectorAll: () => Object.values(blocks[index] ?? {}),
    querySelector: selector => blocks[index]?.[/data-rp-edit="([^"]+)"/.exec(selector)?.[1]] ?? null,
  }));
  const timers = new Map();
  const document = {
    addEventListener: (_, callback) => callback(),
    getElementById: id => id.startsWith('rp-slide-canvas-') ? canvases[id.slice(16)] : (id.startsWith('rp-slide-item-') ? settings : null),
    querySelector: selector => ({'.deck': deck, 'aside [aria-current]': settings})[selector],
    querySelectorAll: () => [],
  };
  const state = studio({spec: {slides}}, undefined, undefined, {
    document, innerHeight: 725,
    setTimeout: callback => { const id = timers.size + 1; timers.set(id, callback); return id; },
    clearTimeout: id => timers.delete(id),
    performance: {now: () => 1000},
    ...globals,
  });
  state.$nextTick = callback => callback();
  state.normalize();
  state._previewTargets = state.previewTargets();
  const draw = (index, ref) => {
    const block = {
      isConnected: true, setAttribute() {}, removeAttribute() {}, focus() {},
      matches: () => true, closest: selector => selector === '.slide-canvas' ? canvases[index] : block,
      getAttribute: () => ref, getBBox: () => ({x: 100, y: 50, width: 200, height: 100}),
      getBoundingClientRect: () => box(60, 240, 200, 100),
      ownerSVGElement: canvasSvg(),
      querySelector: () => ({getAttribute: name => ({'font-size': '110', y: '140.2', textLength: '300'})[name] ?? null}),
      querySelectorAll: () => [{getAttribute: () => '300'}],
    };
    (blocks[index] ??= {})[ref] = block;
    return block;
  };
  return {state, panel, settings, deck, canvases, draw, elapse: () => { const due = [...timers.values()]; timers.clear(); due.forEach(callback => callback()); }};
}

test('a text selected on its slide opens its settings and scrolls the panel only when they are out of sight', () => {
  const {state, panel, settings, draw} = studioWithPanel([{title: 'Cover'}, {texts: [{content: 'First'}, {content: 'Second'}]}]);
  const [first, second] = state.spec.slides[1].texts;

  state.canvasTextFocus(1, {target: draw(1, 'texts.1')});
  assert.deepEqual(Array.from(state.slidesOpen), [false, true]);
  assert.equal(state.openText, second);
  assert.equal(state.isCurrentText(state.spec.slides[1], second), true);
  assert.equal(state.isCurrentText(state.spec.slides[1], first), false);
  assert.equal(state.isCurrentText(state.spec.slides[1]), false, 'the stack is not what is selected');
  assert.equal(panel.scrollTop, 1414, 'the settings come to the top of the panel');

  settings.rect = box(820, 170, 400, 555);
  state.revealSelection();
  assert.equal(panel.scrollTop, 1414, 'settings filling the visible panel stay in place');
  settings.rect = box(820, 169, 400, 300);
  state.revealSelection();
  assert.equal(panel.scrollTop, 1397, 'settings cut at the top come back');
  settings.rect = box(820, 300, 400, 426);
  state.revealSelection();
  assert.equal(panel.scrollTop, 1511, 'settings below the viewport come up, even inside the panel');

  state.canvasTextFocus(0, {target: draw(0, 'title')});
  assert.equal(state.isCurrentText(state.spec.slides[0]), true);
  assert.equal(state.isCurrentText(state.spec.slides[1]), false, 'the stack of another slide is not selected');
  assert.equal(state.openText, second, 'selecting the stack leaves the free texts as they were');
});

test('settings below a short panel come up although the viewport is taller', () => {
  const {state, panel, settings} = studioWithPanel([{texts: [{content: 'One'}]}], {innerHeight: 2000});
  settings.rect = box(820, 600, 400, 171);
  state.revealSelection();
  assert.equal(panel.scrollTop, 514);
});

test('focusing a text in the panel outlines it on its slide, once the preview has drawn it', () => {
  const {state, deck, canvases, draw} = studioWithPanel([{title: 'Cover'}, {texts: [{content: 'First'}]}]);
  const text = state.spec.slides[1].texts[0];
  const block = draw(1, 'texts.0');
  canvases[1].rect = box(500, 220, 390, 488);

  state.selectFromPanel(1, text);
  assert.equal(state.textSelection.block, block);
  assert.equal(state.textSelection.outline.left, '10%');
  assert.equal(deck.scrollLeft, 476, 'the slide comes into view');
  const selected = state.textSelection;
  state.selectFromPanel(1, text);
  assert.equal(state.textSelection, selected, 'moving between its controls keeps the selection');

  state.selectFromPanel(0, null, 'title');
  assert.equal(state.textSelection.outline, null, 'nothing is outlined before the title is drawn');
  assert.equal(state.isCurrentText(state.spec.slides[0]), true);
  state.editSelectedText();
  assert.equal(state.textPop.open, false);
  state.canvasKey(0, {key: 'ArrowRight', currentTarget: canvases[0], preventDefault: () => assert.fail('no block to move')});
  const title = draw(0, 'title');
  state.syncCanvas(0, canvases[0], true);
  assert.equal(state.textSelection.block, title);
  assert.equal(state.textSelection.field, 'title');

  state.spec.slides[0].title = ' ';
  state.syncCanvas(0, canvases[0], true);
  assert.equal(state.textSelection.outline, null, 'an emptied text loses its outline');
  state.spec.slides[0].title = 'Retyped';
  state.syncCanvas(0, canvases[0], true);
  assert.equal(state.textSelection.block, title, 'and finds it back once retyped');

  state.selectFromPanel(0, null, 'tagline');
  assert.equal(state.textSelection.field, 'tagline', 'the fields of the stack are told apart');

  state.spec.slides.push({title: 'Not drawn yet', texts: []});
  state.selectFromPanel(2, null, 'title');
  assert.equal(state.isCurrentText(state.spec.slides[2]), true, 'a slide the preview has not drawn can be edited too');
});

test('the panel leaves the preview alone while it places a text, crops an image or shows the video', () => {
  for (const mode of [{placingText: true}, {crop: {}}, {previewMode: 'video'}]) {
    const {state, draw} = studioWithPanel([{texts: [{content: 'First'}]}]);
    draw(0, 'texts.0');
    Object.assign(state, mode);
    state.selectFromPanel(0, state.spec.slides[0].texts[0]);
    assert.equal(state.textSelection, null);
  }
});

test('the panel stays on the selected text while the pointer crosses other slides', () => {
  const {state, panel, draw, elapse} = studioWithPanel([{title: 'Cover'}, {texts: [{content: 'First'}]}]);
  const block = draw(1, 'texts.0');
  const event = {button: 0, pointerId: 1, clientX: 100, clientY: 100, preventDefault() {}, target: block, currentTarget: {focus() {}}};

  state.hoverSlide(1);
  state.deckTextDown(1, event);
  panel.scrollTop = 0;
  elapse();
  assert.equal(panel.scrollTop, 0, 'pressing a text cancels the pending reveal of its slide');
  state._drag = null;

  state.hoverSlide(0);
  elapse();
  assert.deepEqual(Array.from(state.slidesOpen), [false, true]);

  const background = {target: {closest: () => null}, currentTarget: {querySelector: () => null}};
  state.deckTextClick(0, background);
  assert.equal(state.textSelection, null);
  assert.deepEqual(Array.from(state.slidesOpen), [true, false], 'clicking a slide shows its settings');
  assert.equal(panel.scrollTop, 1314);
  state.deckTextClick(0, background);
  assert.equal(panel.scrollTop, 1314, 'clicking the open slide leaves the panel in place');

  state.hoverSlide(1);
  elapse();
  assert.deepEqual(Array.from(state.slidesOpen), [false, true], 'hovering works again without a selection');
  state.hoverSlide(0);
  elapse();
  assert.deepEqual(Array.from(state.slidesOpen), [true, false]);
  state.hoverSlide(7);
  elapse();
  assert.deepEqual(Array.from(state.slidesOpen), [true, false], 'a slide removed since the preview is ignored');
});

test('the inline editor sits beside the text it sizes, or below or above it without room', () => {
  const {state} = studioWithPanel([{}], {innerWidth: 1290});
  const position = (text, slide) => ({...state.textPopPosition(text, slide)});

  assert.deepEqual(position(box(60, 240, 200, 100), box(24, 220, 390, 488)), {left: 422, top: 240}, 'right of the slide');
  assert.deepEqual(position(box(120, 240, 200, 100), box(80, 220, 408, 488)), {left: 480, top: 240}, 'over the slide edge, inside the deck');
  assert.deepEqual(position(box(480, 700, 200, 20), box(434, 220, 390, 488)), {left: 122, top: 437}, 'left of the slide, inside the viewport');
  assert.deepEqual(position(box(336, 240, 400, 100), box(200, 220, 390, 488)), {left: 24, top: 240}, 'the gap is enough on the left too');
  assert.deepEqual(position(box(335, 240, 400, 100), box(200, 220, 390, 488)), {left: 335, top: 348});
  assert.deepEqual(position(box(273, 337, 200, 100), box(200, 220, 390, 488)), {left: 273, top: 445}, 'exactly fits below');
  assert.deepEqual(position(box(480, -40, 200, 100), box(434, -60, 390, 488)), {left: 122, top: 8});
  assert.deepEqual(position(box(272, 240, 200, 100), box(200, 220, 390, 488)), {left: 480, top: 240}, 'the gap is enough');
  assert.deepEqual(position(box(273, 240, 200, 100), box(200, 220, 390, 488)), {left: 273, top: 348}, 'below');
  assert.deepEqual(position(box(273, 340, 200, 98), box(200, 220, 390, 488)), {left: 273, top: 52}, 'above');
  assert.deepEqual(position(box(273, 100, 200, 500), box(200, 90, 390, 520)), {left: 273, top: 8});
});

test('the inline editor stays inside a phone', () => {
  const {state, deck} = studioWithPanel([{}], {innerWidth: 390, innerHeight: 800});
  deck.getBoundingClientRect = () => box(16, 200, 358, 520);
  assert.deepEqual({...state.textPopPosition(box(150, 240, 200, 60), box(16, 220, 390, 488))}, {left: 78, top: 308});
  assert.deepEqual({...state.textPopPosition(box(-20, 240, 300, 60), box(-60, 220, 390, 488))}, {left: 8, top: 308});
});

test('the inline editor sizes a free text alone, and says when a scale is shared', () => {
  const {state, draw} = studioWithPanel([{title: 'Cover', paragraph: 'Body', layout: 'top'}, {texts: [{content: 'First'}, {content: 'Second'}]}],
    {innerWidth: 1290});
  let focused = 0;
  state.$refs = {textPopField: {focus: () => { focused += 1; }}};
  const [cover, slide] = state.spec.slides;
  assert.equal(state.editedText, null);
  assert.equal(state.editedStack, null);

  state.editSelectedText();
  assert.equal(state.textPop.open, false, 'nothing is selected yet');
  state.selectText(1, draw(1, 'texts.1'));
  state.editSelectedText();
  assert.deepEqual({...state.textPop}, {open: true, ref: 'texts.1', left: 480, top: 240});
  assert.equal(state.editedText, slide.texts[1]);
  assert.equal(state.editedStack, null);
  const revealed = [];
  state.revealControl = (...args) => revealed.push(args);
  state.openEditedSettings();
  assert.equal(state.textPop.open, false);
  assert.equal(state.openText, slide.texts[1]);

  state.selectText(0, draw(0, 'title'));
  state.editSelectedText();
  assert.equal(state.editedText, null);
  assert.equal(state.editedStack, cover);
  state.openEditedSettings();
  assert.deepEqual(revealed, [[1, '.free-text', 1, 'input[type="range"]'], [0, '.stack-text', 0, 'input[type="range"]']]);

  state.editSelectedText();
  focused = 0;
  state.freeEditedField();
  const freed = cover.texts[0];
  assert.equal(cover.title, '');
  assert.equal(freed.content, 'Cover');
  assert.equal(state.editedText, freed, 'the editor goes on with the converted text');
  assert.equal(state.textPopLabel, 'Free text 1');
  assert.equal(state.openText, freed);
  assert.equal(state.isCurrentText(cover, freed), true);
  assert.equal(focused, 1);
  state.editValue = 'Still typing';
  assert.equal(freed.content, 'Still typing');
  assert.equal(cover.paragraph, 'Body');
});

test('adding, duplicating, restoring or opening the settings of a free text focuses its own card', () => {
  const {state} = studioWithPanel([{}, {texts: [{content: 'First'}, {content: 'Second'}]}]);
  const slide = state.spec.slides[1];
  const trigger = {focus() {}};
  const revealed = [];
  state.revealControl = (...args) => revealed.push([...args, state.openText.content]);

  state.addText(slide);
  state.duplicateText(1, 0);
  state.removeText(slide, 1);
  state.undoRemoveText();
  state.actionMenu = {slide, text: slide.texts[0], trigger};
  state.runCanvasAction('textSettings');
  assert.deepEqual(revealed, [
    [1, '.free-text', 2, 'textarea', 'Text'],
    [1, '.free-text', 3, 'textarea', 'First'],
    [1, '.free-text', 1, 'textarea', 'Second'],
    [1, '.free-text', 0, 'input[type="range"]', 'First'],
  ]);
});

test('a stack field turned into a free text brings its new settings into view', () => {
  const {state, panel} = studioWithPanel([{tagline: 'Kicker', title: ' '}]);
  assert.equal(state.freeTextFromField(0, 'title'), undefined, 'a blank field has nothing to convert');
  assert.equal(state.textSelection, null);
  assert.equal(state.openText, null);
  assert.equal(panel.scrollTop, 100);

  const freed = state.freeTextFromField(0, 'tagline');
  assert.equal(state.openText, freed);
  assert.equal(panel.scrollTop, 1414);
});

test('a text dragged on its slide opens its settings once dropped', () => {
  const {state, panel, draw} = studioWithPanel([{title: 'Cover'}, {texts: [{content: 'First', x: 0.1, y: 0.1, width: 0.3}]}]);
  const block = draw(1, 'texts.0');
  const currentTarget = {focus() {}, setPointerCapture() {}};
  const event = {button: 0, pointerId: 1, clientX: 100, clientY: 100, preventDefault() {}, target: block, currentTarget};
  state._showAlignmentGuides = () => ({columns: [], rows: [], overlay: {remove() {}}});
  state.deckTextDown(1, event);
  state.deckTextMove({...event, clientX: 140, altKey: true});
  state.deckTextUp(event);

  assert.equal(state.openText, state.spec.slides[1].texts[0]);
  assert.deepEqual(Array.from(state.slidesOpen), [false, true]);
  assert.equal(panel.scrollTop, 1414);
});

test('the arrow keys leave the selected text alone while a text is placed or an image cropped', () => {
  for (const mode of [{placingText: true}, {crop: {}}]) {
    const {state, canvases, draw} = studioWithPanel([{texts: [{content: 'First'}]}]);
    state.selectText(0, draw(0, 'texts.0'));
    Object.assign(state, mode);
    state.canvasKey(0, {key: 'ArrowRight', currentTarget: canvases[0], preventDefault: () => assert.fail('nothing moves')});
    state.textSelection = null;
    state.canvasTextFocus(0, {target: draw(0, 'texts.0')});
    assert.equal(state.textSelection, null, 'nor does it take the focus');
  }
});

test('one free text is open at a time, and the stack settings show with a stack to act on', () => {
  const {state} = studioWithPanel([{texts: [{content: 'First'}, {content: 'Second'}]}]);
  const [first, second] = state.spec.slides[0].texts;
  state.toggleText(first);
  assert.equal(state.openText, first);
  state.toggleText(second);
  assert.equal(state.openText, second);
  state.toggleText(second);
  assert.equal(state.openText, null);

  assert.equal(state.hasStackText({}), false);
  assert.equal(state.hasStackText({title: ' ', tagline: '', paragraph: null}), false);
  for (const field of ['title', 'tagline', 'paragraph']) {
    assert.equal(state.hasStackText({[field]: 'Typed'}), true);
  }
});

test('a refused preview or save counts what is left to fix', async () => {
  const violations = [{path: 'slides[0].title', message: 'Empty'}, {path: 'caption', message: 'Too long'}];
  const state = studio({urls: {preview: '/preview', save: '/save'}}, async () => ({ok: false, status: 422, json: async () => ({violations})}),
    undefined, {setTimeout() {}});

  await state.preview();
  assert.deepEqual(state.live, {state: 'bad', text: '2 to fix'});
  assert.deepEqual(state.violations, violations);

  await state.save();
  assert.deepEqual(state.live, {state: 'bad', text: '2 to fix — not saved'});
  assert.equal(state.saveLabel, 'Not saved');
});

test('the studio opens with its texts and names the linked page', () => {
  const state = studio();
  assert.deepEqual(state.live, {state: 'ok', text: 'in sync'});
  assert.deepEqual([state.saveLabel, state.exportLabel, state.exportSvgLabel, state.exportVideoLabel, state.pinLabel],
    ['Save', 'Export .zip', 'Export .svg', 'Slideshow .mp4', 'Pin to Pinterest']);

  assert.equal(state.pageLabel, '—');
  state.spec.page = 'blog/article';
  assert.equal(state.pageLabel, 'blog/article');
  state.spec.page = 'standalone/abc';
  assert.equal(state.pageLabel, 'Standalone');
});

test('a preview that fails tells what the server said, or that it failed', async () => {
  const answers = [async () => ({error: 'Fonts are missing'}), async () => ({}), async () => { throw new Error('offline'); }];
  const state = studio({urls: {preview: '/preview'}}, async () => {
    assert.deepEqual(state.live, {state: 'busy', text: 'rendering…'});
    return {ok: false, status: 500, json: answers.shift()};
  }, undefined, {console: {error() {}}});

  for (const text of ['Fonts are missing', 'preview failed', 'preview failed']) {
    await state.preview();
    assert.deepEqual(state.live, {state: 'bad', text});
  }
});

test('a broken source says where, or only that it is broken', () => {
  const state = studio();
  state.badJson(new SyntaxError('Unexpected token'));
  assert.deepEqual(state.violations, [{path: 'json', message: 'Unexpected token'}]);
  assert.deepEqual(state.live, {state: 'bad', text: 'invalid JSON'});
  state.badJson();
  assert.deepEqual(state.violations, [{path: 'json', message: 'invalid JSON'}]);
});

test('a finished action gives its button back its name', async () => {
  const later = [];
  const state = studio({urls: {save: '/save', exportVideo: '/export-video'}}, async (url) => '/save' === url
    ? {ok: true, json: async () => ({revision: '"1-2"'})}
    : {ok: false, status: 503, json: async () => ({})}, undefined, {
    document: {addEventListener: (_, callback) => callback(), querySelectorAll: () => [{getAttribute: () => '64'}],
      createElement: () => ({getContext: () => ({drawImage() {}}), toDataURL: () => 'data:image/png;base64,AA=='})},
    XMLSerializer: class { serializeToString() { return '<svg/>'; } },
    btoa: value => Buffer.from(value, 'binary').toString('base64'),
    Image: class { set src(_) { this.onload(); } },
    setTimeout(callback) { later.push(callback); },
  });

  await state.save();
  assert.equal(state.saveLabel, 'Saved ✓');
  await state.exportVideo();
  assert.equal(state.exportVideoLabel, 'ffmpeg required');
  assert.equal(state.notice, 'Export failed (503)');

  later.forEach((callback) => callback());
  assert.equal(state.saveLabel, 'Save');
  assert.equal(state.exportVideoLabel, 'Slideshow .mp4');
});
