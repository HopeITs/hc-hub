<?php

/*
|--------------------------------------------------------------------------
| Media Requests
|--------------------------------------------------------------------------
|
| Merged under the `media-requests` key by MediaRequestsServiceProvider.
| Who is on the media team, who manages it and who approves for a program
| are not configured here: they come from hub permissions
| (media-requests.work / manage / approve) and programs.manager_id, read by
| Support\MediaTeam. Later tasks add their own keys (turnaround, coverage,
| request fields, …) when they port the behaviour that reads them.
|
*/

return [

    // A request is "late" once it has waited this long in one step; it cannot be nudged before.
    'late_after_hours' => 24,

    // Hours between two nudges of the same request.
    'nudge_every_hours' => 24,

    // A result waiting this many working minutes for the media manager's check is late, and they are told (half a day).
    'review_alert_minutes' => 240,

    // When the team works: the reminders count only these days (ISO weekdays) and hours.
    'work' => [
        'timezone' => 'Asia/Damascus',
        'days' => [1, 2, 3, 4, 5],
        'from' => '09:00',
        'to' => '17:00',
    ],

    'priorities' => ['high', 'normal', 'low'],

    /*
    | The media team's specialties. Everyone can do everything, but each person
    | has their own field: a request shows first to the people of its field and
    | they are suggested when it is assigned.
    |
    | "for": which request types belong to the field, as service code =>
    | '*' (every type) or a list of types. Services: 001 design, 002 photo,
    | 003 video, 004 LinkedIn post, 000 HC_PACK.
    | "title": how the field shows in an HR position title, e.g.
    | "Communication team member / Photographer". A title can name several,
    | separated by "/" or ","; a part marked "(on need)" is a second skill:
    | "Videographer / Editor / Photographer (on need)". Filming and editing are
    | apart: a videographer edits only when the title says Editor.
    */
    'specialties' => [
        'design' => ['icon' => 'pen', 'for' => ['001' => '*', '000' => '*', '004' => '*'],      // design and print; the photos of a LinkedIn post
            'title' => 'designer|(?<!animation\s)design|مصمم|تصميم(?!\s*(متحرك|موشن))'],
        'photo' => ['icon' => 'camera', 'for' => ['002' => '*'],                  // photography
            'title' => 'photographer|photography|مصور(?!\s*فيديو)'],
        'video' => ['icon' => 'video', 'for' => ['003' => ['shoot']],             // filming
            'title' => 'videographer|video(?!\s*editor)|فيديو|مصور\s*فيديو'],
        'montage' => ['icon' => 'layers', 'for' => ['003' => ['export']],         // video editing
            'title' => 'editor|editing|montage|مونتاج|مونتير|محرر\s*فيديو'],
    ],

    /*
    | Request files. They are stored with App\Support\StoredFiles (encrypted,
    | private disk) under "root"/<program>/<city>/<reference>/. A draft or
    | result may also be a link; only the types the hub stores (FileType) can
    | be uploaded, so open source files (.ai, .psd) travel as a link.
    */
    'files' => [
        'root' => 'media-requests',
        'max_per_upload' => 10,
        'max_kb' => 51200,
    ],

    // HC_PACK index: one [path, bytes] pair per file, relative to the pack root.
    // Rebuild with: php artisan media:pack-index "D:\000_HC_PACK_012025"
    'pack_index' => storage_path('app/media-requests/hc-pack.json'),

    /*
    | Archive naming, e.g. 002MP_ALP_Certificate_V3_03212026: the item code of a
    | request comes from its service, then (for design) its type and answers.
    */
    'naming' => [
        'service_codes' => ['000' => 'HCPACK', '002' => 'Photos', '003' => 'Video', '004' => 'LNKDN'],
        'default_code' => 'Design',
        'new' => [
            'by' => 'format',
            'codes' => [
                'social' => 'SocialMedia', 'poster' => 'Poster', 'cert' => 'Certificate', 'invite' => 'Invitation',
                'newsletter' => 'Newsletter', 'cover' => 'Cover', 'form' => 'Form', 'id' => 'ID',
            ],
            // A format whose code depends on a second answer: [answer key, value, code then, code otherwise].
            'variants' => [
                'brochure' => ['brochureType', 'flyer', 'Flyer', 'Brochure'],
                'rollup' => ['rollupSize', 'custom', 'Banner', 'Rollup'],
            ],
        ],
        'edit' => 'Edit',
        'print' => [
            'by' => 'printItem',
            'codes' => ['flyer' => 'Flyer', 'poster' => 'Poster', 'cert' => 'Certificate', 'card' => 'Card', 'brochure' => 'Brochure', 'rollup' => 'Rollup'],
            'default' => 'Print',
        ],
        'production' => [
            'by' => 'kind',
            'codes' => ['plexi' => 'Plexi', 'laser' => 'Laser', 'banner' => 'Banner', 'signage' => 'Signage', 'fabric' => 'Fabrication', 'stickers' => 'Stickers', 'merch' => 'Merch'],
            'default' => 'Production',
        ],
    ],

    /*
    | How people refer to programs in free text (the HC_PACK search). Keys are
    | program slugs.
    */
    'aliases' => [
        'programs' => [
            'DISC' => 'الديسك|ديسك|مركز التدريب|\bdisc\b',
            'SZ' => 'ستادي|study\s*zone|\bsz\b',
            'CU' => '[أا]كاديمي[ةه] ال[أا]طفال|جامع[ةه] ال[أا]طفال|children\s*university|\bcu\b',
            'LEAP' => 'ليب|\bleap\b',
            'CYG' => '\bcyg\b',
            'MP' => 'مشاريع صغيرة|المشاريع الصغيرة|micro\s*projects?|\bmp\b',
            'RLF' => 'إغاثة|اغاثة|relief|\brlf\b',
            'F2F' => 'عائلة لعائلة|family\s*to\s*family|\bf2f\b',
            'S2S' => 'مدرسة لمدرسة|school\s*to\s*school|\bs2s\b',
            'HWR' => 'غرفة الوظائف|homework|\bhwr\b',
            'ESP' => 'ريادة|entrepreneur|\besp\b',
            'HC' => 'مركز الرجاء|hope\s*center|\bhc\b',
        ],
    ],

];
