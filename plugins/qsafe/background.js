'use strict';

const PROTOCOL_VERSION = '1.3';
const STORAGE_KEY = 'qsafeTabState';

/** @type {number|null} */
let attachedTabId = null;
/** @type {Map<number, object>} */
const tabState = new Map();
/** @type {Map<number, string>} main CDP frame id per tab */
const mainFrameIds = new Map();
/** @type {Map<number, Set<string>>} Document requestIds believed to be main-frame */
const mainDocRequestIds = new Map();
/** One-shot bypass-cache reload after attach, keyed by tabId */
const reloadAfterAttach = new Set();
/** Prevent reload loops: tabId -> last reload timestamp */
const lastForcedReloadAt = new Map();

const CLASSICAL_EXACT = new Set([
  'x25519',
  'secp256r1',
  'p256',
  'secp384r1',
  'p384',
  'secp521r1',
  'p521',
]);

function isHttpsUrl(url) {
  try {
    return Boolean(url) && new URL(url).protocol === 'https:';
  } catch (_) {
    return false;
  }
}

function originOf(url) {
  try {
    return new URL(url).origin;
  } catch (_) {
    return '';
  }
}

function normalizeGroup(group) {
  return String(group || '')
    .trim()
    .toLowerCase()
    .replace(/[^a-z0-9]/g, '');
}

/**
 * Classify a negotiated TLS key-exchange group.
 * PQ / hybrids first so X25519MLKEM768 is never treated as classical x25519.
 */
function classifyGroup(group) {
  const raw = String(group || '').trim();
  if (!raw) {
    return { classification: 'unknown', group: '' };
  }
  const norm = normalizeGroup(raw);

  if (norm.includes('mlkem') || norm.includes('kyber')) {
    return { classification: 'safe', group: raw };
  }

  if (CLASSICAL_EXACT.has(norm) || norm.startsWith('ffdhe')) {
    return { classification: 'warn', group: raw };
  }

  return { classification: 'unknown', group: raw };
}

function defaultState(partial) {
  return Object.assign(
    {
      classification: 'unknown',
      group: '',
      protocol: '',
      keyExchange: '',
      cipher: '',
      url: '',
      detail: '',
      updatedAt: Date.now(),
    },
    partial || {}
  );
}

async function persistAll() {
  const obj = {};
  for (const [tabId, state] of tabState.entries()) {
    obj[String(tabId)] = state;
  }
  try {
    await chrome.storage.session.set({ [STORAGE_KEY]: obj });
  } catch (_) {
    // storage.session may be unavailable in older builds; in-memory still works.
  }
}

async function setTabState(tabId, partial) {
  const prev = tabState.get(tabId) || defaultState();
  const next = defaultState(Object.assign({}, prev, partial, { updatedAt: Date.now() }));
  tabState.set(tabId, next);
  await persistAll();
  await notifyTab(tabId, next);
  return next;
}

async function notifyTab(tabId, state) {
  try {
    await chrome.tabs.sendMessage(tabId, {
      type: 'qsafe:status',
      classification: state.classification,
      group: state.group,
      protocol: state.protocol,
      detail: state.detail,
    });
  } catch (_) {
    // Content script may not be injected yet.
  }
}

function getTabState(tabId) {
  return tabState.get(tabId) || defaultState({ detail: 'No TLS group observed yet. Refresh the HTTPS page.' });
}

function hasResolvedGroup(tabId) {
  const state = tabState.get(tabId);
  return Boolean(state && state.group && (state.classification === 'warn' || state.classification === 'safe'));
}

async function detach(tabId) {
  const target = { tabId };
  try {
    await chrome.debugger.detach(target);
  } catch (_) {
    // Already detached or never attached.
  }
  if (attachedTabId === tabId) {
    attachedTabId = null;
  }
  reloadAfterAttach.delete(tabId);
}

async function maybeForceReload(tabId, reason) {
  if (hasResolvedGroup(tabId)) {
    return;
  }
  const now = Date.now();
  const last = lastForcedReloadAt.get(tabId) || 0;
  if (now - last < 8000) {
    return;
  }
  if (!reloadAfterAttach.has(tabId)) {
    return;
  }
  reloadAfterAttach.delete(tabId);
  lastForcedReloadAt.set(tabId, now);
  await setTabState(tabId, {
    detail: reason || 'Reloading once (bypass cache) to capture main-document TLS details…',
  });
  try {
    await chrome.tabs.reload(tabId, { bypassCache: true });
  } catch (err) {
    const message = err && err.message ? err.message : String(err);
    await setTabState(tabId, {
      detail: 'Could not auto-reload to capture TLS details: ' + message,
    });
  }
}

