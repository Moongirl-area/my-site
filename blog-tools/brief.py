#!/usr/bin/env python3
"""
همه‌ی چیزی که اجرای روزانه برای شروع لازم دارد، در یک خروجی کوتاه.

جای این‌ها را می‌گیرد: خواندن calendar.json، خواندن لاگ‌ها، گشتن دنبال
مطالب منتشرشده برای لینک داخلی، و چک کردن صف عکس.

    python3 blog-tools/brief.py           # خلاصه‌ی امروز
    python3 blog-tools/brief.py --slots 4 # چهار اسلات بعدی
"""
import json, os, re, sys, glob, datetime
from zoneinfo import ZoneInfo

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
BLOG = os.path.join(ROOT, 'theme/content/blog')
PLAN = os.path.join(ROOT, 'blog-plan')


def jload(p):
    with open(p, encoding='utf-8') as f:
        return json.load(f)


def main():
    n_slots = 2
    if '--slots' in sys.argv:
        n_slots = int(sys.argv[sys.argv.index('--slots') + 1])

    now = datetime.datetime.now(ZoneInfo('Asia/Tehran'))
    today = now.date()
    tomorrow = (today + datetime.timedelta(days=1)).isoformat()

    cal = jload(os.path.join(PLAN, 'calendar.json'))
    all_planned = [p for p in cal['posts'] if p.get('status') == 'planned']
    planned = [p for p in all_planned if datetime.datetime.fromisoformat(p['publish_at']) >= now]
    overdue = [p for p in all_planned if datetime.datetime.fromisoformat(p['publish_at']) < now]
    planned.sort(key=lambda p: (p.get('publish_at', ''), p.get('n', 0)))

    print('# امروز %s — کار برای %s' % (today.isoformat(), tomorrow))

    print('\n## اسلات‌های بعدی (از تقویم)')
    for p in planned[:n_slots]:
        print('  #%s %s %s/%s | kw: %s | %s'
              % (p['n'], p['publish_at'][:16], p['category'], p['slug'],
                 p.get('focus_keyword', ''), p.get('intent', '')))
    print('  مانده: %d planned آینده' % len(planned))
    if overdue:
        print('  عقب‌افتاده (انتشار با تاریخ گذشته ممنوع؛ باززمان‌بندی با دلیل):')
        for p in overdue:
            print('    %s %s' % (p['publish_at'][:16], p['slug']))

    # نسبت تجاری/مناسبتی از سه مطلب آخرِ منتشرشده
    pub = [p for p in cal['posts'] if p.get('status') == 'published']
    pub.sort(key=lambda p: p.get('publish_at', ''))
    seasonal = sum(1 for p in pub[-3:] if p['category'] in ('seasonal',))
    print('  سه مطلب آخر: %d مناسبتی از ۳ (هدف: ۱ از ۳)' % seasonal)

    print('\n## مطالب منتشرشده (برای لینک داخلی #sp-link-<نامک>)')
    rows = []
    for meta in sorted(glob.glob(os.path.join(BLOG, '*/*/meta.json'))):
        m = jload(meta)
        d = os.path.dirname(meta)
        txt = ''
        hp = os.path.join(d, 'post.html')
        if os.path.exists(hp):
            txt = re.sub(r'<[^>]+>', ' ', open(hp, encoding='utf-8').read())
        rows.append((m['slug'], m.get('category', ''), len(txt.split()),
                     m.get('publish_at', '')[:10], m.get('pillar') and 'ستون' or ''))
    for s, c, w, dt, pil in rows:
        print('  %-34s %-15s %5d کلمه  %s %s' % (s, c, w, dt, pil))

    print('\n## صف عکس')
    q = [os.path.basename(f) for f in glob.glob(os.path.join(PLAN, 'image-queue/*.jpg'))]
    print('  ' + (', '.join(q) if q else 'خالی — عکس باید ساخته شود'))

    print('\n## آخرین لاگ')
    logs = sorted(glob.glob(os.path.join(PLAN, 'log/2*.md')))
    if logs:
        print('  فایل: %s' % os.path.relpath(logs[-1], ROOT))
        body = open(logs[-1], encoding='utf-8').read()
        for head in ('## مشکل‌ها / برای مهسا', '## تقویت شد'):
            i = body.find(head)
            if i > -1:
                j = body.find('\n## ', i + 4)
                print('\n  ' + body[i:(j if j > -1 else len(body))].strip()[:900].replace('\n', '\n  '))


if __name__ == '__main__':
    main()
