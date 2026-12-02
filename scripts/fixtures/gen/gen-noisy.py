#!/usr/bin/env python3
"""
Real-world photo simulator for invoice samples.

Takes the clean 200dpi renders in ../samples/ and turns them into something
closer to a phone photo of a paper invoice:

  * crop to the actual invoice face (not the blank A4 tail)
  * perspective warp + slight rotation (hand not square to the paper)
  * place on a textured desk with a soft drop shadow
  * overlay a red "invoice special seal" (partly translucent, covers the
    amount / tax columns -- the classic OCR killer)
  * uneven lighting (bright top-left, dim bottom-right)
  * sensor noise + mild defocus
  * JPEG round-trip

Presets exist so each degradation can be ablated independently.

Usage:
  python gen-noisy.py                # full preset, all 5 samples
  python gen-noisy.py --preset stamp # only the seal
"""

import argparse
import math
import os
import random
import sys

from PIL import Image, ImageChops, ImageDraw, ImageFilter, ImageFont

HERE = os.path.dirname(os.path.abspath(__file__))
SAMPLES = os.path.join(HERE, '..', 'samples')
OUT = os.path.join(SAMPLES, 'noisy')

FONT_SUN = 'C:/Windows/Fonts/simsun.ttc'
FONT_HEI = 'C:/Windows/Fonts/simhei.ttf'

# canvas = phone portrait 4:5
CANVAS_W, CANVAS_H = 1200, 1500
FACE_W = 1020          # invoice width on canvas
FACE_PY = 280          # vertical origin of the invoice face

SAMPLES_LIST = [
    ('inv-01-general-13pct', '四川恒信电子有限公司'),
    ('inv-02-service-6pct', '成都智算信息技术服务有限公司'),
    ('inv-03-small-1pct', '成都高新区启明图文工作室'),
    ('inv-04-multi-mixed', '四川恒信电子有限公司'),
    ('inv-05-zero-discount', '成都蒲江绿源农业专业合作社'),
]

PRESETS = {
    'full':   dict(persp=1, rot=1, desk=1, stamp=1, light=1, noise=1, blur=1, jpeg=1),
    'plain':  dict(persp=0, rot=0, desk=0, stamp=0, light=0, noise=0, blur=0, jpeg=0),
    'stamp':  dict(persp=0, rot=0, desk=0, stamp=1, light=0, noise=0, blur=0, jpeg=0),
    'persp':  dict(persp=1, rot=0, desk=0, stamp=0, light=0, noise=0, blur=0, jpeg=0),
    'rot':    dict(persp=0, rot=1, desk=0, stamp=0, light=0, noise=0, blur=0, jpeg=0),
    'desk':   dict(persp=0, rot=0, desk=1, stamp=0, light=0, noise=0, blur=0, jpeg=0),
    'light':  dict(persp=0, rot=0, desk=0, stamp=0, light=1, noise=0, blur=0, jpeg=0),
    'jpeg':   dict(persp=0, rot=0, desk=0, stamp=0, light=0, noise=0, blur=0, jpeg=1),
}


# ---------------------------------------------------------------- geometry

def find_face_bbox(im, thr=185):
    """Bounding box of the invoice frame (dark red rules), ignoring the pale
    footer line by requiring a dark pixel."""
    g = im.convert('L').point(lambda p: 0 if p < thr else 255)
    bb = ImageChops.invert(g).getbbox()
    if bb is None:
        return (0, 0, im.width, im.height)
    pad = 6
    return (max(0, bb[0] - pad), max(0, bb[1] - pad),
            min(im.width, bb[2] + pad), min(im.height, bb[3] + pad))


def solve8(A, b):
    """Gaussian elimination on an 8x8 system, no numpy needed."""
    n = 8
    M = [list(map(float, A[i])) + [float(b[i])] for i in range(n)]
    for c in range(n):
        p = max(range(c, n), key=lambda r: abs(M[r][c]))
        if abs(M[p][c]) < 1e-12:
            raise ValueError('singular perspective matrix')
        M[c], M[p] = M[p], M[c]
        piv = M[c][c]
        for j in range(c, n + 1):
            M[c][j] /= piv
        for r in range(n):
            if r == c:
                continue
            f = M[r][c]
            if f:
                for j in range(c, n + 1):
                    M[r][j] -= f * M[c][j]
    return [M[i][n] for i in range(n)]


