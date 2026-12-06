#!/usr/bin/env python3
"""Turns the built static site (dist/) into data and assets for the Prolifics WordPress theme.

  python3 -I convert.py <dist dir> <theme dir>

Per page it writes data/pages/<key>.json holding the page body as a template with numbered slots, plus the list of
editable fields (text, links, images) that fill those slots. Shared header, drawer and footer go to data/chrome.json.
Unique <style> and <script> blocks become files under assets/css and assets/js.
"""
import sys, os, re, json, glob, hashlib, shutil
from bs4 import BeautifulSoup, NavigableString, Tag, Comment

DIST, THEME = sys.argv[1], sys.argv[2]
A = "{{A}}"                       # replaced at render time by the theme's assets URL
GTM_DEFAULT = "GTM-P5ZMJ49Q"
SHELLS = {"resources/article": "article", "resources/item": "item", "events/detail": "event"}

SKIP = {"script", "style", "svg", "form", "noscript", "select", "template", "iframe", "textarea"}
BLOCKS = {"button", "h1", "h2", "h3", "h4", "h5", "h6", "p", "li", "dt", "dd", "figcaption", "blockquote", "td", "th", "summary", "a", "span", "b", "strong", "em", "small", "div", "label", "cite"}
INLINE_OK = {"strong", "em", "b", "i", "u", "br", "a", "sup", "sub"}
LABELS = {"h1": "Main heading", "h2": "Heading", "h3": "Subheading", "h4": "Subheading", "h5": "Subheading", "h6": "Subheading", "p": "Text", "li": "List item",
          "dt": "Label", "dd": "Value", "figcaption": "Caption", "blockquote": "Quote", "td": "Table cell", "th": "Table heading", "summary": "Question",
          "a": "Link text", "cite": "Source"}


def md5(s):
    return hashlib.md5(s.encode("utf8")).hexdigest()[:8]


def assets(html):
    """Every reference to /assets/... or assets/... becomes {{A}}/..."""
    return re.sub(r'''(["'(=,\s])/?assets/''', lambda m: m.group(1) + A + "/", html)


def inner(el):
    return el.decode_contents()


def short(s, n=64):
    s = re.sub(r"\s+", " ", s).strip()
    return s if len(s) <= n else s[: n - 1].rstrip() + "…"


class Extractor:
    """Walks a fragment, replaces editable content with {{pl:N}} slots and records the fields."""

    def __init__(self):
        self.fields = []
        self.n = 0

    def add(self, kind, label, group, value):
        self.n += 1
        self.fields.append({"id": self.n, "type": kind, "label": label, "group": group, "value": value})
        return "{{pl:%d}}" % self.n

    def group_of(self, el, default):
        node = el
        while node is not None and isinstance(node, Tag):
            if node.name in ("section", "aside", "nav", "header", "footer", "article", "details") or node.get("data-pl-top"):
                return node.get("data-pl-group") or default
            node = node.parent
        return default

    def name_group(self, node, default):
        if node.name == "nav" and "crumbs" in (node.get("class") or []):
            return "Breadcrumb"
        if node.name == "details":
            s = node.find("summary")
            if s and s.get_text(strip=True):
                return short(s.get_text(" ", strip=True))
        h = node.find(["h1", "h2", "h3"])
        if h and h.get_text(strip=True):
            return short(h.get_text(" ", strip=True))
        if node.get("aria-label"):
            return short(node["aria-label"])
        for cls in ("side-h", "eyebrow", "kick", "dh"):
            p = node.find(class_=cls)
            if p and p.get_text(strip=True):
                return short(p.get_text(" ", strip=True))
        if node.get("id"):
            return node["id"].replace("-", " ").capitalize()
        return default

    def simple(self, el):
        """True when the element holds text with, at most, plain formatting tags: edited as one piece."""
        if not el.get_text(strip=True):
            return False
        has_tags = any(isinstance(c, Tag) for c in el.children)
        own_text = any(isinstance(c, NavigableString) and not isinstance(c, Comment) and str(c).strip() for c in el.children)
        if has_tags and not own_text:
            return False          # all the text sits in child tags: each child is edited on its own
        for d in el.descendants:
            if isinstance(d, Tag):
                if d.name not in INLINE_OK:
                    return False
                if d.get("class") or d.get("id") or d.get("style"):
                    return False
                if any(k.startswith("data-") or k.startswith("aria-") for k in d.attrs):
                    return False
        return True

    def label(self, el):
        cls = el.get("class") or []
        if el.name == "a" and any(c.startswith("btn") for c in cls):
            return "Button text"
        if el.name == "p" and any(c in ("eyebrow", "kick", "side-h") for c in cls):
            return "Small label"
        return LABELS.get(el.name, "Text")

    def walk(self, el, default):
        if isinstance(el, Comment):
            return
        if isinstance(el, NavigableString):
            raw = str(el)
            if raw.strip() and el.parent is not None:
                lead = raw[: len(raw) - len(raw.lstrip())]
                trail = raw[len(raw.rstrip()):]
                slot = self.add("text", self.label(el.parent), self.group_of(el.parent, default), raw.strip())
                el.replace_with(NavigableString(lead + slot + trail))
            return
        if el.name in SKIP:
            return
        group = None
        if el.name == "img":
            group = self.group_of(el, default)
            src = el.get("src") or ""
            if src and not src.startswith("data:"):
                el["src"] = self.add("image", "Image", group, assets('"' + src)[1:])
                el["alt"] = self.add("text", "Image description (for screen readers)", group, el.get("alt") or "")
            return
        if el.name == "a" and el.get("href") and not el["href"].startswith("#"):
            group = self.group_of(el, default)
            href = el["href"]
        else:
            href = None
        if el.name in BLOCKS and self.simple(el):
            group = group or self.group_of(el, default)
            has_tags = any(isinstance(d, Tag) for d in el.descendants)
            raw = inner(el) if has_tags else el.get_text()
            lead, trail = raw[: len(raw) - len(raw.lstrip())], raw[len(raw.rstrip()):]
            slot = self.add("html" if has_tags else "text", self.label(el), group, raw.strip())
            el.clear()
            el.append(NavigableString(lead + slot + trail))
        else:
            for c in list(el.children):
                self.walk(c, default)
        if href is not None:
            el["href"] = self.add("url", "Link address", group, assets('"' + href)[1:])

    def run(self, roots, default="Page"):
        for r in roots:
            if isinstance(r, Tag):
                r["data-pl-top"] = "1"
                for node in [r] + r.find_all(["section", "aside", "nav", "header", "footer", "article", "details"]):
                    node["data-pl-group"] = self.name_group(node, default)
        for r in roots:
            if isinstance(r, Tag):
                self.walk(r, default)
        out = "".join(str(r) for r in roots)
        out = re.sub(r'\sdata-pl-(?:top|group)="[^"]*"', "", out)
        return assets(out)


