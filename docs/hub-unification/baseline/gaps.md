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