async function attach(tabId) {
  if (attachedTabId === tabId) {
    return true;
  }
  if (attachedTabId != null) {
    await detach(attachedTabId);
  }

  try {
    await chrome.debugger.attach({ tabId }, PROTOCOL_VERSION);
  } catch (err) {
    const message = err && err.message ? err.message : String(err);
    attachedTabId = null;
    await setTabState(tabId, {
      classification: 'unknown',
      group: '',
      protocol: '',
      detail:
        message.includes('Another debugger') || message.includes('debugger is already attached')
          ? 'Cannot determine TLS group: DevTools or another debugger owns this tab.'
          : 'Debugger attach failed: ' + message,
    });
    return false;
  }

  attachedTabId = tabId;
  reloadAfterAttach.add(tabId);

  try {
    await chrome.debugger.sendCommand({ tabId }, 'Page.enable');
    await chrome.debugger.sendCommand({ tabId }, 'Network.enable', {
      maxPostDataSize: 0,
    });
    // Avoid serving a disk/SW cached document without securityDetails when we reload.
    try {
      await chrome.debugger.sendCommand({ tabId }, 'Network.setCacheDisabled', {
        cacheDisabled: true,
      });
    } catch (_) {
      // Optional.
    }
    const frameTree = await chrome.debugger.sendCommand({ tabId }, 'Page.getFrameTree');
    const mainId =
      frameTree && frameTree.frameTree && frameTree.frameTree.frame
        ? frameTree.frameTree.frame.id
        : null;
    if (mainId) {
      mainFrameIds.set(tabId, mainId);
    }
    mainDocRequestIds.set(tabId, new Set());
  } catch (err) {
    const message = err && err.message ? err.message : String(err);
    await setTabState(tabId, {
      classification: 'unknown',
      detail: 'CDP setup failed: ' + message,
    });
    await detach(tabId);
    return false;
  }

  await setTabState(tabId, {
    classification: 'unknown',
    group: '',
    protocol: '',
    detail: 'Debugger attached. Capturing TLS details…',
  });

  // The main-document response often already finished before attach. Force one reload.
  setTimeout(() => {
    maybeForceReload(tabId, 'Reloading once (bypass cache) to capture main-document TLS details…');
  }, 400);

  return true;
}

function extractSecurity(response) {
  const details = response && response.securityDetails;
  if (!details) {
    return null;
  }
  return {
    protocol: details.protocol || '',
    keyExchange: details.keyExchange || '',
    group: details.keyExchangeGroup || '',
    cipher: details.cipher || '',
  };
}

function isMainDocumentEvent(tabId, params) {
  if (!params || params.type !== 'Document') {
    return false;
  }
  const tracked = mainDocRequestIds.get(tabId);
  if (tracked && params.requestId && tracked.has(params.requestId)) {
    return true;
  }
  const mainId = mainFrameIds.get(tabId);
  if (mainId && params.frameId) {
    return params.frameId === mainId;
  }
  // Many Document events are top-level; accept when we cannot prove otherwise.
  return true;
}

async function applySecurity(tabId, url, security, sourceLabel) {
  if (!security) {
    return false;
  }

  const classified = classifyGroup(security.group);
  let detail = '';
  if (classified.classification === 'warn') {
    detail = 'Classical-only key exchange — warning bar shown. (' + sourceLabel + ')';
  } else if (classified.classification === 'safe') {
    detail = 'Hybrid or post-quantum key exchange — no warning. (' + sourceLabel + ')';
  } else if (!security.group) {
    detail = 'securityDetails present but keyExchangeGroup empty. (' + sourceLabel + ')';
  } else {
    detail = 'Unrecognized group; no warning (avoid false alarm). (' + sourceLabel + ')';
  }

  // Prefer a resolved warn/safe; don't overwrite those with unknown from a weaker sample.
  const prev = tabState.get(tabId);
  if (
    prev &&
    (prev.classification === 'warn' || prev.classification === 'safe') &&
    classified.classification === 'unknown'
  ) {
    return false;
  }

  await setTabState(tabId, {
    classification: classified.classification,
    group: classified.group || security.group,
    protocol: security.protocol,
    keyExchange: security.keyExchange,
    cipher: security.cipher,
    url,
    detail,
  });

  if (classified.classification === 'warn' || classified.classification === 'safe') {
    reloadAfterAttach.delete(tabId);
  }
  return classified.classification === 'warn' || classified.classification === 'safe';
}

async function handleRequestWillBeSent(tabId, params) {
  if (!params || params.type !== 'Document') {
    return;
  }
  const mainId = mainFrameIds.get(tabId);
  const frameId = params.frameId;
  if (mainId && frameId && frameId !== mainId) {
    return;
  }
  if (!mainDocRequestIds.has(tabId)) {
    mainDocRequestIds.set(tabId, new Set());
  }
  if (params.requestId) {
    mainDocRequestIds.get(tabId).add(params.requestId);
  }
}

