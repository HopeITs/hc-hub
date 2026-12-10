# السرعة: hc-hr مقابل الـ hub

مولَّد بـ `compare.py`. الأرقام وسيط 3 قياسات لكل صفحة: إنجليزي، فاتح، سايدبار مفتوح، 1440×900، على الجهاز المحلي (بلا شبكة).
`load` = انتهاء تحميل الصفحة (ms). `TTFB` = زمن أول بايت من الخادم (ms). `KB` = حجم ما نُقل.

**63 صفحة مشتركة.** الـ hub أبطأ في 0 منها.

| | hc-hr | الـ hub |
| --- | --- | --- |
| TTFB (وسيط) | 695 | 246 |
| load (وسيط) | 892 | 359 |
| الطلبات (وسيط) | 19 | 17 |
| KB (وسيط) | 1026 | 2019 |

## كل صفحة (الأقرب إلى hc-hr أولاً)

| صفحة hc-hr | صفحة الـ hub | load hc-hr | load hub | TTFB hc-hr | TTFB hub | KB hc-hr | KB hub |
| --- | --- | --- | --- | --- | --- | --- | --- |
| `/contracts/create` | `/hr/contracts/create` | 789 | 511 | 609 | 288 | 1110 | 2115 |
| `/settings/notifications` | `/notifications-settings` | 817 | 521 | 597 | 328 | 1120 | 2807 |
| `/board/meetings` | `/hr/board/meetings` | 675 | 355 | 552 | 255 | 966 | 1990 |
| `/checklist-items/pending-delivers` | `/hr/checklists/pending-delivers` | 702 | 333 | 592 | 246 | 965 | 1988 |
| `/attendance/timesheets` | `/hr/attendance` | 736 | 359 | 593 | 240 | 971 | 2013 |
| `/attendance/upload` | `/hr/attendance/upload` | 688 | 300 | 571 | 203 | 964 | 1989 |
| `/message-templates` | `/hr/message-templates` | 745 | 345 | 614 | 243 | 964 | 2013 |
| `/onboarding/policies` | `/hr/onboarding/policies` | 724 | 311 | 593 | 224 | 962 | 1983 |
| `/basic-settings` | `/hr/settings` | 797 | 382 | 592 | 275 | 1145 | 2052 |
| `/checklist-items/pending-returns` | `/hr/checklists/pending-returns` | 712 | 296 | 603 | 212 | 963 | 1988 |
| `/notifications` | `/notifications` | 778 | 359 | 648 | 274 | 963 | 2053 |
| `/checklist-items/all` | `/hr/checklists` | 731 | 307 | 621 | 229 | 964 | 1990 |
| `/entitlements` | `/hr/entitlements` | 776 | 341 | 649 | 245 | 963 | 1987 |
| `/onboarding/my-first-days` | `/hr/onboarding/my-first-days` | 751 | 314 | 621 | 236 | 963 | 1981 |
| `/checklist-items/done-requests` | `/hr/checklists/done-requests` | 775 | 332 | 626 | 242 | 1002 | 1989 |
| `/recruitment/applicants` | `/hr/recruitment/applicants` | 874 | 431 | 655 | 269 | 1061 | 2109 |
| `/badges` | `/hr/badges` | 777 | 331 | 611 | 227 | 1016 | 1992 |
| `/reports/leaving-reasons` | `/hr/reports/leaving-reasons` | 844 | 390 | 683 | 258 | 1003 | 2024 |
| `/recruitment/interviews` | `/hr/recruitment/interviews` | 859 | 391 | 706 | 279 | 996 | 2004 |
| `/employees/create` | `/hr/employees/create` | 883 | 410 | 706 | 288 | 1044 | 2054 |
| `/reports` | `/hr/reports` | 764 | 291 | 628 | 199 | 964 | 1987 |
| `/onboarding/required-policies` | `/hr/onboarding/required-policies` | 802 | 326 | 664 | 243 | 963 | 1982 |
| `/holidays` | `/hr/holidays` | 842 | 357 | 670 | 248 | 1014 | 2016 |
| `/reports/recruitment-funnel` | `/hr/reports/recruitment-funnel` | 842 | 354 | 695 | 227 | 972 | 2008 |
| `/settings/password` | `/settings/security` | 783 | 292 | 648 | 198 | 969 | 2058 |
| `/statistics/contract` | `/hr/statistics/contracts` | 873 | 382 | 675 | 264 | 1026 | 2001 |
| `/reports/training` | `/hr/reports/training` | 864 | 362 | 684 | 247 | 1002 | 2008 |
| `/mail-lists` | `/hr/mail-lists` | 920 | 415 | 704 | 274 | 1067 | 2139 |
| `/positions/critical` | `/hr/positions/critical` | 821 | 313 | 681 | 227 | 962 | 1982 |
| `/news/create` | `/hr/news/create` | 892 | 374 | 695 | 257 | 1009 | 2018 |
| `/recruitment/evaluation-indicators` | `/hr/recruitment/evaluation-indicators` | 876 | 358 | 697 | 243 | 1004 | 2033 |
| `/reports/vacancies` | `/hr/reports/vacancies` | 923 | 390 | 722 | 247 | 1013 | 2030 |
| `/leaves` | `/hr/leaves` | 893 | 356 | 705 | 272 | 1045 | 2009 |
| `/recruitment/offers` | `/hr/recruitment/offers` | 903 | 365 | 726 | 260 | 995 | 1999 |
| `/news` | `/hr/news` | 918 | 375 | 730 | 259 | 1028 | 2022 |
| `/policies` | `/hr/policies` | 819 | 268 | 665 | 177 | 963 | 1986 |
| `/mail-lists/check` | `/hr/mail-lists/check` | 954 | 392 | 730 | 270 | 1137 | 2093 |
| `/recruitment/requests` | `/hr/recruitment/requests` | 938 | 373 | 757 | 257 | 1011 | 2019 |
| `/recruitment/campaigns` | `/hr/recruitment/campaigns` | 886 | 312 | 705 | 203 | 1007 | 2004 |
| `/programs` | `/programs` | 962 | 384 | 777 | 262 | 1038 | 2049 |
| `/my-profile` | `/hr/my-profile` | 987 | 392 | 742 | 277 | 1132 | 2096 |
| `/activity-log` | `/hr/activity` | 973 | 358 | 691 | 243 | 1211 | 2010 |
| `/inbox` | `/hr/inbox` | 1040 | 414 | 827 | 215 | 1090 | 1996 |
| `/` | `/home` | 1072 | 438 | 742 | 254 | 1423 | 2561 |
| `/default-deliverables` | `/hr/checklists/default-deliverables` | 1007 | 366 | 785 | 249 | 1050 | 2018 |
| `/reports/leave` | `/hr/reports/leave` | 1015 | 364 | 861 | 247 | 991 | 2008 |
| `/leaves/balance` | `/hr/leaves/balances` | 1008 | 345 | 768 | 255 | 1166 | 1995 |
| `/annual-leave-rules` | `/hr/settings/annual-leave-rules` | 1083 | 411 | 614 | 200 | 1059 | 2019 |
| `/centers` | `/hr/centers` | 1046 | 356 | 773 | 255 | 1216 | 2000 |
| `/contracts` | `/hr/contracts` | 1080 | 317 | 767 | 189 | 1360 | 2024 |
| `/positions` | `/hr/positions` | 1147 | 370 | 829 | 232 | 1271 | 2040 |
| `/contract-types` | `/hr/settings/contract-types` | 1139 | 329 | 648 | 194 | 1025 | 2019 |
| `/employees` | `/hr/employees` | 1297 | 475 | 902 | 294 | 1426 | 2095 |
| `/checklist-items` | `/hr/settings/checklist-items` | 1212 | 367 | 704 | 205 | 1085 | 2028 |
| `/job-levels` | `/hr/settings/job-levels` | 1195 | 339 | 659 | 196 | 1075 | 2019 |
| `/termination-reasons` | `/hr/settings/termination-reasons` | 1226 | 369 | 695 | 187 | 1027 | 2019 |
| `/leave-types` | `/hr/settings/leave-types` | 1222 | 355 | 675 | 200 | 1110 | 2019 |
| `/cities` | `/hr/settings/cities` | 1280 | 376 | 715 | 190 | 1145 | 2052 |
| `/departments` | `/hr/settings/departments` | 1355 | 351 | 751 | 205 | 1110 | 2019 |
| `/course-categories` | `/hr/settings/course-categories` | 1382 | 334 | 770 | 188 | 1121 | 2019 |
| `/recruitment/indicator-rules` | `/hr/recruitment/indicator-rules` | 1601 | 524 | 1041 | 286 | 1654 | 2499 |
| `/org-chart` | `/hr/team` | 1481 | 391 | 1157 | 265 | 1577 | 2027 |
| `/team-calendar` | `/hr/team-calendar` | 1665 | 399 | 1430 | 260 | 1236 | 2093 |

## صفحات hc-hr بلا قياس مقابل في الـ hub (10)

`/access-management`, `/centers/create`, `/chat`, `/leaves/all`, `/policies/folder`, `/positions/create`, `/programs/create`, `/recruitment/approvals`, `/settings/app`, `/_ui`
