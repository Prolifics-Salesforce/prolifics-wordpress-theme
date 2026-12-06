#!/usr/bin/env python3
"""Performance patches to the converted page scripts (run after convert.py). usage: patch_js.py <theme dir>"""
import glob, sys
n = 0
for f in glob.glob(sys.argv[1] + '/assets/js/*.js'):
    s = open(f).read(); o = s
    # 1. The hero photo (the largest paint) appears at once instead of 0.7 s after the script runs.
    s = s.replace('setTimeout(function () { show(start); }, 700);', 'show(start);')
    # 2. The era slideshow waits for the first sign of a visitor (move, scroll, tap, key) or 60 s,
    #    so the page is visually complete as soon as it has loaded.
    a = 'var schedule = function () { clearTimeout(timer); if (playing && visible) timer'
    if a in s and 'armed' not in s:
        s = s.replace(a, 'var armed = reduce; var schedule = function () { clearTimeout(timer); if (armed && playing && visible) timer')
        b = 'ticks.forEach(function (t, k) { t.addEventListener("click", function () { show(k); }); });'
        assert b in s, f
        s = s.replace(b, b + '\n    if (!armed) { hero.classList.add("paused"); var arm = function () { if (armed) return; armed = true; ["pointermove", "pointerdown", "keydown", "scroll", "touchstart"].forEach(function (e) { window.removeEventListener(e, arm); }); if (visible) { hero.classList.remove("paused"); schedule(); } }; ["pointermove", "pointerdown", "keydown", "scroll", "touchstart"].forEach(function (e) { window.addEventListener(e, arm, { passive: true }); }); setTimeout(arm, 60000); }')
    c = 'hero.classList.toggle("paused", !visible);'
    if 'armed' in s: s = s.replace(c, 'hero.classList.toggle("paused", !visible || !armed);')
    # 3. HubSpot tracking script (Settings > HubSpot), in the analytics consent category. A new consent version asks again.
    h = 'var shown = Object.keys(CATS);'
    if h in s and 'PL_CFG || {}).hs' not in s:
        s = s.replace('VERSION = 1, DAYS', 'VERSION = ((window.PL_CFG || {}).hs ? 2 : 1), DAYS')
        s = s.replace(h, 'var HS = (window.PL_CFG || {}).hs;\n  if (HS && HS.id) { CATS.analytics.label = "Analytics (Google Analytics and HubSpot)"; CATS.analytics.text += " HubSpot also records the pages you view on this site and, if you send us a form, links them to your contact record. Cookies: hubspotutk and __hstc (6 months), __hssc (30 minutes), __hssrc (session)."; if (HS.load) CATS.analytics.scripts.push({ id: "hs-script-loader", src: "https://" + (HS.host || "js.hs-scripts.com") + "/" + HS.id + ".js" }); CATS.analytics.cookies.push(/^hubspotutk$/, /^__hs/); }\n  ' + h)
        b = "we also use Google Analytics cookies to count visits."
        assert b in s, f
        s = s.replace(b, "we also use ' + (HS && HS.id ? 'Google Analytics and HubSpot cookies to measure visits' : 'Google Analytics cookies to count visits') + '.")
    # 4. Use the answer the server embedded in the page (window.PL_BOOT) before asking the network: cached pages need no PHP.
    g = 'function get(url) { return fetch(url,'
    if g in s and 'PL_BOOT' not in s:
        s = s.replace(g, 'function get(url) { var pb = window.PL_BOOT && window.PL_BOOT[url]; if (pb) { delete window.PL_BOOT[url]; return Promise.resolve({ ok: true, status: 200, data: pb }); } return fetch(url,')
    if s != o: open(f, 'w').write(s); n += 1
print(n, 'scripts patched')