async function handleResponseReceived(tabId, params) {
  const response = params && params.response ? params.response : {};
  const url = response.url || '';
  if (!isHttpsUrl(url)) {
    return;
  }

  const security = extractSecurity(response);
  if (!security) {
    if (isMainDocumentEvent(tabId, params)) {
      await setTabState(tabId, {
        classification: 'unknown',
        url,
        detail:
          'Main document had no securityDetails (often cache/service worker). Waiting for same-origin TLS sample or reload…',
      });
    }
    return;
  }

  if (isMainDocumentEvent(tabId, params)) {
    await applySecurity(tabId, url, security, 'main document');
    return;
  }

  // Fallback: same-origin subresource TLS details when Document had none / was missed.
  if (hasResolvedGroup(tabId)) {
    return;
  }
  let tabUrl = '';
  try {
    const tab = await chrome.tabs.get(tabId);
    tabUrl = tab.url || '';
  } catch (_) {
    return;
  }
  if (!tabUrl || originOf(url) !== originOf(tabUrl)) {
    return;
  }
  await applySecurity(tabId, url, security, 'same-origin resource fallback');
}

chrome.debugger.onEvent.addListener((source, method, params) => {
  if (!source || source.tabId == null) {
    return;
  }
  if (method === 'Network.requestWillBeSent') {
    handleRequestWillBeSent(source.tabId, params);
  } else if (method === 'Network.responseReceived') {
    handleResponseReceived(source.tabId, params);
  } else if (method === 'Page.frameNavigated') {
    const frame = params && params.frame;
    if (frame && !frame.parentId) {
      mainFrameIds.set(source.tabId, frame.id);
      mainDocRequestIds.set(source.tabId, new Set());
    }
  }
});

chrome.debugger.onDetach.addListener((source, reason) => {
  if (!source || source.tabId == null) {
    return;
  }
  if (attachedTabId === source.tabId) {
    attachedTabId = null;
  }
  reloadAfterAttach.delete(source.tabId);
  const prev = getTabState(source.tabId);
  setTabState(source.tabId, {
    classification: 'unknown',
    group: '',
    detail:
      reason === 'canceled'
        ? 'Debugger detached (canceled). Close DevTools on this tab, then reload.'
        : 'Debugger detached (' + reason + ').',
    url: prev.url,
  });
});

async function syncActiveTab(tabId, url) {
  if (tabId == null) {
    return;
  }
  if (!isHttpsUrl(url)) {
    if (attachedTabId === tabId) {
      await detach(tabId);
    }
    await setTabState(tabId, {
      classification: 'unknown',
      group: '',
      url: url || '',
      detail: 'Not an HTTPS page; no warning.',
    });
    return;
  }
  await attach(tabId);
}

chrome.tabs.onActivated.addListener(async (activeInfo) => {
  try {
    const tab = await chrome.tabs.get(activeInfo.tabId);
    await syncActiveTab(tab.id, tab.url);
  } catch (_) {
    // Tab may be gone.
  }
});

chrome.tabs.onRemoved.addListener(async (tabId) => {
  tabState.delete(tabId);
  mainFrameIds.delete(tabId);
  mainDocRequestIds.delete(tabId);
  reloadAfterAttach.delete(tabId);
  lastForcedReloadAt.delete(tabId);
  if (attachedTabId === tabId) {
    attachedTabId = null;
  }
  await persistAll();
});

chrome.tabs.onUpdated.addListener(async (tabId, changeInfo, tab) => {
  if (changeInfo.status !== 'loading' && !changeInfo.url) {
    return;
  }
  const [active] = await chrome.tabs.query({ active: true, currentWindow: true });
  if (!active || active.id !== tabId) {
    return;
  }
  await syncActiveTab(tabId, tab.url || changeInfo.url);
});

chrome.webNavigation.onBeforeNavigate.addListener(async (details) => {
  if (details.frameId !== 0) {
    return;
  }
  const [active] = await chrome.tabs.query({ active: true, currentWindow: true });
  if (!active || active.id !== details.tabId) {
    return;
  }
  await syncActiveTab(details.tabId, details.url);
});

chrome.runtime.onMessage.addListener((message, sender, sendResponse) => {
  if (!message || !message.type) {
    return;
  }

  if (message.type === 'qsafe:getStatus') {
    const tabId =
      message.tabId != null
        ? message.tabId
        : sender.tab && sender.tab.id != null
          ? sender.tab.id
          : null;
    if (tabId == null) {
      sendResponse(defaultState({ detail: 'No tab id.' }));
      return;
    }
    sendResponse(getTabState(tabId));
    return;
  }
});

self.qsafeClassifyGroup = classifyGroup;

chrome.tabs.query({ active: true, currentWindow: true }, (tabs) => {
  const tab = tabs && tabs[0];
  if (tab) {
    syncActiveTab(tab.id, tab.url);
  }
});
