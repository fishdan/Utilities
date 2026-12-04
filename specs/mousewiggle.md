# MouseWiggle Tampermonkey script

Add `TamperMonkey/MouseWiggle.user.js`, a userscript that periodically dispatches small synthetic `mousemove` and `pointermove` events so a page's idle detection sees activity, and on a separate timer sends a same-origin `HEAD` ping to `location.href` (`credentials: 'include'`, `cache: 'no-store'`) to help keep the login session alive.

Default `@match` is limited to `fishdan.com` (apex and subdomains, https and http). The file includes a plain-English comment explaining how to edit `@match` in the Tampermonkey dashboard and how to change `INTERVAL_SECONDS` (default 30) and `KEEPALIVE_MINUTES` (default 5). The HEAD ping only talks to the current page. No extra grants.
