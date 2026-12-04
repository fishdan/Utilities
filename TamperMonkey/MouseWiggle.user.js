// ==UserScript==
// @name         MouseWiggle
// @namespace    http://tampermonkey.net/
// @version      1.0.0
// @description  Periodically sends tiny mouse movements so a page does not treat you as idle. Default site: fishdan.com.
// @author       Dan Fishman
// @match        https://fishdan.com/*
// @match        https://*.fishdan.com/*
// @match        http://fishdan.com/*
// @match        http://*.fishdan.com/*
// @grant        none
// @run-at       document-idle
// ==/UserScript==

// HOW TO RUN MOUSEWIGGLE ON A DIFFERENT WEBSITE
// (for people who have not used Tampermonkey much)
//
// Tampermonkey only runs this script on addresses that match an @match line
// in the header above. Right now it is limited to fishdan.com — the main
// site and any subdomain, over https or http.
//
// @match is a pattern, not a single page. The * at the end means "this
// site, any path." So https://example.com/* covers https://example.com/
// and https://example.com/app, and so on.
//
// To change the site:
//
// 1. Click the Tampermonkey icon in your browser toolbar.
// 2. Click "Dashboard".
// 3. Click "MouseWiggle" in the list to open the editor.
// 4. Edit the @match line(s) in the header at the top of the script.
// 5. Save with Ctrl+S (Cmd+S on a Mac). Reload the page you want it on.
//
// Examples:
//
// - One specific site:
//       // @match        https://example.com/*
//
// - A site and all of its subdomains (www, app, and so on):
//       // @match        https://example.com/*
//       // @match        https://*.example.com/*
//
// - You can have as many @match lines as you need. Add a new line for
//   each site; do not put two sites on the same line.
//
// - To cover both http and https, either add both:
//       // @match        https://example.com/*
//       // @match        http://example.com/*
//   or use a scheme wildcard:
//       // @match        *://example.com/*
//
// - This would run the script on every website:
//       // @match        *://*/*
//   That is not recommended. It will fire mouse events on sites you did
//   not mean to keep "awake."
//
// HOW OFTEN IT WIGGLES
//
// Change INTERVAL_SECONDS near the top of the code below (the default is
// 30). That is how many seconds pass between each small movement.

(function () {
    'use strict';

    // Seconds between wiggles. Change this if you want it more or less often.
    const INTERVAL_SECONDS = 30;

    const MOVES_PER_TICK = 3;
    const MOVE_PX = 2;

    let tickCount = 0;

    function pointForTick(i) {
        const width = window.innerWidth || 200;
        const height = window.innerHeight || 200;
        const baseX = Math.max(8, Math.floor(width / 2));
        const baseY = Math.max(8, Math.floor(height / 2));
        const phase = (tickCount + i) % 4;
        const dx = (phase === 0 || phase === 3) ? MOVE_PX : -MOVE_PX;
        const dy = (phase === 0 || phase === 1) ? MOVE_PX : -MOVE_PX;
        return { x: baseX + dx, y: baseY + dy, dx: dx, dy: dy };
    }

    function eventInit(coords) {
        return {
            bubbles: true,
            cancelable: false,
            composed: true,
            view: window,
            clientX: coords.x,
            clientY: coords.y,
            screenX: (window.screenX || 0) + coords.x,
            screenY: (window.screenY || 0) + coords.y,
            movementX: coords.dx,
            movementY: coords.dy,
            button: 0,
            buttons: 0
        };
    }

    function dispatchOn(target, event) {
        if (target && typeof target.dispatchEvent === 'function') {
            target.dispatchEvent(event);
        }
    }

    function wiggle() {
        const targets = [document, window];
        if (document.documentElement) {
            targets.push(document.documentElement);
        }

        for (let i = 0; i < MOVES_PER_TICK; i++) {
            const init = eventInit(pointForTick(i));
            for (let t = 0; t < targets.length; t++) {
                dispatchOn(targets[t], new MouseEvent('mousemove', init));
                if (typeof PointerEvent === 'function') {
                    const pointerInit = {};
                    for (const key in init) {
                        if (Object.prototype.hasOwnProperty.call(init, key)) {
                            pointerInit[key] = init[key];
                        }
                    }
                    pointerInit.pointerId = 1;
                    pointerInit.pointerType = 'mouse';
                    pointerInit.isPrimary = true;
                    dispatchOn(targets[t], new PointerEvent('pointermove', pointerInit));
                }
            }
        }
        tickCount += 1;
    }

    console.log(
        'MouseWiggle: sending a few tiny mousemove/pointermove events every ' +
            INTERVAL_SECONDS +
            ' seconds so this page sees activity.'
    );
    wiggle();
    setInterval(wiggle, INTERVAL_SECONDS * 1000);
})();
