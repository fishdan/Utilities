(function () {
  'use strict';

  const BAR_ID = 'qsafe-warning-bar';
  let dismissedForUrl = null;

  function currentUrl() {
    return location.href;
  }

  function ensureBar() {
    let bar = document.getElementById(BAR_ID);
    if (bar) {
      return bar;
    }

    bar = document.createElement('div');
    bar.id = BAR_ID;
    bar.setAttribute('role', 'status');
    bar.hidden = true;
    bar.innerHTML =
      '<div class="qsafe-warning-text"></div>' +
      '<button type="button" class="qsafe-dismiss" aria-label="Dismiss qSafe warning">Dismiss</button>';

    const mount = () => {
      if (!document.documentElement.contains(bar)) {
        (document.documentElement || document.body).appendChild(bar);
      }
    };
    mount();
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', mount, { once: true });
    }

    bar.querySelector('.qsafe-dismiss').addEventListener('click', () => {
      dismissedForUrl = currentUrl();
      hideBar();
    });

    return bar;
  }

  function hideBar() {
    const bar = document.getElementById(BAR_ID);
    if (bar) {
      bar.hidden = true;
    }
  }

  function showBar(group) {
    if (dismissedForUrl === currentUrl()) {
      return;
    }
    const bar = ensureBar();
    const text = bar.querySelector('.qsafe-warning-text');
    const label = group || 'unknown classical group';
    text.innerHTML =
      '<strong>qSafe:</strong> this site uses classical TLS key exchange (<code>' +
      escapeHtml(label) +
      '</code>) — not post-quantum.';
    bar.hidden = false;
  }

  function escapeHtml(value) {
    return String(value)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  chrome.runtime.onMessage.addListener((message) => {
    if (!message || message.type !== 'qsafe:status') {
      return;
    }
    if (message.classification === 'warn') {
      showBar(message.group);
    } else {
      hideBar();
    }
  });

  // Ask background for current tab status after inject / soft navigations.
  try {
    chrome.runtime.sendMessage({ type: 'qsafe:getStatus' }, (response) => {
      if (chrome.runtime.lastError || !response) {
        return;
      }
      if (response.classification === 'warn') {
        showBar(response.group);
      } else {
        hideBar();
      }
    });
  } catch (_) {
    // Extension context may be invalidated during navigation.
  }

  window.addEventListener('pagehide', () => {
    dismissedForUrl = null;
  });
})();
