# qSafe

Chrome extension that shows an on-page warning bar when the **main document** TLS connection uses a **classical-only** key exchange (for example `x25519`), which is considered quantum-vulnerable for “harvest now, decrypt later” scenarios.

It does **not** warn for post-quantum hybrids such as `X25519MLKEM768`, or for pure PQ groups.

## Important Chrome limitation

Chrome’s normal extension APIs do not expose the negotiated TLS key-exchange group. qSafe v1 uses the **`chrome.debugger`** API (CDP `Network.responseReceived` → `securityDetails.keyExchangeGroup`).

While qSafe is attached to a tab, Chrome shows its yellow **“Debugger attached”** banner. That is expected.

If DevTools (or another debugger) already owns the tab, qSafe cannot attach and will **not** show a false warning.

## Install (unpacked)

1. Open `chrome://extensions`
2. Enable **Developer mode**
3. **Load unpacked** → select this `plugins/qsafe` folder
4. Open an HTTPS site. On first attach, qSafe may **reload once** (bypass cache) so it can see the TLS handshake. If the popup still says unknown, close DevTools on that tab and reload again.

## Behavior

| Negotiated group | Result |
| --- | --- |
| Classical `x25519`, `secp256r1`, `secp384r1`, `secp521r1`, `ffdhe*` | Warning bar on the page |
| Hybrid / PQ (`X25519MLKEM768`, `*MLKEM*`, `*Kyber*`) | No warning |
| HTTP, missing TLS details, debugger conflict | No warning (unknown) |

The popup shows the current tab’s classification, group, and protocol. Dismissing the bar lasts for the current navigation only.

## Privacy

All processing is local. qSafe does not send page contents, URLs, or TLS details to any server.

## Scope (v1)

- Main-document HTTPS only (not every subresource)
- Chromium + debugger path only (no Firefox port yet)
- No Web Store packaging / CI
