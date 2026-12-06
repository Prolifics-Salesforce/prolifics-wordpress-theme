#!/usr/bin/env python3
"""Writes an AVIF copy (name.ext.avif) beside each theme photo when it is clearly smaller. usage: make_avif.py <assets dir>"""
import io, os, sys
from PIL import Image
A = sys.argv[1]; made = kept = 0; before = after = 0
for root, _, files in os.walk(A):
    if '/admin' in root: continue
    for f in sorted(files):
        ext = os.path.splitext(f)[1].lower()
        if ext not in ('.webp', '.jpg', '.jpeg', '.png') or f in ('og.jpg', 'favicon.png'): continue
        p = os.path.join(root, f); size = os.path.getsize(p)
        out = p + '.avif'
        if os.path.exists(out): os.remove(out)
        if size < 6000: continue                       # tiny files: no gain worth a second copy
        im = Image.open(p); im.load()
        if im.mode == 'P': im = im.convert('RGBA')
        b = io.BytesIO(); im.save(b, 'AVIF', quality=58 if ext != '.png' else 70, speed=4)
        data = b.getvalue()
        if len(data) <= size * 0.85:
            open(out, 'wb').write(data); made += 1; before += size; after += len(data)
        else: kept += 1
print(made, 'AVIF copies;', kept, 'left as they are;', before // 1024, 'KB ->', after // 1024, 'KB')
