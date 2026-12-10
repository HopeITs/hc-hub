# hc-hr: الحركات والاختصارات والنوافذ (مرجع المرحلة 1)

المصدر: hc-hr على `origin/main` (21509500، 2026-12-09)، نسخة `hc-hr-ref`.

## 1. متغيرات الحركة (`resources/css/tokens.css`)

| المتغير | القيمة | أين |
| --- | --- | --- |
| `--ease-fluid` | `cubic-bezier(0.32, 0.72, 0, 1)` | الأزرار والبطاقات (`ease-fluid`، 10 مواضع) |
| `--ease-sidebar` | `cubic-bezier(0.45, 0, 0.15, 1)` | فتح وإغلاق السايدبار، ظهور النصوص فيه |
| `--sidebar-duration` | `560ms` | عرض السايدبار وهامش المحتوى (`md:ms-20` ↔ `md:ms-64`) |

السايدبار: يبدأ مفتوحاً على شاشة ≥ 1280px إذا كان للدور أقسام غير "مساحتي"، وإلا مغلقاً. الحالة في `window.hcSidebarOpen` فقط: تبقى بين صفحات `wire:navigate` وتضيع مع التحديث. لا شيء محفوظ.

## 2. الحركات (`@keyframes`): 18

| الاسم | المدة والمنحنى | الملف | ما تحرّكه |
| --- | --- | --- | --- |
| `hc-spin` | 0.7s linear ∞ | components.css | مؤشر التحميل |
| `notif-pop` | 0.45s `cubic-bezier(0.34,1.56,0.64,1)` | app.css | ظهور شارة الإشعار |
| `notif-shake` | 0.8s `cubic-bezier(0.36,0.07,0.19,0.97)` | app.css | هزّ الجرس |
| `hc-badge-in` | 0.22s `cubic-bezier(.22,1.18,.36,1)` | dashboard.css | شارة البطاقة |
| `hc-panel-in` / `-rtl` | 0.2s `cubic-bezier(0.2,0.8,0.2,1)` | dashboard.css | دخول اللوحات |
| `hc-dslide` / `-rtl` | 0.2s `cubic-bezier(0.2,0.8,0.2,1)` | dashboard.css | انزلاق اللوحة الجانبية |
| `hc-sheet-in` | — | dashboard.css | الورقة السفلية (هاتف) |
| `hc-wiggle` | 0.34s ease-in-out ×3 | dashboard.css | اهتزاز البطاقة وقت التحرير |
| `hc-ring` | 2.6s ease-in-out ∞ | dashboard.css | حلقة التنبيه |
| `hc-wx-*` (7) | 1.3s–40s ∞ | dashboard.css | بطاقة الطقس (مطر، ثلج، شمس، برق، غيم) |

## 3. الانتقالات (transition)

- في CSS: 25 تعريفاً. الأكثر: `opacity` بين 120 و 320ms، و `max-width`/`padding` بـ 0.84s `cubic-bezier(.16,1,.3,1)` للسايدبار، و `transform 200ms var(--ease-fluid)`.
- في Blade: `duration-150` (67)، `duration-200` (27)، `duration-300` (25)، `ease-in-out` (24)، `ease-in` (13)، `ease-out` (11)، `ease-fluid` (10).
- النوافذ: `transition-opacity duration-150` للخلفية، و `opacity-0 scale-95 → opacity-100 scale-100` بـ 150ms `ease-out` للنافذة.
- كل حركة تتوقف مع `motion-reduce`.

للمقارنة: الـ hub فيه 72 `@keyframes`، منها 29 باسم `dk-*`.

## 4. الاختصارات

| المفتاح | العمل | المصدر |
| --- | --- | --- |
| `Ctrl+K` / `⌘K` | البحث العام | `livewire/layout/global-search.blade.php` |
| `?` | قائمة الاختصارات | `components/keyboard-shortcuts.blade.php` |
| `g` ثم `d` | لوحة التحكم | `app/Support/KeyboardShortcuts.php` |
| `g` ثم `e` | الموظفون | 〃 |
| `g` ثم `l` | الإجازات (HR، ثم فريقي، ثم إجازاتي) | 〃 |
| `g` ثم `c` | العقود (HR، ثم فريقي) | 〃 |
| `g` ثم `r` | التوظيف (طلبات، حملات، متقدمون، موافقات) | 〃 |
| `Esc` | إغلاق النافذة أو القائمة المفتوحة (45 موضعاً) | Alpine |
| الأسهم، `Home`، `End`، `Enter`، `Tab` | التنقل داخل القوائم والقوائم المنسدلة | Alpine |
| الأسهم ومعها تحرير | تحريك وتغيير حجم بطاقات لوحة التحكم | `dashboard/partials/tile.blade.php` |
| `Ctrl` + `=` / `-` / `0` | تكبير وتصغير المخطط التنظيمي | `resources/js/staffing-tree.js` |

الحرف لا يظهر إلا إذا كانت صفحته في قائمة الدور النشط. الاختصارات تُترك أثناء الكتابة، ومع Ctrl/Cmd/Alt، وداخل النوافذ والقوائم (`resources/js/shortcuts-guard.js`، ومختبرة بـ `tests/js/shortcuts-guard.test.mjs`).

## 5. النوافذ

| المكوّن | الاستعمال | السلوك |
| --- | --- | --- |
| `x-modal` (+ `modal/dialog`، `modal/actions`، `modal/cancel-btn`) | 36 ملفاً | مقاسات `sm` → `4xl`؛ `x-trap.inert`، Esc والنقر خارجها يغلقان، والتركيز يعود لما كان قبلها |
| `x-confirm-dialog` | 2 | تأكيد الحذف والأفعال النهائية |
| `recruitment/confirmation-modal` | التوظيف | تأكيد خطوات التوظيف |
| درج الموظف `livewire/employee/drawer` | قائمة الموظفين | لوحة جانبية |
| درج العقد `livewire/contract/contract-drawer` | العقود | لوحة جانبية |
| نافذة المحادثة ورصيفها `livewire/chat/{window,dock}` | كل الصفحات | نوافذ عائمة تُصغَّر |
| لوحة المساعدة `help/panel`، الجولة `tour/overlay`، المساعد `assistant/widget` | كل الصفحات | طبقات فوق الصفحة |
| قائمة الاختصارات | كل الصفحات | نافذة `max-w-md` |
| الشريط السفلي `livewire/layout/bottom-nav` | الهاتف | قائمة سفلية |
| `month-picker`، بطاقات التقويم والملاحظات | لوحة التحكم | منبثقات صغيرة |
