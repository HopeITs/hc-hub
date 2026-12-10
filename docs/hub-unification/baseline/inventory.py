"""
Page inventory for the UI unification (phase 1): every signed-in GET page of
hc-hr and hc_tracking, and the hub page that stands for it.

Usage: python inventory.py <routes-hc-hub.json> <routes-hc_tracking.json> <routes-hc-hr.json> <out.md>
Each routes file is `php artisan route:list --method=GET --json` of that app.

A page is matched by route name (hc-hr names gain the hub's "hr." prefix), then
by URI. ALIASES holds the hand-made matches for pages the hub renamed or moved;
they are marked "manual" so they get a second look.
"""
import json
import re
import sys

SKIP = ('api/', 'livewire', '_', 'iclock', 'broadcasting', 'storage', 'verify-email', 'confirm-password')

ALIASES = {
    'activity-log.index': 'hr.activity.index',
    'annual-leave-rules.index': 'hr.settings.annual-leave-rules',
    'basic-settings.index': 'hr.settings.index',
    'cities.index': 'hr.settings.cities',
    'contract-types.index': 'hr.settings.contract-types',
    'course-categories.index': 'hr.settings.course-categories',
    'departments.index': 'hr.settings.departments',
    'job-levels.index': 'hr.settings.job-levels',
    'leave-types.index': 'hr.settings.leave-types',
    'termination-reasons.index': 'hr.settings.termination-reasons',
    'basic-checklist-items.index': 'hr.settings.checklist-items',
    'checklist-items.index': 'hr.checklists.index',
    'checklist-items.done-requests': 'hr.checklists.done-requests',
    'checklist-items.pending-delivers': 'hr.checklists.pending-delivers',
    'checklist-items.pending-returns': 'hr.checklists.pending-returns',
    'default-deliverables.index': 'hr.checklists.default-deliverables',
    'leaves.balance': 'hr.leave.balances',
    'org.chart': 'hr.positions.team',
    'statistics.contract': 'hr.statistics.contracts',
    'employees.card': 'hr.employees.card.show',
    'contracts.export': 'hr.contracts.print',
    'contracts.amendments.export': 'hr.contracts.amendments.print',
    'settings.notifications': 'notification-settings.edit',
    'settings.password': 'security.edit',
}


def load(path):
    routes = json.load(open(path, encoding='utf-8'))
    return [r for r in routes if 'Authenticate' in ' '.join(r['middleware']) and not r['uri'].startswith(SKIP)]


def norm(uri):
    return re.sub(r'\{[^}]+\}', '{}', uri.strip('/'))


def main(hub_path, tracking_path, hr_path, out_path):
    hub = load(hub_path)
    names = {r['name'] for r in json.load(open(hub_path, encoding='utf-8')) if r['name']}
    uris = {norm(r['uri']): r['name'] for r in hub}

    def find(route, prefix):
        name = route['name'] or ''
        if name in ALIASES:
            alias = ALIASES[name]
            return (alias, 'manual') if alias in names else (alias + ' (not found)', 'missing')
        for candidate in (prefix + name, name):
            if name and candidate in names:
                return candidate, 'name'
        uri = norm(route['uri'])
        for candidate in (prefix.replace('.', '/') + uri, uri):
            if candidate in uris:
                return uris[candidate] or candidate, 'uri'
        return '', 'missing'

    lines = ['# جرد الصفحات: hc-hr و hc_tracking مقابل الـ hub', '',
             'مولَّد بـ `inventory.py`. "manual" = مطابقة يدوية تحتاج تأكيداً. "missing" = لا مقابل واضح في الـ hub: يُراجع يدوياً (قد تكون الصفحة مدموجة في صفحة أخرى أو نافذة).', '']
    for label, routes, prefix in (('hc-hr', load(hr_path), 'hr.'), ('hc_tracking', load(tracking_path), '')):
        rows = [(r, *find(r, prefix)) for r in sorted(routes, key=lambda r: r['uri'])]
        counts = {k: sum(1 for row in rows if row[2] == k) for k in ('name', 'uri', 'manual', 'missing')}
        lines += [f'## {label} ({len(rows)} صفحة)', '',
                  f'بالاسم {counts["name"]} · بالرابط {counts["uri"]} · يدوي {counts["manual"]} · بلا مقابل {counts["missing"]}', '',
                  '| الصفحة | اسم الـ route | مقابلها في الـ hub | المطابقة |', '| --- | --- | --- | --- |']
        lines += [f'| `/{r["uri"]}` | {r["name"] or "—"} | {hub_name or "—"} | {kind} |' for r, hub_name, kind in rows]
        lines.append('')
    open(out_path, 'w', encoding='utf-8', newline='\n').write('\n'.join(lines))
    print(out_path)


if __name__ == '__main__':
    main(*sys.argv[1:5])
