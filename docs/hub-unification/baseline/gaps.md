# الصفحات الناقصة: فحص يدوي لجرد المرحلة 1 (2026-12-10)

[pages-inventory.md](pages-inventory.md) ترك 52 صفحة بلا مقابل أكيد في الـ hub: 23 "missing" و 24 "manual" من hc-hr، و 5 "missing" من hc_tracking. هنا نتيجة فحص كل واحدة في الكود والـ routes.

## الخلاصة

| | العدد |
| --- | --- |
| موجودة في الـ hub (المطابقة اليدوية صحيحة) | 24 |
| مكرّرة أو مدموجة بمكان آخر: لا تُضاف | 19 |
| ناقصة فعلاً | 6 |
| تحتاج قرار المالك | 3، وسؤالان عامّان |

## موجودة (24)

كل مطابقات "manual" في hc-hr لها route فعلي في الـ hub: سجل النشاط، قواعد الإجازة السنوية، الإعدادات الأساسية، بنود الـ checklist بصفحاتها الخمس، المدن، أنواع العقود، طباعة العقد والملحق، فئات الدورات، المستلزمات الافتراضية، الأقسام، المستويات الوظيفية، أنواع الإجازات، أرصدة الإجازات، الهيكل (`hr/team`)، بطاقة الموظف (`ID/{card}`)، إعدادات الإشعارات، كلمة السر (`settings/security`)، إحصاءات العقود، أسباب إنهاء الخدمة.

## مكرّرة أو مدموجة: لا تُضاف (19)

| صفحة hc-hr | أين هي في الـ hub |
| --- | --- |
| `/archived-files/{folder?}`، `/folders/{folderId?}` | `hr/my-folders` و `hr/shared-folders` (الوحدة نفسها) |
| `/policies/folder` | تحويل إلى مجلد السياسات المشترك، موجود في المجلدات المشتركة |
| `/policies/{document}/file` | `hr/policies/{document}` |
| `/dashboard/window/{tile}` | موجودة باسمها (`dashboard.window`)؛ الجرد أخطأ |
| `/leaves/all` | `hr/leaves/team`: لـ HR تعرض طلبات محافظاته كلها |
| `/centers/create` | المراكز تُنشأ من مقترح Tracking؛ صفحة HR للقراءة فقط عن قصد |
| `/positions/create`، `/positions/{position}/edit` | نافذة `_form-modal` في `hr/positions` |
| `/programs/create`، `/programs/edit/{program}` | نافذة في صفحة البرامج |
| `/board/meetings/{meeting}/pdf` | `hr/board/meetings/{meeting}/print` |
| `/contracts/{contract}/export-preview`، `…/amendments/{amendment}/export-preview` | صفحتا الطباعة `hr.contracts.print` و `hr.contracts.amendments.print` |
| `/attendance/export/pdf`، `/attendance/export/xlsx` | `hr/attendance/print` و `hr/attendance/xlsx` |
| `/recruitment/campaigns/{campaign}/publishing` | تحويل إلى قسم في صفحة الحملة؛ في الـ hub صفحتا `links` و `invites` للحملة |
| `/department-tasks` (hc_tracking) | Rit حذفها من الـ hub عن قصد (`d471b2b7`، 2026-11-26): كانت تكرّر صفحة المهام، وأفعالها (تسليم، قبول، إرجاع) صارت في صفحة المهمة |
| `/settings/app` (تثبيت التطبيق) | شريط ونافذة التثبيت `notifications/install-banner` و `install-modal` |

## ناقصة فعلاً (6)

| الصفحة | ماذا تفعل | من أين | لمن |
| --- | --- | --- | --- |
| `/employees/interests/{interest?}` | من يشاركك اهتماماً (الـ hub يعرض الاهتمامات في الملف فقط) | hc-hr `InterestPeople` | HR (Rit) |
| `/folder-files/{media}/office-preview` | معاينة Word و Excel و PowerPoint كـ PDF؛ الـ hub يعاين PDF والصور فقط | hc-hr `ArchiveFileController@officePreview` | HR (Rit) |
| `/recruitment/offers/{offerId}/letter` | رسالة عرض العمل PDF | hc-hr `RecruitmentJobOfferLetterController` | HR (Rit) |
| `/employee-statistics/{mode}` | بيانات رسم توزيع الموظفين في بطاقة hc-hr الرئيسية | hc-hr `EmployeeStatistics` | HR (Rit، مع بطاقات الرئيسية) |
| `/report-templates/library`، `/report-templates/library/{programTemplate}` | مكتبة قوالب البرامج وبنك الأسئلة؛ الـ hub ليس فيه نموذج `ProgramTemplate` أصلاً (بنك الأسئلة موجود في `admin/narrative-questions`). جزء من عمل أكبر في hc_tracking لم يُنقل: Report Template Builder و Report Tracker والموافقة على مرحلتين (فرع `monthly-report-template-edits`، 2026-12-02 إلى 12-09، نحو 20 ألف سطر) | hc_tracking | النقل اليومي (Rit) |

