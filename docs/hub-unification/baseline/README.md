# خط الأساس لتوحيد الواجهة (المرحلة 1، 2026-12-10)

الخطة: [08-ui-unification.md](../08-ui-unification.md). كل ما هنا قراءة وقياس فقط، ولم يتغيّر شيء في كود الـ hub.
هذه الملفات معيار القبول للمراحل 2 إلى 8.

## المرجع

- **hc-hr:** `origin/main` على commit `21509500` (2026-12-09)، في نسخة منفصلة `C:\xampp\htdocs\hc-hr-ref` (git worktree)، بقاعدة `hc_hr_ref` المنسوخة من `hcsyriaapps_hr_test_db`. تعمل من `.claude/launch.json` باسم `hc-hr-ref` على المنفذ 8020.
- **الـ hub:** فرع `edits-by-hikmat` (`e127f7e6`)، ملفات مبنية (`npm run build`)، `php artisan serve` على 8001.
- الحساب: `super-admin@hopehr.test` في hc-hr (بدور super-admin)، و Super Admin في الـ hub.

## الملفات

| الملف | ما فيه |
| --- | --- |
| [pages-inventory.md](pages-inventory.md) | كل صفحة في hc-hr (151) و hc_tracking (85) ومقابلها في الـ hub |
| [motion-keys-dialogs.md](motion-keys-dialogs.md) | حركات hc-hr ومددها ومنحنياتها، الاختصارات، النوافذ |
| [speed.md](speed.md) | سرعة 63 صفحة مشتركة: hc-hr مقابل الـ hub |
| [speed-slow.md](speed-slow.md) · `gzip-proxy.mjs` · `speed-9/` | المرحلة 9: الموقعان على شبكة `Slow 4G`، أول زيارة وزيارة متكررة، مضغوطين كالخادم الحقيقي |
| [home-speed.md](home-speed.md) | التحميل الأول للرئيسية حتى تكتمل بطاقات الشاشة الأولى (المرحلة 4)، `home-speed.mjs` |
| [gaps.md](gaps.md) | فحص يدوي للصفحات الـ 52 التي بقيت بلا مقابل أكيد: موجودة، مكرّرة، ناقصة، تحتاج قرار |
| `hc-hr-pages.json` / `hub-pages.json` | قوائم الصفحات التي يزورها السكربت |
| `*-timings-*.json` | القياسات الخام |
| `capture.mjs` · `inventory.py` · `compare.py` | الأدوات، لإعادة القياس بعد كل مرحلة |
| [compare-ui.md](compare-ui.md) · `compare-ui.mjs` | معيار المرحلة 2: يقارن الحجم والحواف والألوان والخط لـ 26 زوجاً من المكوّنات بين صفحتي `/_ui`، فاتح وداكن (يحتاج المفتاح شغّالاً في الـ hub) |

**الصور المرجعية:** 810 صورة في `storage/app/ui-baseline/hc-hr/<en|ar>/<حالة>/<صفحة>.png` (98 MB).
الحالات: `light-open`، `light-closed`، `dark-open`، `dark-closed` (1440×900)، و `mobile` (390×844). 81 صفحة × 10.
الصور خارج git لأنها تحوي بيانات موظفين حقيقية.

## النتائج

### السرعة (وسيط 63 صفحة، إنجليزي)

| | hc-hr | الـ hub |
| --- | --- | --- |
| زمن تحميل الصفحة | 892 ms | 359 ms |
| زمن الخادم (TTFB) | 695 ms | 246 ms |
| حجم ما يُنقل | 1026 KB | 2019 KB |

- الـ hub أسرع في كل الصفحات الـ 63، على الجهاز المحلي.
- **لكن** الـ hub ينقل ضعف الحجم. على الجهاز المحلي لا يظهر هذا، وعلى شبكة بطيئة قد يقلب النتيجة. المرحلة 9 تقيس مع شبكة محدودة.
- العربي في hc-hr: وسيط التحميل 752 ms.

### أخطاء في hc-hr نفسه (ليست من السكربت)

| الصفحة | الخطأ |
| --- | --- |
| `/reports/profile-completeness` | **500**: رابط `employees.show` يُبنى بلا رقم موظف (`livewire/reports/profile-completeness.blade.php`) |
| `/statistics/general` | لا تهدأ الشبكة خلال 45 ثانية (طلبات متكررة) |
| `/assistant`، `/attendance/devices` | 404 في هذه النسخة المحلية |
| `/feedback`، `/recruitment/requests/{create,direct-open,team}` | 403 لدور super-admin |

وفي الـ hub: `/hr/chat` و `/hr/attendance/devices` يعطيان 404.

### الجرد

- hc-hr: 104 صفحة لها مقابل بالاسم أو الرابط، 24 بمطابقة يدوية تحتاج تأكيداً، 23 بلا مقابل واضح (أغلبها تصدير، طباعة، نماذج إنشاء صارت نوافذ).
- hc_tracking: 80 من 85 لها مقابل. الناقص: `department-tasks` وأربع صفحات `report-templates`.
- الحركات: 18 `@keyframes` في hc-hr مقابل 72 في الـ hub (29 منها `dk-*`).

## حدود هذا القياس

- البيانات مختلفة بين القاعدتين، والحساب مختلف، وبعض الصفحات المقابلة في الـ hub ليست الصفحة نفسها تماماً.
- القياس على الجهاز المحلي و `php artisan serve` (طلب واحد في كل مرة)، وليس على الخادم الحقيقي.
- السايدبار في hc-hr لا يُحفظ: الحالة تُفرض بـ `window.hcSidebarOpen` قبل تحميل الصفحة.

## إعادة القياس

```bash
cd docs/hub-unification/baseline
CAPTURE_PASSWORD=... node capture.mjs --base http://127.0.0.1:8020 --pages hc-hr-pages.json \
  --out ../../../storage/app/ui-baseline/hc-hr --email super-admin@hopehr.test --role super-admin --runs 3 \
  --puppeteer C:/xampp/htdocs/hc-hr-ref/node_modules/puppeteer
python compare.py hc-hr-timings-en.json hub-timings-en.json hub-pages.json speed.md
```

كلمة سر hc-hr هي `LOCAL_TEST_ACCOUNTS_PASSWORD` في `hc-hr-ref/.env`.