def find_coeffs(pa, pb):
    """pa = quad in the OUTPUT image, pb = matching quad in the SOURCE image."""
    A, b = [], []
    for (x, y), (u, v) in zip(pa, pb):
        A.append([x, y, 1, 0, 0, 0, -u * x, -u * y])
        b.append(u)
        A.append([0, 0, 0, x, y, 1, -v * x, -v * y])
        b.append(v)
    return solve8(A, b)


def perspective(im, strength=1.0):
    """Pull the invoice into a slightly irregular trapezoid, as if the hand
    was not square over the paper."""
    w, h = im.size
    # source corners (TL, TR, BR, BL)
    src = [(0, 0), (w, 0), (w, h), (0, h)]
    # destination: top edge slightly shorter, right edge slightly taller
    kx = 0.030 * strength * w
    ky = 0.018 * strength * h
    dst = [(kx * 0.55, ky * 0.30),
           (w - kx * 0.30, 0),
           (w, h - ky * 0.15),
           (kx * 0.20, h)]
    coeffs = find_coeffs(dst, src)
    return im.transform((w, h), Image.PERSPECTIVE, coeffs, Image.BICUBIC)


def make_desk(size):
    """Warm grey wood-ish background with a soft vignette."""
    w, h = size
    sw, sh = 96, 120
    buf = bytearray()
    for y in range(sh):
        for x in range(sw):
            nx, ny = x / (sw - 1), y / (sh - 1)
            base = 178 - 24 * (nx * 0.5 + ny * 0.5)
            # faint grain so it is not a flat fill
            base += ((x * 37 + y * 61) % 9) - 4
            buf.append(max(0, min(255, int(base))))
    g = Image.frombytes('L', (sw, sh), bytes(buf)).resize(size, Image.BICUBIC)
    tint = Image.new('RGB', size, (168, 152, 132))
    return ImageChops.multiply(tint, Image.merge('RGB', (g, g, g)))


def light_gradient(size):
    """Bright top-left falling off to bottom-right."""
    w, h = size
    sw, sh = 96, 120
    buf = bytearray()
    for y in range(sh):
        for x in range(sw):
            nx, ny = x / (sw - 1), y / (sh - 1)
            t = 0.58 * nx + 0.42 * ny
            v = 255 - int(46 * t * t) - int(15 * t)
            buf.append(max(0, min(255, v)))
    g = Image.frombytes('L', (sw, sh), bytes(buf)).resize(size, Image.BICUBIC)
    return g.convert('RGB')


# ------------------------------------------------------------------- seal