## تحتاج قرار المالك (3، وسؤالان عامّان)

| الموضوع | الفرق | السؤال |
| --- | --- | --- |
| `/access-management` (hc-hr) | hc-hr يعطي الموظف صلاحيات مفردة فوق أدواره، ودوراً نشطاً. الـ hub (`admin/users`) يعطي أدواراً فقط، وكل الأدوار معاً (قرار 2026-12-10) | ✅ نعم (قرار 2026-12-11): كانت موجودة في تبويب المستخدمين، وأُضيفت قائمة hc-hr للصلاحيات الشخصية فقط ([decisions.md](../decisions.md)) |
| `/report-templates/create` و `/report-templates/{reportTemplate}` (hc_tracking) | hc_tracking فيه صفحة قالب مستقلة بخطوات إنشاء، وتقويم، ومن يعبّئ، ونقاش، وسجل. الـ hub يعمل القالب داخل تبويب في صفحة المشروع، وقائمة "Templates to confirm" | ننقل صفحة القالب المستقلة (قرار 2026-12-11)، بعد جرد ما أُضيف إلى hc_tracking |
| hc_tracking ما زال يتطوّر | آخر تعديل فيه 2026-12-09، وآخر نسخ لقوالب التقارير إلى الـ hub 2026-12-02 | يجب جرد ما أُضيف إلى hc_tracking بعد النسخ، لا الصفحات فقط |
| hc-hr المرجعي | النسخة المحلية `hc-hr-ref` هي المقارنة؛ إن كان hc-hr الحقيقي أحدث فقد تنقص أشياء أخرى | هل `hc-hr-ref` آخر نسخة؟ |

## ما بُني (2026-12-10)

| الناقص | النتيجة |
| --- | --- |
| `/employees/interests` | ✅ نُقلت ميزة hc-hr كاملة: قسم «عني» في ملف الموظف (`hr::employees.about-me`)، الاهتمامات المشتركة (`interests`، `employee_interest`)، صفحة `hr/employees/interests/{interest?}`، وإشعار التطابق (مرة في اليوم كحد أقصى). `tests/Feature/Hr/AboutMeTest.php` |
| `/folder-files/{media}/office-preview` | ✅ معاينة نص Word و Excel من صفحة المجلد (`OfficePreview`). تحويل PDF بـ LibreOffice لم يُنقل: hc-hr نفسه يبقيه مطفأً على الخادم. `tests/Feature/Hr/ArchiveOfficePreviewTest.php` |
| `/recruitment/offers/{offerId}/letter` | ✅ صفحة طباعة عربية `hr/recruitment/offers/{id}/letter` بدل PDF (الـ hub لا يحمل Browsershot، مثل طباعة العقد)، وزرّها في صفحة العرض بعد الإرسال. الاختبار في `RecruitmentScenarioParityTest` |
| `/employee-statistics/{mode}` | مكرّر: رسم حركة الموظفين (جدد، منتهية، إنهاء؛ شهري، فصلي، سنوي) موجود في `hr/statistics/general`، يُحسب في الخادم |
| مكتبة قوالب البرامج | لم تُبنَ: تعتمد على Report Template Builder (12 migration منذ 2026-12-02) وعلى حذف المشاريع Y-18، و Rit ينقل Y-18 على شرائح (الشريحة 1 فقط في الـ hub) |

## من ينقل؟

Rit ينقل تحديثات hc-hr و hc_tracking إلى `main` كل يوم (آخرها 2026-12-10). لا شيء من الستة على `main`. يجب أن يقول Rit إن كان تركها عن قصد أو أنها في الطابور، قبل أن يعمل عليها أحد آخر، وإلا يُنقل الشيء مرتين.

