# MouseWiggle Tampermonkey script

Add `TamperMonkey/MouseWiggle.user.js`, a userscript that periodically dispatches small synthetic `mousemove` and `pointermove` events so a page's idle detection sees activity.

Default `@match` is limited to `fishdan.com` (apex and subdomains, https and http). The file includes a plain-English comment explaining how to edit `@match` in the Tampermonkey dashboard and how to change `INTERVAL_SECONDS` (default 30). No network calls, no extra grants.
