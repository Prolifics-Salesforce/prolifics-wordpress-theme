/* Form guard (theme 1.0.7). Before an enquiry is sent, the browser fetches a one-time token from this site and does a
   short calculation with it; /pl-api/lead refuses a submission without a valid result. No third party, no cookie. */
(function () {
  if (!window.fetch) return;
  var K = [], H0 = [], i, j, c, p = 2, n = 0;
  var frac = function (x) { return ((x - Math.floor(x)) * 4294967296) | 0; };
  while (n < 64) { c = true; for (i = 2; i * i <= p; i++) if (p % i === 0) { c = false; break; }
    if (c) { if (n < 8) H0[n] = frac(Math.pow(p, 0.5)); K[n++] = frac(Math.pow(p, 1 / 3)); } p++; }
  function sha256Head(s) {   // first 32 bits of SHA-256 of an ASCII string
    var l = s.length, len = ((l + 8) >> 6) + 1, m = new Array(len * 16), w = new Array(64), h = H0.slice(0), a, b, d, e, f, g, hh, cc, t1, t2, o;
    for (i = 0; i < len * 16; i++) m[i] = 0;
    for (i = 0; i < l; i++) m[i >> 2] |= (s.charCodeAt(i) & 255) << (24 - (i % 4) * 8);
    m[l >> 2] |= 128 << (24 - (l % 4) * 8); m[len * 16 - 1] = l * 8;
    for (o = 0; o < len * 16; o += 16) {
      a = h[0]; b = h[1]; cc = h[2]; d = h[3]; e = h[4]; f = h[5]; g = h[6]; hh = h[7];
      for (j = 0; j < 64; j++) {
        if (j < 16) w[j] = m[o + j];
        else { var x = w[j - 15], y = w[j - 2];
          w[j] = (w[j - 16] + (((x >>> 7) | (x << 25)) ^ ((x >>> 18) | (x << 14)) ^ (x >>> 3)) + w[j - 7] + (((y >>> 17) | (y << 15)) ^ ((y >>> 19) | (y << 13)) ^ (y >>> 10))) | 0; }
        t1 = (hh + (((e >>> 6) | (e << 26)) ^ ((e >>> 11) | (e << 21)) ^ ((e >>> 25) | (e << 7))) + ((e & f) ^ (~e & g)) + K[j] + w[j]) | 0;
        t2 = ((((a >>> 2) | (a << 30)) ^ ((a >>> 13) | (a << 19)) ^ ((a >>> 22) | (a << 10))) + ((a & b) ^ (a & cc) ^ (b & cc))) | 0;
        hh = g; g = f; f = e; e = (d + t1) | 0; d = cc; cc = b; b = a; a = (t1 + t2) | 0;
      }
      h[0] = (h[0] + a) | 0; h[1] = (h[1] + b) | 0; h[2] = (h[2] + cc) | 0; h[3] = (h[3] + d) | 0; h[4] = (h[4] + e) | 0; h[5] = (h[5] + f) | 0; h[6] = (h[6] + g) | 0; h[7] = (h[7] + hh) | 0;
    }
    return h[0] >>> 0;
  }
  var real = window.fetch, pending = null;
  function token() {
    if (pending) return pending;
    pending = real.call(window, "/pl-api/token", { cache: "no-store", credentials: "same-origin" }).then(function (r) { return r.json(); }).then(function (t) {
      return new Promise(function (done) {
        var k = 0, bits = Math.min(Math.max(t.d | 0, 1), 24);
        (function step() {
          var until = Date.now() + 12;
          while (Date.now() < until) { if ((sha256Head(t.c + ":" + k) >>> (32 - bits)) === 0) { done(t.c + ":" + k); return; } k++; }
          setTimeout(step, 0);
        })();
      });
    }).catch(function () { pending = null; return ""; });
    return pending;
  }
  var isLead = function (u) { return typeof u === "string" && /\/(?:pl-)?api\/lead$/.test(u.split("?")[0]); };
  document.addEventListener("focusin", function (e) {
    var f = e.target && e.target.form;
    if (f && isLead(f.getAttribute("action") || "")) token();
  });
  window.fetch = function (u, o) {
    if (isLead(u) && o && /^post$/i.test(o.method || "")) {
      return token().then(function (t) {
        pending = null;   // one token, one submission
        var h = {}, k; for (k in (o.headers || {})) h[k] = o.headers[k];
        h["X-PL-Token"] = t; o.headers = h;
        return real.call(window, u, o);
      });
    }
    return real.apply(this, arguments);
  };
  window.PL_GUARD = { head: sha256Head };
})();
