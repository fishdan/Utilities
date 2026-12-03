(function () {
  'use strict';

  const statusEl = document.getElementById('status');
  const groupEl = document.getElementById('group');
  const protocolEl = document.getElementById('protocol');
  const noteEl = document.getElementById('note');

  function render(state) {
    const classification = (state && state.classification) || 'unknown';
    const group = (state && state.group) || '—';
    const protocol = (state && state.protocol) || '—';
    const detail = (state && state.detail) || '';

    statusEl.className = 'badge ' + classification;
    statusEl.textContent =
      classification === 'warn'
        ? 'classical (warn)'
        : classification === 'safe'
          ? 'post-quantum / hybrid'
          : 'unknown';

    groupEl.textContent = group;
    protocolEl.textContent = protocol;
    noteEl.textContent =
      detail ||
      (classification === 'unknown'
        ? 'Refresh the HTTPS page if you just opened this tab or attached DevTools elsewhere.'
        : classification === 'warn'
          ? 'A warning bar is shown on the page for classical-only key exchange.'
          : 'No warning bar — hybrid or PQ key exchange detected.');
  }

  chrome.tabs.query({ active: true, currentWindow: true }, (tabs) => {
    const tab = tabs && tabs[0];
    if (!tab) {
      render({ classification: 'unknown', detail: 'No active tab.' });
      return;
    }
    chrome.runtime.sendMessage({ type: 'qsafe:getStatus', tabId: tab.id }, (response) => {
      if (chrome.runtime.lastError) {
        render({ classification: 'unknown', detail: chrome.runtime.lastError.message });
        return;
      }
      render(response || { classification: 'unknown' });
    });
  });
})();
