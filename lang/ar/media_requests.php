<?php

declare(strict_types=1);

return [
    'title' => 'طلبات الإعلام',
    'nav' => 'طلبات الإعلام',
    'empty' => [
        'heading' => 'لا توجد طلبات إعلامية بعد',
        'body' => 'ستظهر هنا الطلبات الموجّهة إلى فريق الإعلام للتصميم والتصوير والفيديو والمنشورات.',
    ],
    'status' => [
        'pm_approval' => 'بانتظار مدير البرنامج',
        'mm_approval' => 'بانتظار مدير الميديا',
        'to_claim' => 'بانتظار عضو من الفريق',
        'assigned' => 'معيّن، لم يبدأ',
        'in_progress' => 'قيد العمل',
        'int_review' => 'تدقيق مدير الميديا',
        'req_review' => 'مراجعة صاحب الطلب',
        'production' => 'قيد التنفيذ الخارجي',
        'delivery' => 'جاهز للتسليم',
        'text_review' => 'بانتظار تدقيق النص',
        'publishing' => 'جاهز للنشر',
        'needs_info' => 'تحتاج معلومات إضافية',
        'on_hold' => 'متوقف مؤقتًا',
        'delivered' => 'تم التسليم والأرشفة',
        'rejected' => 'مرفوض',
        'cancelled' => 'ملغى',
    ],
    'status_production_print' => 'قيد الطباعة',
    'errors' => [
        'illegal_transition' => 'هذه الخطوة (:step) غير ممكنة والطلب في حالة :status.',
        'note_required' => 'يرجى كتابة ملاحظة.',
    ],
];
