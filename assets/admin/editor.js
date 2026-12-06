/* Prolifics page content editor. Builds the form from the JSON the server printed (#pl-ed-data): one collapsible
   box per page section, one row per piece of text, link or image. Only rows that were changed are sent back, as one
   JSON value (#pl-fields-json), so a page with hundreds of fields never runs into a server limit on form fields. */
(function () {
  var root = document.getElementById("pl-editor"), dataEl = document.getElementById("pl-ed-data");
  if (!root || !dataEl) return;
  var data = JSON.parse(dataEl.textContent), schema = data.schema || [], values = data.values || {}, assets = data.assets || "";
  var out = document.getElementById("pl-fields-json"), host = document.getElementById("pl-ed-groups"), search = document.getElementById("pl-ed-search"),
      count = document.getElementById("pl-ed-count"), allBtn = document.getElementById("pl-ed-all");
  var changed = {}, groups = [], byName = {};

  function el(tag, cls, text) { var e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; }
  function shown(v) { return String(v).replace("{{A}}", assets); }           // theme images are stored with a short prefix
  function stored(v) { return v.indexOf(assets + "/") === 0 ? "{{A}}" + v.slice(assets.length) : v; }

  schema.forEach(function (row) {
    var g = row[3] || "Page";
    if (!byName[g]) { byName[g] = { name: g, rows: [], built: false }; groups.push(byName[g]); }
    byName[g].rows.push({ id: String(row[0]), type: row[1], label: row[2] });
  });

  function mark(f, g) {
    var n = Object.keys(changed).length;
    count.textContent = n ? n + (n === 1 ? " change" : " changes") + " not saved yet" : "";
    out.value = n ? JSON.stringify(changed) : "";
    if (g) g.box.classList.toggle("changed", g.rows.some(function (r) { return r.id in changed; }));
  }

  function buildRow(r, g) {
    var orig = values[r.id] == null ? "" : String(values[r.id]), isAddr = r.type === "url" || r.type === "image";
    var f = el("div", "pl-ed-f " + r.type + (r.type === "url" || /^Image description/.test(r.label) ? " sub" : "")), id = "pl-f-" + r.id;
    var lab = el("label", "", r.label); lab.htmlFor = id; f.appendChild(lab);
    var long = orig.length > 90 || r.type === "html", input = el(long && !isAddr ? "textarea" : "input");
    if (input.tagName === "INPUT") input.type = "text"; else input.rows = Math.min(8, Math.max(2, Math.ceil(orig.length / 95)));
    input.id = id; input.value = isAddr ? shown(orig) : orig;
    if (isAddr) input.spellcheck = false;
    function onChange() {
      var v = isAddr ? stored(input.value.trim()) : input.value;
      if (v === orig) delete changed[r.id]; else changed[r.id] = v;
      f.classList.toggle("changed", r.id in changed);
      mark(f, g);
    }
    input.addEventListener("input", onChange);
    if (r.type === "image") {
      var wrap = el("div", "pl-ed-img"), im = el("img"), pick = el("button", "button", "Choose image");
      im.alt = ""; im.loading = "lazy"; im.src = shown(orig); pick.type = "button";
      input.addEventListener("input", function () { im.src = input.value.trim(); });
      pick.addEventListener("click", function () {
        if (!window.wp || !wp.media) return;
        var frame = wp.media({ title: "Choose an image", library: { type: "image" }, multiple: false, button: { text: "Use this image" } });
        frame.on("select", function () {
          var a = frame.state().get("selection").first().toJSON();
          input.value = a.url; im.src = a.url; onChange();
        });
        frame.open();
      });
      wrap.appendChild(im); wrap.appendChild(input); wrap.appendChild(pick); f.appendChild(wrap);
    } else f.appendChild(input);
    if (r.type === "html") f.appendChild(el("p", "pl-ed-hint", "Keep the <a href=\"...\">...</a>, <em> and <strong> marks around the linked or emphasized words."));
    r.el = f; r.hay = (r.label + " " + orig).toLowerCase();
    return f;
  }

  function build(g) {
    if (g.built) return; g.built = true;
    var frag = document.createDocumentFragment();
    g.rows.forEach(function (r) { frag.appendChild(buildRow(r, g)); });
    g.body.appendChild(frag);
  }

  groups.forEach(function (g, i) {
    var box = el("details", "pl-ed-g"), sum = el("summary", "", g.name);
    var n = g.rows.filter(function (r) { return r.type !== "url" && !/^Image description/.test(r.label); }).length;
    sum.appendChild(el("small", "", n + (n === 1 ? " item" : " items"))); sum.appendChild(el("span", "pl-ed-dot", "changed"));
    g.box = box; g.body = el("div", "pl-ed-rows"); box.appendChild(sum); box.appendChild(g.body);
    box.addEventListener("toggle", function () { if (box.open) build(g); });
    host.appendChild(box);
    if (i === 0) { box.open = true; build(g); }
  });

  allBtn.addEventListener("click", function () {
    var open = allBtn.getAttribute("data-open") !== "1";
    groups.forEach(function (g) { if (open) build(g); g.box.open = open; });
    allBtn.setAttribute("data-open", open ? "1" : ""); allBtn.textContent = open ? "Close all sections" : "Open all sections";
  });

  var timer = null;
  search.addEventListener("input", function () {
    clearTimeout(timer);
    timer = setTimeout(function () {
      var q = search.value.trim().toLowerCase();
      groups.forEach(function (g) {
        if (!q) { g.box.hidden = false; if (g.built) g.rows.forEach(function (r) { r.el.hidden = false; }); return; }
        build(g);
        var hits = 0;
        g.rows.forEach(function (r, i) {
          var hit = r.hay.indexOf(q) > -1 || (r.el.querySelector("input,textarea").value || "").toLowerCase().indexOf(q) > -1;
          r.hit = hit; if (hit) hits++;
        });
        // a link address stays with its link text, an image description with its image
        g.rows.forEach(function (r, i) {
          var prev = g.rows[i - 1], next = g.rows[i + 1];
          var keep = r.hit || (prev && prev.hit && (r.type === "url" || /^Image description/.test(r.label))) || (next && next.hit && next.type === "url" && r.type !== "url");
          r.el.hidden = !keep;
        });
        g.box.hidden = !hits; if (hits) g.box.open = true;
      });
    }, 180);
  });
  search.addEventListener("keydown", function (e) { if (e.key === "Enter") e.preventDefault(); });

  window.addEventListener("beforeunload", function (e) {
    if (Object.keys(changed).length && !root.getAttribute("data-submitting")) { e.preventDefault(); e.returnValue = ""; }
  });
  var form = root.closest ? root.closest("form") : null;
  if (form) form.addEventListener("submit", function () { root.setAttribute("data-submitting", "1"); });
})();
