# السرعة على شبكة بطيئة (المرحلة 9، 2026-12-11)

الخطة: [08-ui-unification.md](../08-ui-unification.md) (المرحلة 9). خط الأساس على الجهاز المحلي في [speed.md](speed.md).

## طريقة القياس

`capture.mjs` بشبكة `Slow 4G` من puppeteer، إنجليزي، فاتح، سايدبار مفتوح، 1440×900. قاعدة الـ hub: `hc_hub_demo`.
لتكون المقارنة عادلة وقريبة من الخادم الحقيقي:

- **الضغط:** خوادم التجربة المحلية لا تضغط، والخادم الحقيقي يضغط (`mod_deflate` في `public/.htaccess`). كل تطبيق قيس خلف `gzip-proxy.mjs`، الوسيط نفسه للاثنين.
- **وضع الإنتاج:** الـ hub على خادم بـ `APP_DEBUG=false`، فيحمّل `livewire.min.js` كما في الإنتاج (مع debug يحمّل `livewire.js` غير المصغّر، 595 KB).
- **أول زيارة:** `--cold --no-sw`: لا cache للمتصفح، ولا service worker. عامل hc-hr يحفظ `/build/assets` في cache خاص به، فـ `--cold` وحده لا يفرغه.
- **زيارة متكررة:** cache المتصفح وservice worker مفعّلان، وسيط 3 قياسات.

## أول زيارة

**64 صفحة مشتركة.** الـ hub أبطأ في 0 منها.

| | hc-hr | الـ hub |
| --- | --- | --- |
| load (وسيط، ms) | 7237 | 5134 |
| DOMContentLoaded (وسيط، ms) | 7190 | 3482 |
| KB منقولة (وسيط) | 1048 | 670 |

## زيارة متكررة

**64 صفحة مشتركة.** الـ hub أبطأ في 0 منها.

| | hc-hr | الـ hub |
| --- | --- | --- |
| load (وسيط، ms) | 1891 | 1729 |
| DOMContentLoaded (وسيط، ms) | 1882 | 934 |
| KB منقولة (وسيط) | 526 | 143 |

عشر صفحات (إعدادات HR بعناوين hc-hr القديمة، و `/hr/inbox`) قيست بعنوانها الحقيقي: العنوان القديم يحوّل إليه، والتحويل رحلة إضافية على شبكة بطيئة. لا رابط في الـ hub يمرّ بالعناوين القديمة، فصار `hub-pages.json` يشير إلى العناوين الحقيقية.

## ما تغيّر

- **قبل:** في الزيارة المتكررة كان الـ hub أبطأ في كل الصفحات (4.5 ثانية مقابل 1.9)، لأنه ينزّل CSS و JS والخطوط من جديد في كل صفحة (نحو 500 KB): لا شيء يقول للمتصفح أن يحتفظ بها.
- **الإصلاح:** `public/.htaccess` يعطي `/build/assets/*` الترويسة `Cache-Control: public, max-age=31536000, immutable`. أسماء هذه الملفات تحمل بصمة محتواها، فكل build عنوان جديد ولا شيء يصير قديماً. جُرّب على Apache الـ XAMPP (المنفذ 8090) واختباره `HtaccessCachingTest`.
- لم يُلمس `public/sw.js`: قرار الفريق أن عامل الـ hub لا يخزّن شيئاً (`.ai/rules/components-notifications.md`).

## ما زال أثقل من hc-hr (لا يبطئ صفحة اليوم)

- ملف CSS واحد 1 MB (156 KB مضغوطاً): ثلثه تقريباً (341 KB) أنماط الـ Desk، وكثير منها لم يعد يستعمله شيء.
- القائمة الجانبية 241 KB من HTML في كل صفحة: كل رابط مكتوب مرتين (القائمة والقائمة المنبثقة) مع أيقونة SVG كاملة.
- خمسة أوزان من خط SomarSans (160 KB) تبدأ بعد انتهاء الـ CSS.

## إعادة القياس

```bash
# الـ hub بلا debug، وhc-hr، كل منهما خلف الوسيط
(cd public && DB_DATABASE=hc_hub_demo APP_DEBUG=false php -S 127.0.0.1:8003 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php)
IMMUTABLE=1 node gzip-proxy.mjs 8103 8003
node gzip-proxy.mjs 8120 8020
# أول زيارة (ثم بلا --cold --no-sw و --runs 3 للزيارة المتكررة)
CAPTURE_PASSWORD=password node capture.mjs --base http://127.0.0.1:8103 --pages hub-pages.json --out <dir> --email demo@hub.test \
  --langs en --states light-open --runs 1 --network "Slow 4G" --cold --no-sw --no-shots --puppeteer C:/xampp/htdocs/hc-hr-ref/node_modules/puppeteer
```

القياسات الخام في `speed-9/`.
