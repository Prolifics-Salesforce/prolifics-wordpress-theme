#!/usr/bin/env python3
"""Half-width copies (name.half.ext) of the theme's larger photos, for srcset + sizes="auto"; refreshes sizes in images.json.
usage: make_half.py <assets dir>"""
import io, json, os, sys
from PIL import Image
A = sys.argv[1]; mf = os.path.join(A, 'images.json'); m = json.load(open(mf)); made = fixed = 0
for rel in sorted(list(m.keys())):
    p = os.path.join(A, rel); ext = os.path.splitext(rel)[1].lower()
    if ext not in ('.webp', '.jpg', '.jpeg') or not os.path.exists(p) or '.1x.' in rel or '.half.' in rel: continue
    im = Image.open(p); im.load(); W, H = im.size
    e = m[rel]
    if e[0] != W or e[1] != H: e[0], e[1] = W, H; fixed += 1
    e = e[:3] if len(e) >= 3 else e + [0] * (3 - len(e))
    half = os.path.splitext(p)[0] + '.half' + ext
    if os.path.exists(half): os.remove(half)
    if W >= 600 and not e[2]:
        w2 = W // 2; small = im.convert('RGB').resize((w2, max(1, round(H * w2 / W))), Image.LANCZOS)
        small.save(half, 'WEBP' if ext == '.webp' else 'JPEG', quality=78, **({'method': 6} if ext == '.webp' else {'optimize': True}))
        if os.path.getsize(half) < os.path.getsize(p) * 0.7: e = e + [w2]; made += 1
        else: os.remove(half)
    m[rel] = e
json.dump(m, open(mf, 'w'), separators=(',', ':'), sort_keys=True)
print(made, 'half-width copies;', fixed, 'sizes corrected in images.json')
