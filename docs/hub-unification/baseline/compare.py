"""
Speed table for the UI unification: hc-hr page timings next to the hub page
that stands for it (both from capture.mjs, English, light theme, sidebar open,
median of the runs).

Usage: python compare.py <hc-hr timings.json> <hub timings.json> <hub-pages.json> <out.md>
"""
import json
import statistics
import sys


def load(path):
    return {row['page']: row for row in json.load(open(path, encoding='utf-8')) if row['status'] == 200}


def main(hr_path, hub_path, hub_pages_path, out_path):
    hr, hub = load(hr_path), load(hub_path)
    hub_paths = {page['name']: page['path'] for page in json.load(open(hub_pages_path, encoding='utf-8'))}
    both = sorted((page for page in hr if page in hub), key=lambda page: hub[page]['load'] - hr[page]['load'], reverse=True)
    median = lambda rows, field: round(statistics.median(row[field] for row in rows))

    lines = [
        '# السرعة: hc-hr مقابل الـ hub', '',
        'مولَّد بـ `compare.py`. الأرقام وسيط 3 قياسات لكل صفحة: إنجليزي، فاتح، سايدبار مفتوح، 1440×900، على الجهاز المحلي (بلا شبكة).',
        '`load` = انتهاء تحميل الصفحة (ms). `TTFB` = زمن أول بايت من الخادم (ms). `KB` = حجم ما نُقل.', '',
        f'**{len(both)} صفحة مشتركة.** الـ hub أبطأ في {sum(hub[p]["load"] > hr[p]["load"] for p in both)} منها.', '',
        '| | hc-hr | الـ hub |', '| --- | --- | --- |',
    ]
    for field, label in (('ttfb', 'TTFB (وسيط)'), ('load', 'load (وسيط)'), ('requests', 'الطلبات (وسيط)'), ('kb', 'KB (وسيط)')):
        lines.append(f'| {label} | {median([hr[p] for p in both], field)} | {median([hub[p] for p in both], field)} |')
    lines += ['', '## كل صفحة (الأقرب إلى hc-hr أولاً)', '',
              '| صفحة hc-hr | صفحة الـ hub | load hc-hr | load hub | TTFB hc-hr | TTFB hub | KB hc-hr | KB hub |',
              '| --- | --- | --- | --- | --- | --- | --- | --- |']
    for page in both:
        a, b = hr[page], hub[page]
        lines.append(f'| `{a["path"]}` | `{hub_paths.get(page, b["path"])}` | {a["load"]} | {b["load"]} | {a["ttfb"]} | {b["ttfb"]} | {a["kb"]} | {b["kb"]} |')
    only_hr = sorted(page for page in hr if page not in hub)
    lines += ['', f'## صفحات hc-hr بلا قياس مقابل في الـ hub ({len(only_hr)})', '', ', '.join(f'`{hr[p]["path"]}`' for p in only_hr), '']
    open(out_path, 'w', encoding='utf-8', newline='\n').write('\n'.join(lines))
    print(out_path)


if __name__ == '__main__':
    main(*sys.argv[1:5])
