#!/usr/bin/env python3
"""EA週報取り込みプラグインの配布zipを作る（tests/ は含めない）。
使い方: python3 wordpress-plugin/build-zip.py  → wordpress-plugin/dist/ea-weekly-importer-<版>.zip
"""
import os, re, zipfile
here = os.path.dirname(os.path.abspath(__file__))
src = os.path.join(here, 'ea-weekly-importer')
ver = re.search(r'^\s*\*\s*Version:\s*(\S+)', open(os.path.join(src, 'ea-weekly-importer.php'), encoding='utf-8').read(), re.M).group(1)
os.makedirs(os.path.join(here, 'dist'), exist_ok=True)
out = os.path.join(here, 'dist', f'ea-weekly-importer-{ver}.zip')
files = []
for root, dirs, names in os.walk(src):
    dirs[:] = sorted(d for d in dirs if d != 'tests')
    for n in sorted(names):
        files.append(os.path.join(root, n))
with zipfile.ZipFile(out, 'w', zipfile.ZIP_DEFLATED) as z:
    for f in files:
        info = zipfile.ZipInfo(os.path.join('ea-weekly-importer', os.path.relpath(f, src)), date_time=(2026, 12, 5, 0, 0, 0))
        info.external_attr = 0o644 << 16
        info.compress_type = zipfile.ZIP_DEFLATED
        z.writestr(info, open(f, 'rb').read())
print(out)
for f in files:
    print('  ', os.path.relpath(f, here))