def write(path, text):
    os.makedirs(os.path.dirname(path), exist_ok=True)
    with open(path, "w", encoding="utf8") as f:
        f.write(text)


def main():
    for d in ("data", "assets/css", "assets/js"):
        shutil.rmtree(os.path.join(THEME, d), ignore_errors=True)
    # static files: everything under dist/assets
    for root, _, files in os.walk(os.path.join(DIST, "assets")):
        for fn in files:
            src = os.path.join(root, fn)
            dst = os.path.join(THEME, "assets", os.path.relpath(src, os.path.join(DIST, "assets")))
            os.makedirs(os.path.dirname(dst), exist_ok=True)
            shutil.copy2(src, dst)

    css_seen, js_seen, manifest, chrome, shells = {}, {}, [], None, {}

    def css_file(text):
        h = md5(text)
        if h not in css_seen:
            name = "c-%s.css" % h
            body = re.sub(r"url\(/?assets/", "url(../", text)
            write(os.path.join(THEME, "assets/css", name), body)
            css_seen[h] = name
        return css_seen[h]

    def js_file(text):
        h = md5(text)
        if h not in js_seen:
            name = "j-%s.js" % h
            body = text.replace('gtm.js?id=%s"' % GTM_DEFAULT, 'gtm.js?id=" + ((window.PL_CFG || {}).gtm || "%s")' % GTM_DEFAULT)
            body = body.replace('"/api/lead"', '"/pl-api/lead"').replace('"/api/resources', '"/pl-api/resources').replace('"/api/happenings', '"/pl-api/happenings')
            write(os.path.join(THEME, "assets/js", name), body)
            js_seen[h] = name
        return js_seen[h]

    pages = sorted(glob.glob(os.path.join(DIST, "**/index.html"), recursive=True))
    for p in pages:
        rel = os.path.relpath(os.path.dirname(p), DIST)
        path = "" if rel == "." else rel.replace(os.sep, "/")
        soup = BeautifulSoup(open(p, encoding="utf8").read(), "html.parser")
        head, body = soup.head, soup.body

        def meta(name, attr="name"):
            m = head.find("meta", attrs={attr: name})
            return m["content"] if m and m.has_attr("content") else ""

        page = {"path": path, "seo_title": head.title.get_text(), "description": meta("description"), "body_class": " ".join(body.get("class") or []),
                "theme_color": meta("theme-color"), "noindex": "noindex" in meta("robots"), "og_type": meta("og:type", "property") or "website",
                "styles": [], "scripts": [], "inline_style": None, "theme_init": False, "ldjson": None, "preload": []}
        for l in head.find_all("link", rel="preload"):
            if l.get("as") == "image":
                page["preload"].append({"href": assets('"' + l["href"])[1:], "media": l.get("media", "")})
        for st in head.find_all("style"):
            if st.get("id") == "lh":
                page["inline_style"] = st.string
            else:
                page["styles"].append(css_file(st.string or ""))
        for sc in head.find_all("script"):
            t = sc.string or ""
            if sc.get("type") == "application/ld+json":
                page["ldjson"] = t
            elif "pl-theme" in t:
                page["theme_init"] = True
        # styles and scripts that sit inside the body move to the page's lists, in document order
        main_el = body.find("main")
        for st in main_el.find_all("style"):
            page["styles"].append(css_file(st.string or ""))
            st.decompose()
        for sc in body.find_all("script"):
            if sc.get("type") in (None, "", "text/javascript"):
                page["scripts"].append(js_file(sc.string or ""))
                sc.decompose()

        hdr = body.find("header", class_="hdr")
        thm = hdr.find(class_="thm")
        page["theme_toggle"] = thm is not None

        if chrome is None or (thm is not None and not chrome.get("thm")):
            # shared parts, taken once (the theme switch markup from a page that has it)
            if chrome is None:
                chrome = {}
                parts = {"util": body.find(class_="util"), "header": hdr, "drawer": body.find(id="drawer"), "footer": body.find("footer", class_="ftr")}
                tmp = BeautifulSoup("".join(str(v) for v in parts.values()), "html.parser")
                t2 = tmp.find(class_="thm")
                if t2 is not None:
                    t2.replace_with(NavigableString("{{thm}}"))
                elif tmp.find(class_="hdr-cta") is not None:
                    tmp.find(class_="hdr-cta").insert_before(NavigableString("{{thm}}"))
                names = {"util": "Top bar", "header": "Header and menus", "drawer": "Mobile menu", "footer": "Footer"}
                for key, el in zip(parts.keys(), [c for c in tmp.contents if isinstance(c, Tag)]):
                    ex = Extractor()
                    chrome[key] = {"name": names[key], "template": ex.run([el], names[key]), "fields": ex.fields}
                chrome["skip"] = str(body.find("a", class_="skip"))
            if thm is not None:
                chrome["thm"] = assets(str(thm))

        crumbs = body.find("nav", class_="crumbs")
        roots = [x for x in (crumbs, main_el) if x is not None]
        title = ""
        if crumbs is not None and crumbs.find(attrs={"aria-current": True}):
            title = crumbs.find(attrs={"aria-current": True}).get_text(strip=True)
        if not title:
            title = "Home" if path == "" else re.split(r"\s+\|\s+", page["seo_title"])[0]
        page["title"] = title

        if path in SHELLS:
            cur = crumbs.find(attrs={"aria-current": True})
            cur.clear()
            cur.append(NavigableString("{{crumb}}"))
            kids = [c for c in main_el.contents if isinstance(c, Tag)]
            shell = {"crumbs": assets(str(crumbs)), "tail": assets("".join(str(k) for k in kids[1:])), "styles": page["styles"], "scripts": page["scripts"],
                     "body_class": page["body_class"], "theme_color": page["theme_color"]}
            reg = main_el.find(id="hp-reg")
            if reg is not None:
                del reg["hidden"]
                reg.find(id="hp-reg-h").string = "{{label}}"
                reg.find("input", attrs={"name": "happening"})["value"] = "{{slug}}"
                reg.find("button", attrs={"type": "submit"}).string = "{{label}}"
                shell["reg"] = assets(str(reg))
            shells[SHELLS[path]] = shell
            continue
        ex = Extractor()
        page["template"] = ex.run(roots)
        page["fields"] = ex.fields
        key = path.replace("/", "--") or "home"
        write(os.path.join(THEME, "data/pages", key + ".json"), json.dumps(page, ensure_ascii=False))
        manifest.append({"key": key, "path": path, "title": title, "fields": len(ex.fields)})

    manifest.sort(key=lambda m: (m["path"].count("/"), m["path"]))
    write(os.path.join(THEME, "data/manifest.json"), json.dumps({"pages": manifest, "css": sorted(css_seen.values()), "js": sorted(js_seen.values())}, ensure_ascii=False, indent=1))
    write(os.path.join(THEME, "data/chrome.json"), json.dumps(chrome, ensure_ascii=False))
    write(os.path.join(THEME, "data/shells.json"), json.dumps(shells, ensure_ascii=False))
    print("pages", len(manifest), "shells", list(shells), "css", len(css_seen), "js", len(js_seen))
    print("fields: total", sum(m["fields"] for m in manifest), "max", max(manifest, key=lambda m: m["fields"]))
    print("chrome fields", {k: len(v["fields"]) for k, v in chrome.items() if isinstance(v, dict)})


main()