## حدود هذا الفحص

- قارن الصفحات فقط. أداة داخل صفحة موجودة (زر، فلتر، تصدير) لا تظهر هنا.
- لم يفتح أي صفحة في المتصفح: قرأ الـ routes والكود.

## جرد ثانٍ: ما وراء الصفحات (2026-12-11)

الجرد الأول قارن الصفحات فقط. هذا الجرد قارن ثلاثة أشياء أخرى: مفاتيح التشغيل في `.env`، الأدوات التي يضعها hc-hr في كل صفحة، وكل migration أُضيفت إلى hc-hr و hc_tracking منذ 2026-11-25 (هل جداولها وأعمدتها في الـ hub؟). فُحص `origin/main` وكل الفروع البعيدة بعد `git fetch`: لا شيء مما يلي موجود في أي منها.

### مطفأ وليس ناقصاً

| الشيء | الحالة |
| --- | --- |
| الدردشة (Chat) | منقولة كاملة (`modules/Hr/Support/Chat`، الـ dock، الصفحة)، لكن `CHAT_ENABLED=false` في `.env` الـ hub، وهي `true` في hc-hr |

### أدوات hc-hr في كل صفحة، غير موجودة في الـ hub

| الأداة في hc-hr | الحجم | ملاحظة |
| --- | --- | --- |
| المساعد العائم `x-assistant.widget` | 126 سطراً | صفحة `hr/assistant` موجودة؛ الزر العائم لا |
| نموذج الملاحظات `feedback.feedback-form` | 211 | صفحة قراءة الملاحظات `hr/feedback` موجودة؛ الإرسال من كل صفحة لا |
| درج الشخص `position.profile-drawer` | 416 | أي اسم يفتح بطاقة الشخص |
| لوحة المساعدة `x-help.panel` و `x-help.button` | 190 | |
| الشريط السفلي للموبايل `layout.bottom-nav` | 249 | |
| كاتب الإعلانات من أي صفحة `messages.announcement-composer` | 366 | الإعلانات موجودة داخل صفحة قوالب الرسائل فقط |
| زر «راسل» أينما ظهر شخص (fb5f40f8) | | يعتمد على الدردشة والدرج |
| البحث الشامل `layout.global-search` | 764 | مكرّر: شريط Ask في الـ hub |
| مبدّل الدور `auth.role-switcher` | | مكرّر عن قصد: كل الأدوار معاً (قرار 2026-12-10) |

### hc-hr: ميزات بعد 2026-11-25 جداولها أو أعمدتها غير موجودة

| الميزة | migrations hc-hr |
| --- | --- |
| الإجازة السنوية 2027 (L0 إلى L6): حاسبة الاستحقاق، قواعد الإشعار عند الإنهاء، خيار الترحيل بعد الانقطاع، تقرير المقارنة | `2026_12_14_000000_prepare_annual_leave_2027` |
| أتمتة التوظيف: الاختيار التلقائي بعد المقابلات، القائمة القصيرة التلقائية، مقابلات كسر التعادل، استبدال المرشّح عند رفض العرض، طلبات بلا نموذج (Center Keeper)، ترقيم المقابلات وهدفها | `2026_12_10_000001..4`، `2026_12_11_000001`، `2026_12_12_000000`، `2026_12_13_000000` (اثنتان) |
| فرز الذكاء الاصطناعي للطلبات (M4) | `2026_12_01_000000_create_recruitment_ai_screenings_table` |
| كلمة مرور مؤقتة وتأجيل إعداد كلمة المرور للحسابات الجديدة | `2026_12_07_000002`، `2026_12_12_000001` |
| مراجعة الخبر قبل نشره | `2026_11_26_000010_add_review_to_news_table` |

### hc_tracking: ميزات بعد 2026-11-25 جداولها أو أعمدتها غير موجودة

