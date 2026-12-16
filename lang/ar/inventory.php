<?php

declare(strict_types=1);

return [
    'title' => 'المخزون',
    'nav' => 'المخزون',
    'empty' => [
        'heading' => 'لا توجد أجهزة مسجّلة بعد',
        'body' => 'ستظهر هنا الأجهزة والمعدّات بعد تسجيلها.',
    ],
    'assets' => [
        'nav' => 'سجل الأصول',
        'title' => 'سجل الأصول',
        'search' => 'بحث',
        'search_placeholder' => 'ابحث بالرمز أو الرقم التسلسلي أو الماركة أو الموديل',
        'export' => 'تصدير CSV',
        'columns' => [
            'tag' => 'الرمز',
            'category' => 'الصنف',
            'brand_model' => 'الماركة / الموديل',
            'serial' => 'الرقم التسلسلي',
            'status' => 'الحالة',
            'holder' => 'بعهدة',
            'location' => 'المدينة / المركز',
            'last_verified' => 'آخر تحقق',
        ],
        'export_columns' => [
            'brand' => 'الماركة',
            'model' => 'الموديل',
            'city' => 'المدينة',
            'center' => 'المركز',
            'purchase_price' => 'سعر الشراء',
            'currency' => 'العملة',
        ],
        'filters' => [
            'all_cities' => 'كل المدن',
            'all_categories' => 'كل الأصناف',
            'all_groups' => 'كل المجموعات',
            'all_holder_types' => 'كل أنواع الحامل',
            'category_group' => 'مجموعة الصنف',
            'holder_type' => 'نوع الحامل',
            'show_retired' => 'إظهار المُخرَجة من الخدمة',
        ],
        'empty' => [
            'heading' => 'لا توجد أصول مسجّلة بعد',
            'body' => 'ستظهر الأصول هنا بعد تسجيلها.',
        ],
        'no_matches' => 'لا توجد أصول تطابق هذه المرشّحات',
    ],
    'errors' => [
        'program_without_code' => 'هذا البرنامج بلا رمز. أضف رمزاً للبرنامج أولاً.',
        'city_without_code' => 'لا يوجد لهذه المدينة رمز صالح لرمز الأصل.',
        'tag_too_long' => 'رمز الأصل سيتجاوز 32 خانة. اختصر رمز المدينة أو البرنامج.',
        'duplicate_serial' => 'يوجد أصل آخر بهذا الرقم التسلسلي (:tag).',
        'center_outside_city' => 'هذا المركز ليس في المدينة المختارة.',
    ],
];
