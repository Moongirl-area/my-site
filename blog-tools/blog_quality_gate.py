#!/usr/bin/env python3
"""Read-only publication readiness audit. Never publishes incomplete articles."""
import datetime as dt
import json
import pathlib
import re
import sys
from zoneinfo import ZoneInfo

ROOT = pathlib.Path(__file__).resolve().parents[1]
BLOG = ROOT / "theme/content/blog"
CALENDAR = ROOT / "blog-plan/calendar.json"
now = dt.datetime.now(ZoneInfo("Asia/Tehran"))
posts = json.loads(CALENDAR.read_text(encoding="utf-8"))["posts"]
problems = []
missing = []
ready = []
for slot in posts:
    when = dt.datetime.fromisoformat(slot["publish_at"])
    if when < now or when > now + dt.timedelta(days=2):
        continue
    if slot.get("status") == "skipped":
        continue
    slug = slot["slug"]
    folder = BLOG / slot["category"] / slug
    meta_file, post_file = folder / "meta.json", folder / "post.html"
    if not meta_file.is_file() or not post_file.is_file():
        missing.append(f"{when.isoformat()} {slug}: not prepared yet")
        continue
    meta = json.loads(meta_file.read_text(encoding="utf-8"))
    html = post_file.read_text(encoding="utf-8")
    wc = len(re.sub(r"<[^>]+>", " ", html).split())
    if not 1000 <= wc <= 1800:
        problems.append(f"{slug}: {wc} words (required 1000..1800)")
    if '<div class="sp-ptable"' not in html:
        problems.append(f"{slug}: missing cost table")
    if len(re.findall(r"<h2\\b", html)) < 3:
        problems.append(f"{slug}: fewer than three H2")
    if len(re.findall(r'href="#sp-link-', html)) < 3:
        problems.append(f"{slug}: fewer than three internal links")
    if len(meta.get("faq", [])) < 3 or not meta.get("sources"):
        problems.append(f"{slug}: FAQ or source metadata missing")
    if meta.get("publish_at") != slot["publish_at"]:
        problems.append(f"{slug}: calendar/meta publication time mismatch")
    image = meta.get("image", {})
    expected = [f"{slug}.webp"] + [f"{slug}-{size}.webp" for size in (960, 640, 400)]
    for filename in expected:
        path = folder / filename
        if not path.is_file() or path.stat().st_size < 5000:
            problems.append(f"{slug}: missing/invalid {filename}")
    if not image.get("alt") or image.get("file") != expected[0]:
        problems.append(f"{slug}: image metadata incomplete")
    ready.append(slug)
print(f"Checked future slots: {len(ready)} articles with files, {len(missing)} unprepared, {len(problems)} invalid")
for issue in missing:
    print("PENDING:", issue)
for issue in problems:
    print("ERROR:", issue)
if problems:
    sys.exit(1)
