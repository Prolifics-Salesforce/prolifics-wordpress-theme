#!/usr/bin/env python3
"""Right-sizes the theme's raster images from a scan of how large each is ever displayed.
usage: optimize_images.py <assets dir> <imgscan.json>   (writes <assets>/images.json)"""
import io, json, os, re, sys
from PIL import Image
A, scan = sys.argv[1], json.load(open(sys.argv[2]))
manifest, saved = {}, 0

def encode(im, ext, lossless_png=True):
    b = io.BytesIO()
    if ext == '.webp':
        im.save(b, 'WEBP', quality=78, method=6)
    elif ext in ('.jpg', '.jpeg'):
        im.convert('RGB').save(b, 'JPEG', quality=80, optimize=True, progressive=True)
    else:
        q = im
        if im.mode == 'RGBA':
            q = im.quantize(colors=256, method=Image.Quantize.FASTOCTREE, dither=Image.Dither.NONE)
        q.save(b, 'PNG', optimize=True)
    return b.getvalue()

for root, _, files in os.walk(A):
    for f in sorted(files):
        p = os.path.join(root, f); rel = os.path.relpath(p, A); ext = os.path.splitext(f)[1].lower()
        if ext == '.svg':
            s = open(p, encoding='utf-8', errors='ignore').read(4000)
            m = re.search(r'viewBox="[\d.\-]+[ ,]+[\d.\-]+[ ,]+([\d.]+)[ ,]+([\d.]+)"', s)
            w = re.search(r'<svg[^>]*\swidth="([\d.]+)(?:px)?"', s); h = re.search(r'<svg[^>]*\sheight="([\d.]+)(?:px)?"', s)
            if w and h: manifest[rel] = [round(float(w.group(1))), round(float(h.group(1)))]
            elif m: manifest[rel] = [round(float(m.group(1))), round(float(m.group(2)))]
            continue
        if ext not in ('.png', '.webp', '.jpg', '.jpeg') or '.1x.' in f or rel.startswith('admin'):
            continue
        im = Image.open(p); im.load(); W, H = im.size; before = os.path.getsize(p)
        s = scan.get(rel)
        entry = [W, H]
        if s and s['w'] and s['h']:
            asp = W / H
            need = min(s['w'], s['h'] * asp) if 'contain' in s['fit'] and len(s['fit']) == 1 else max(s['w'], s['h'] * asp)
            need = max(1, round(need))
            if W > need * 2 * 1.15:                      # larger than a sharp 2x copy needs
                W2 = need * 2; im = im.resize((W2, max(1, round(W2 / asp))), Image.LANCZOS)
                data = encode(im, ext)
                if len(data) < before: open(p, 'wb').write(data); W, H = im.size
                else: im = Image.open(p); im.load()
            elif ext == '.png':
                data = encode(im, ext)
                if len(data) < before * 0.8: open(p, 'wb').write(data)
            entry = [W, H]
            if W >= need * 1.5:                           # a 1x copy for ordinary screens
                one = im.resize((need, max(1, round(need / asp))), Image.LANCZOS)
                data = encode(one, ext); name = os.path.splitext(p)[0] + '.1x' + ext
                if len(data) < os.path.getsize(p) * 0.7:
                    open(name, 'wb').write(data); entry = [W, H, 1]
        saved += before - os.path.getsize(p)
        manifest[rel] = entry
json.dump(manifest, open(os.path.join(A, 'images.json'), 'w'), separators=(',', ':'), sort_keys=True)
print(len(manifest), 'images;', saved // 1024, 'KiB saved;', sum(1 for v in manifest.values() if len(v) > 2), 'with 1x copies')