def render_stamp(diameter, company, font_size=27):
    """A red circular invoice seal: outer ring, company name along the top
    arc, a star in the middle, 'invoice special seal' along the bottom arc."""
    d = diameter
    layer = Image.new('RGBA', (d, d), (0, 0, 0, 0))
    dr = ImageDraw.Draw(layer)

    red = (198, 34, 38, 205)
    red_solid = (176, 22, 26, 225)

    ring_w = max(6, int(d * 0.032))
    dr.ellipse([ring_w, ring_w, d - ring_w, d - ring_w], outline=red_solid,
               width=ring_w)

    # inner thin ring
    ir = int(d * 0.30)
    dr.ellipse([d / 2 - ir, d / 2 - ir, d / 2 + ir, d / 2 + ir],
               outline=(198, 34, 38, 170), width=max(2, int(d * 0.012)))

    # text along arcs
    font = ImageFont.truetype(FONT_SUN, font_size)
    font_small = ImageFont.truetype(FONT_SUN, max(15, int(font_size * 0.72)))

    def arc_text(text, radius, start_deg, end_deg, fnt, color, box):
        n = len(text)
        if n == 0:
            return
        step = (end_deg - start_deg) / (n - 1) if n > 1 else 0
        for i, ch in enumerate(text):
            ang = math.radians(start_deg + step * i)
            cha = Image.new('RGBA', (box, box), (0, 0, 0, 0))
            ImageDraw.Draw(cha).text((box // 2, box // 2), ch, font=fnt,
                                     fill=color, anchor='mm')
            cha = cha.rotate(-(math.degrees(ang) + 90), resample=Image.BICUBIC)
            cx = d / 2 + radius * math.cos(ang)
            cy = d / 2 + radius * math.sin(ang)
            layer.paste(cha, (int(cx - box / 2), int(cy - box / 2)), cha)

    # top arc: company name  (angle 196 -> 344, across the top)
    arc_text(company, d * 0.375, 198, 342, font, red_solid, font_size * 4)
    # bottom arc: seal label, read left-to-right along the bottom
    arc_text('发票专用章', d * 0.375, 122, 58, font_small, red_solid,
             int(font_size * 0.72) * 4)

    # five pointed star
    cx = cy = d / 2
    R = d * 0.135
    pts = []
    for i in range(5):
        a = math.radians(-90 + i * 72)
        pts.append((cx + R * math.cos(a), cy + R * math.sin(a)))
        a2 = math.radians(-90 + i * 72 + 36)
        pts.append((cx + R * 0.42 * math.cos(a2), cy + R * 0.42 * math.sin(a2)))
    dr.polygon(pts, fill=red_solid)

    # wear it down a little so it looks inked rather than pasted
    layer = layer.filter(ImageFilter.GaussianBlur(0.8))
    return layer.rotate(-9, resample=Image.BICUBIC, expand=True)


# ------------------------------------------------------------------ driver

def process(name, company, preset):
    flags = PRESETS[preset]
    src = Image.open(os.path.join(SAMPLES, name + '-200-1.png')).convert('RGB')
    bb = find_face_bbox(src)
    face = src.crop(bb)
    fw, fh = face.size
    scale = FACE_W / fw
    face = face.resize((FACE_W, int(fh * scale)), Image.LANCZOS)
    fw, fh = face.size

    if flags['persp']:
        face = perspective(face, 1.0)
    if flags['rot']:
        face = face.rotate(1.7, resample=Image.BICUBIC, expand=True,
                           fillcolor=(252, 252, 250))

    if flags['desk']:
        canvas = make_desk((CANVAS_W, CANVAS_H))
    else:
        canvas = Image.new('RGB', (CANVAS_W, CANVAS_H), (253, 253, 252))

    px = (CANVAS_W - fw) // 2
    py = FACE_PY

    if flags['desk']:
        # drop shadow
        sh = Image.new('RGBA', canvas.size, (0, 0, 0, 0))
        ImageDraw.Draw(sh).rectangle([px + 10, py + 14, px + fw + 10, py + fh + 14],
                                     fill=(0, 0, 0, 105))
        canvas = Image.alpha_composite(
            canvas.convert('RGBA'), sh.filter(ImageFilter.GaussianBlur(16))).convert('RGB')

    canvas.paste(face, (px, py))

    if flags['stamp']:
        # real invoice seals are ~40mm across on a ~190mm wide sheet => ~0.21;
        # pushed to 0.28 here so it reliably sits across the totals row
        d = int(fw * 0.28)
        st = render_stamp(d, company, font_size=max(18, int(d * 0.075)))
        # centred over the totals / tax column, bottom right of the face
        sx = px + int(fw * 0.72) - d // 2
        sy = py + int(fh * 0.62) - d // 2
        canvas = canvas.convert('RGBA')
        canvas.alpha_composite(st, (sx, sy))
        canvas = canvas.convert('RGB')

    if flags['light']:
        canvas = ImageChops.multiply(canvas, light_gradient(canvas.size))

    if flags['blur']:
        canvas = canvas.filter(ImageFilter.GaussianBlur(0.7))

    if flags['noise']:
        noise = Image.effect_noise(canvas.size, 7).convert('RGB')
        canvas = ImageChops.add(canvas, noise, scale=1.0, offset=-128)

    if flags['jpeg']:
        tmp = os.path.join(OUT, '_tmp.jpg')
        canvas.save(tmp, 'JPEG', quality=71, subsampling=2)
        canvas = Image.open(tmp).convert('RGB')
        os.remove(tmp)

    suffix = '' if preset == 'full' else '-' + preset
    dst = os.path.join(OUT, name + suffix + '.png')
    canvas.save(dst, 'PNG')
    info = os.path.getsize(dst)
    print('%-28s %-6s %sx%s %8d bytes  bbox=%s' % (
        name + suffix, preset, canvas.width, canvas.height, info, bb))


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--preset', default='full', choices=sorted(PRESETS))
    ap.add_argument('--only', default=None, help='substring filter on sample name')
    args = ap.parse_args()

    os.makedirs(OUT, exist_ok=True)
    for name, company in SAMPLES_LIST:
        if args.only and args.only not in name:
            continue
        process(name, company, args.preset)


if __name__ == '__main__':
    sys.stdout.reconfigure(encoding='utf-8', errors='replace')
    main()
