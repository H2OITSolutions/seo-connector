#!/usr/bin/env python3
"""Build the release zip:  python3 tools/build-zip.py <out-dir>

Packs seo-autopilot-connector/*.php (never site-key.php) into <out-dir>/seo-autopilot-connector-<version>.zip. The zip is
byte-for-byte reproducible from a commit (fixed order, dates and modes). Prints "<version> <sha256>". Standard library only.
"""
import hashlib
import io
import os
import re
import sys
import zipfile

SRC = os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "seo-autopilot-connector")


def build():
    main_php = open(os.path.join(SRC, "seo-autopilot-connector.php")).read()
    ver = re.search(r"const VERSION\s*=\s*'([0-9]+\.[0-9]+\.[0-9]+)'", main_php).group(1)
    if " * Version: %s\n" % ver not in main_php:
        sys.exit("the plugin header Version and the VERSION constant differ")
    buf = io.BytesIO()
    with zipfile.ZipFile(buf, "w", zipfile.ZIP_DEFLATED) as z:
        for f in sorted(os.listdir(SRC)):
            if f.endswith(".php") and f != "site-key.php":
                zi = zipfile.ZipInfo("seo-autopilot-connector/" + f, (2026, 1, 1, 0, 0, 0))
                zi.compress_type = zipfile.ZIP_DEFLATED
                zi.external_attr = 0o644 << 16
                z.writestr(zi, open(os.path.join(SRC, f), "rb").read())
    return ver, buf.getvalue()


if __name__ == "__main__":
    ver, data = build()
    out = sys.argv[1]
    os.makedirs(out, exist_ok=True)
    open(os.path.join(out, "seo-autopilot-connector-%s.zip" % ver), "wb").write(data)
    print(ver, hashlib.sha256(data).hexdigest())