| الميزة | migrations hc_tracking |
| --- | --- |
| منشئ قوالب التقارير المستقل ومكتبة قوالب البرامج: الحقول، من يعبّئ، طلبات التعديل، النقاش، المتابعون، المستفيدون، أنواع الأدلة | 17 migration بين `2026_12_02_150000` و `2026_12_04_105657` |
| الموافقة على مرحلتين للتقرير الشهري، وملاحظاته | `2026_12_04_115304_add_two_step_approval_to_monthly_reports` |
| تقارير المانح الخاصة (تغطي أكثر من مقترح) | `2026_12_09_102244_add_special_columns_to_donor_reports_table` |
| مخاطر لكل برنامج، ومخاطر في التقرير الشهري | `2026_11_25_164537..40` |
| تحويلات روابط المشاريع المحذوفة (Y-18) | `2026_12_02_155538_create_project_redirects_table` |

### حدود هذا الجرد

- يكشف ما أضاف جدولاً أو عموداً. تعديل سلوك بلا migration (قاعدة، رسالة، فلتر) لا يظهر هنا؛ لذلك تُقرأ قائمة commits المصدرين أيضاً عند نقل كل ميزة.
- قاعدة الـ hub المفحوصة: `hc_hub_demo` بعد كل migrations الـ hub.

### التقدّم (2026-12-11)

- الدردشة: شُغّلت (`CHAT_ENABLED=true` في `.env` و `.env.example`).
- مراجعة الخبر: منقولة (`NewsApproval`، حالتا pending و rejected، صندوق المراجعة في صفحة الخبر). اختبار: `tests/Feature/Hr/NewsApprovalTest.php`.
- كلمة المرور المؤقتة: منقولة (`TemporaryPassword`، `EnsurePasswordChanged`، نموذج تغيير كلمة المرور في صفحة الأمان، عرضها لـ HR في تبويب التواصل). اختبار: `tests/Feature/Auth/TemporaryPasswordTest.php`. `password_setup_held_at` لا يلزم: الـ hub لا يرسل رابط إعداد كلمة مرور.
- الشريط السفلي للموبايل: مكرّر (`x-desk.phone-bar`).
- الباقي بالترتيب: درج الشخص وزر «راسل»، نموذج الملاحظات، لوحة المساعدة، المساعد العائم، كاتب الإعلانات؛ ثم أتمتة التوظيف، الإجازة السنوية 2027، ثم ميزات hc_tracking.

### مزامنة hc_tracking (2026-12-14)

- نُقلت ميزات hc_tracking كلها في الجدول أعلاه: منشئ قوالب التقارير ومكتبة قوالب البرامج، الموافقة على مرحلتين، تقارير المانح الخاصة، مخاطر البرنامج، وتحويلات روابط المشاريع (Y-18: المشروع صار صفّ مكان في المقترح، ولا جدول `projects`). commit `24c73ac9` ثم إصلاحات لم تُحفظ بعد.
- أُضيف بعدها: إضافة البرامج وتعديلها (D-68، `SaveProgram`)، وتصدير المصفوفة PDF (`mpdf/mpdf`)، ومهام الأقسام عند تغيّر حالة المقترح (`CreateStageTasksOnStatusChanged`)، ومنتقي أدوار الإشراف في إعدادات الإشعارات كنافذة خفيفة بدل قائمة Flux لكل صف.
- حُذف ما حذفه hc_tracking: الأمر `BackfillIndicatorRows`، صفحات `reports` و `donor-reports` و `monthly-reports` القديمة (تقارير المانح الآن في متتبّع التقارير)، وتبويبات صفحة الاتفاقية.
- اختبارات صارت بلا معنى بعد قاعدة البيانات الواحدة (A2) أو Y-18 أُعطيت `skip` مع سببها: إعادة استيراد البرامج من HR، `Program::syncFromHr`، مدينة لا يعرفها HR (صار مفتاحاً خارجياً)، وتغيير برنامج صفّ "يحمل مشروعاً"، وبطاقات ملخّص المصفوفة.
- الحزمة الكاملة: 9666 اختباراً، 9598 نجحت؛ والتسعة الفاشلة أُصلحت أو حُسمت بعدها.
- حدّ هذا العمل: المزامنة طبّقت commits hc_tracking كـ patches، فقد يبقى ملف لم يصله تعديل؛ وُجد ملفّان من هذا النوع (`ProposalOwnerNotifier`، `EditsCentreTargets`) وأُصلحا. مقارنة سريعة لباقي الملفات أظهرت فروقاً أغلبها تعديلات مقصودة في الـ hub، ولم تُراجَع كلها سطراً سطراً.
