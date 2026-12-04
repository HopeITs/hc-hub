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
        'same_day_until' => '13:00',        // sent before this on a working day, that day counts
        'outside_days' => [1, 2, 3, 4],     // Monday to Thursday: the team works and the market is open
        'turnaround' => [
            '001.new' => [4, 0],            // new design
            '001.edit' => [1, 0],           // small change to an existing design
            '001.print' => [1, 2],          // print an existing design: prepare the file, then the print shop
            '001.production' => [2, 5],     // plexi, laser, signage…: design, then the workshop
            '002.shoot' => [2, 0],          // photos ready after the event
            '002.export' => [2, 0],         // selecting and retouching photos
            '003.shoot' => [3, 0],          // filming, first cut
            '003.export' => [5, 0],         // video editing
            '000.pack' => [1, 0],           // a ready file from HC_PACK
            '004.post' => [2, 0],           // LinkedIn: photos ready and the text checked
        ],
        'print_with_design' => 2,           // outside days added when a new design is also printed
    ],

    'priorities' => ['high', 'normal', 'low'],

    // Used only when the request type is not known yet: a needed-by date this close needs a rush reason.
    'rush_days' => 2,

    'delivery_channels' => ['telegram', 'email', 'folder', 'hand'],

    'services' => [
        '001' => ['key' => 'design', 'types' => ['new', 'edit', 'print', 'production']],
        '002' => ['key' => 'photo', 'types' => ['shoot', 'export']],
        '003' => ['key' => 'video', 'types' => ['shoot', 'export']],
        // A news post on the LinkedIn page: the media team prepares the photos, PR checks the text, the LinkedIn officer posts it.
        '004' => ['key' => 'linkedin', 'types' => ['post']],
        '000' => ['key' => 'pack', 'types' => ['pack']],
    ],

    /*
    | Questions per "service.type".
    |
    | type:      chips (one), checks (many), yesno, check (tick box), number,
    |            text, textarea, date, time, select
    | required:  must be answered when visible
    | extra:     optional, shown on the last step ("files and extras")
    | full:      takes the full row
    | half:      chips that sit beside the next question instead of on their own row
    | pics:      draw a small picture for each option. true = picture named
    |            like the option; an array maps option => picture name.
    |            'sizes' draws paper outlines to scale, 'invite' draws how many
    |            cards come out of one A4 sheet.
    | show_if:   all conditions must hold. [field, op, value] with op
    |            in (one of), has (list contains), filled.
    |            ['any' => [[...], [...]]] holds when any group holds.
    */
    'fields' => (function (): array {
        $yn = ['yes', 'no'];
        $usage = fn (bool $extra) => [
            ['key' => 'usage', 'type' => 'checks', 'options' => ['social', 'report', 'website', 'print'], 'full' => true, 'extra' => $extra],
            ['key' => 'reportFor', 'type' => 'text', 'required' => true, 'full' => true, 'extra' => $extra, 'show_if' => [['usage', 'has', 'report']]],
        ];
        $consent = [
            ['key' => 'children', 'type' => 'yesno', 'required' => true, 'options' => $yn, 'full' => true],
            ['key' => 'consent', 'type' => 'check', 'required' => true, 'full' => true, 'show_if' => [['children', 'in', ['yes']]]],
        ];
        // Beside the date and place they belong with.
        $times = [
            ['key' => 'start', 'type' => 'time'],
            ['key' => 'end', 'type' => 'time'],
        ];
        $videoOut = [
            ['key' => 'duration', 'type' => 'chips', 'required' => true, 'options' => ['15s', '30s', '60s', '3m', 'long']],
            ['key' => 'orientation', 'type' => 'chips', 'required' => true, 'pics' => ['both' => 'bothOr'], 'options' => ['vertical', 'horizontal', 'both']],
            // One question for where it goes: a video is not printed, and social media is already the named platforms.
            ['key' => 'platforms', 'type' => 'checks', 'options' => ['facebook', 'instagram', 'linkedin', 'whatsapp', 'website', 'report'], 'full' => true],
            ['key' => 'reportFor', 'type' => 'text', 'required' => true, 'full' => true, 'show_if' => [['platforms', 'has', 'report']]],
            ['key' => 'lightCopy', 'type' => 'check', 'full' => true, 'show_if' => [['platforms', 'has', 'whatsapp']]],
            ['key' => 'voiceover', 'type' => 'chips', 'half' => true, 'options' => ['none', 'ar', 'en', 'both']],
            ['key' => 'subtitles', 'type' => 'chips', 'half' => true, 'options' => ['none', 'ar', 'en', 'both']],
        ];
        $invitePrint = [['inviteMedium', 'in', ['print', 'both']], ['format', 'in', ['invite']]];
        // Designs that end up on paper (or plastic), so printing can be asked for with them.
        $printable = [
            [['format', 'in', ['brochure', 'rollup', 'id', 'cert']]],
            [['format', 'in', ['poster']], ['versions', 'has', 'print']],
            [['format', 'in', ['newsletter']], ['newsMedium', 'has', 'print']],
            [['format', 'in', ['form']], ['formOutput', 'has', 'print']],
            $invitePrint,
        ];

        return [
            '001.new' => [
                ['key' => 'format', 'type' => 'chips', 'required' => true, 'pics' => ['brochure' => 'trifold'],
                    'options' => ['social', 'poster', 'brochure', 'newsletter', 'rollup', 'id', 'cert', 'invite', 'cover', 'form', 'other']],
                ['key' => 'socialKind', 'type' => 'checks', 'required' => true, 'full' => true, 'pics' => true,
                    'options' => ['post', 'story', 'carousel'], 'show_if' => [['format', 'in', ['social']]]],
                ['key' => 'slides', 'type' => 'number', 'required' => true,
                    'show_if' => [['format', 'in', ['social']], ['socialKind', 'has', 'carousel']]],
                ['key' => 'platforms', 'type' => 'checks', 'options' => ['facebook', 'instagram', 'linkedin', 'whatsapp'], 'full' => true,
                    'show_if' => [['format', 'in', ['social']]]],
                ['key' => 'versions', 'type' => 'checks', 'required' => true, 'full' => true,
                    'pics' => ['print' => 'poster', 'square' => 'post', 'story' => 'story', 'linkedin' => 'wide', 'mail' => 'mailpic'],
                    'options' => ['print', 'square', 'story', 'linkedin', 'mail'], 'show_if' => [['format', 'in', ['poster']]]],
                ['key' => 'posterSize', 'type' => 'chips', 'required' => true, 'pics' => 'sizes', 'options' => ['A4', 'A3', 'A2', 'A1', 'custom'],
                    'show_if' => [['format', 'in', ['poster']], ['versions', 'has', 'print']]],
                ['key' => 'newsMedium', 'type' => 'checks', 'required' => true, 'full' => true,
                    'pics' => ['print' => 'booklet', 'interactive' => 'phone'], 'options' => ['print', 'interactive'],
                    'show_if' => [['format', 'in', ['newsletter']]]],
                ['key' => 'pages', 'type' => 'number', 'required' => true,
                    'show_if' => ['any' => [[['format', 'in', ['newsletter']]], [['format', 'in', ['brochure']], ['brochureType', 'in', ['booklet']]]]]],
                ['key' => 'issue', 'type' => 'text', 'show_if' => [['format', 'in', ['newsletter']]]],
                ['key' => 'coverKind', 'type' => 'checks', 'required' => true, 'full' => true,
                    'pics' => ['youtube' => 'youtube', 'gform' => 'gform', 'profile' => 'profile', 'page' => 'cover'],
                    'options' => ['youtube', 'gform', 'profile', 'page'], 'show_if' => [['format', 'in', ['cover']]]],
                ['key' => 'coverCount', 'type' => 'number', 'show_if' => [['format', 'in', ['cover']]]],
                ['key' => 'formKind', 'type' => 'chips', 'required' => true,
                    'pics' => ['questionnaire' => 'formpic', 'application' => 'formpic', 'consent' => 'sheet', 'other' => 'other'],
                    'options' => ['questionnaire', 'application', 'consent', 'other'], 'show_if' => [['format', 'in', ['form']]]],
                ['key' => 'formOutput', 'type' => 'checks', 'required' => true, 'full' => true, 'options' => ['print', 'word', 'online'],
                    'show_if' => [['format', 'in', ['form']]]],
                ['key' => 'brochureType', 'type' => 'chips', 'required' => true, 'pics' => true,
                    'options' => ['flyer', 'bifold', 'trifold', 'booklet'], 'show_if' => [['format', 'in', ['brochure']]]],
                ['key' => 'brochureSize', 'type' => 'chips', 'pics' => 'sizes', 'options' => ['A5', 'A4', 'DL'],
                    'show_if' => [['format', 'in', ['brochure']]]],
                ['key' => 'rollupSize', 'type' => 'chips', 'required' => true, 'pics' => ['custom' => 'banner'],
                    'options' => ['r80', 'r85', 'r100', 'custom'], 'show_if' => [['format', 'in', ['rollup']]]],
                ['key' => 'idMaterial', 'type' => 'chips', 'required' => true, 'pics' => true,
                    'options' => ['cardboard', 'plastic'], 'show_if' => [['format', 'in', ['id']]]],
                ['key' => 'idFor', 'type' => 'textarea', 'required' => true, 'full' => true, 'show_if' => [['format', 'in', ['id']]]],
                ['key' => 'certNames', 'type' => 'chips', 'pics' => true, 'options' => ['blank', 'names'],
                    'show_if' => [['format', 'in', ['cert']]]],
                ['key' => 'inviteMedium', 'type' => 'chips', 'required' => true,
                    'pics' => ['print' => 'sheet', 'digital' => 'phone', 'both' => 'phoneSheet'],
                    'options' => ['print', 'digital', 'both'], 'show_if' => [['format', 'in', ['invite']]]],
                ['key' => 'inviteSize', 'type' => 'chips', 'required' => true, 'pics' => 'invite', 'wide' => true,
                    'options' => ['dl', 'a6', 'a5', 'folded', 'square', 'custom'], 'show_if' => $invitePrint],
                ['key' => 'envelope', 'type' => 'chips', 'required' => true, 'pics' => ['yes' => 'envelope', 'no' => 'sheet'],
                    'options' => ['yes', 'no'], 'show_if' => $invitePrint],
                ['key' => 'customSize', 'type' => 'text', 'required' => true, 'show_if' => ['any' => [
                    [['format', 'in', ['poster']], ['posterSize', 'in', ['custom']]],
                    [['format', 'in', ['rollup']], ['rollupSize', 'in', ['custom']]],
                    [['format', 'in', ['invite']], ['inviteSize', 'in', ['custom']], ['inviteMedium', 'in', ['print', 'both']]],
                    [['format', 'in', ['other']]],
                ]]],
                ['key' => 'langs', 'type' => 'checks', 'required' => true, 'options' => ['ar', 'en'], 'full' => true, 'default' => ['ar'],
                    'show_if' => [['format', 'filled', null]]],
                // A design that can be printed may also need printing: one request for both.
                // If the budget is not known, the media team sends a price quote first.
                ['key' => 'alsoPrint', 'type' => 'yesno', 'required' => true, 'options' => $yn, 'full' => true, 'show_if' => ['any' => $printable]],
                ['key' => 'printQty', 'type' => 'number', 'required' => true, 'show_if' => [['alsoPrint', 'in', ['yes']]]],
                ['key' => 'printColor', 'type' => 'chips', 'options' => ['color', 'bw'], 'default' => 'color', 'show_if' => [['alsoPrint', 'in', ['yes']]]],
                ['key' => 'budget', 'type' => 'chips', 'required' => true, 'full' => true, 'options' => ['known', 'quote'],
                    'show_if' => [['alsoPrint', 'in', ['yes']]]],
                ['key' => 'budgetAmount', 'type' => 'text', 'required' => true,
                    'show_if' => [['alsoPrint', 'in', ['yes']], ['budget', 'in', ['known']]]],
                ['key' => 'logos', 'type' => 'text', 'extra' => true],
                // Never assumed: a "yes" nobody chose sent requests with no text in them as final.
                ['key' => 'contentChecked', 'type' => 'yesno', 'options' => $yn, 'full' => true, 'extra' => true],
                ['key' => 'contentNote', 'type' => 'textarea', 'required' => true, 'full' => true, 'extra' => true,
                    'show_if' => [['contentChecked', 'in', ['no']]]],
            ],
            '001.edit' => [
                ['key' => 'editWhat', 'type' => 'checks', 'required' => true, 'options' => ['text', 'dates', 'names', 'images', 'logos', 'size'], 'full' => true],
                ['key' => 'source', 'type' => 'chips', 'options' => ['attached', 'archive', 'unknown']],
                ['key' => 'archiveRef', 'type' => 'text', 'show_if' => [['source', 'in', ['archive']]]],
            ],
            '001.print' => [
                ['key' => 'printItem', 'type' => 'chips', 'required' => true, 'pics' => ['brochure' => 'trifold'],
                    'options' => ['flyer', 'poster', 'cert', 'card', 'brochure', 'rollup', 'other']],
                ['key' => 'qty', 'type' => 'number', 'required' => true],
                ['key' => 'paperSize', 'type' => 'chips', 'required' => true, 'pics' => 'sizes', 'options' => ['A5', 'A4', 'A3', 'custom'],
                    'show_if' => [['printItem', 'filled', null], ['printItem', 'not', ['rollup']]]],
                ['key' => 'customSize', 'type' => 'text', 'required' => true,
                    'show_if' => ['any' => [[['paperSize', 'in', ['custom']]], [['printItem', 'in', ['rollup']]]]]],
                ['key' => 'color', 'type' => 'chips', 'required' => true, 'options' => ['color', 'bw'], 'default' => 'color'],
                ['key' => 'paper', 'type' => 'chips', 'options' => ['standard', 'thick', 'cardboard', 'sticker'], 'show_if' => [['printItem', 'not', ['rollup']]]],
                ['key' => 'sides', 'type' => 'chips', 'options' => ['one', 'two'], 'show_if' => [['printItem', 'not', ['rollup']]]],
                ['key' => 'where', 'type' => 'select', 'options' => ['team', 'inhouse', 'outside'], 'extra' => true],
            ],
            '001.production' => [
                ['key' => 'kind', 'type' => 'chips', 'required' => true, 'options' => ['plexi', 'laser', 'banner', 'signage', 'fabric', 'stickers', 'merch', 'other']],
                ['key' => 'qty', 'type' => 'number', 'required' => true],
                ['key' => 'size', 'type' => 'text'],
                ['key' => 'material', 'type' => 'text'],
                ['key' => 'install', 'type' => 'yesno', 'options' => $yn, 'show_if' => [['kind', 'in', ['plexi', 'banner', 'signage']]]],
                ['key' => 'quote', 'type' => 'check', 'full' => true, 'extra' => true],
            ],
            '002.shoot' => [
                ['key' => 'coverage', 'type' => 'chips', 'required' => true, 'options' => ['event', 'session', 'visit', 'portraits', 'project', 'other']],
                ['key' => 'eventDate', 'type' => 'date', 'required' => true],
                ['key' => 'place', 'type' => 'text', 'required' => true],
                ['key' => 'people', 'type' => 'number', 'required' => true, 'show_if' => [['coverage', 'in', ['portraits']]]],
                ...$times, ...$consent, ...$usage(true),
            ],
            '002.export' => [
                ['key' => 'deliverWhat', 'type' => 'chips', 'required' => true, 'options' => ['select', 'retouch', 'all']],
                ['key' => 'count', 'type' => 'number'],
                ...$usage(false),
            ],
            '003.shoot' => [
                ['key' => 'videoKind', 'type' => 'chips', 'required' => true, 'options' => ['event', 'interview', 'promo', 'story', 'other']],
                ['key' => 'eventDate', 'type' => 'date', 'required' => true],
                ['key' => 'place', 'type' => 'text', 'required' => true],
                ...$times, ...$consent, ...$videoOut,
            ],
            '003.export' => [
                ['key' => 'editKind', 'type' => 'checks', 'required' => true, 'full' => true, 'options' => ['highlights', 'full', 'clips', 'subtitles']],
                ['key' => 'clipCount', 'type' => 'number', 'required' => true, 'show_if' => [['editKind', 'has', 'clips']]],
                ...$videoOut,
            ],
            // A news post on LinkedIn. Where the photos come from decides the media team's work:
            // the team of a city took them, the person uploads their own, or it needs a design.
            '004.post' => [
                ['key' => 'eventDate', 'type' => 'date', 'required' => true],
                ['key' => 'postText', 'type' => 'textarea', 'required' => true, 'full' => true],
                ['key' => 'photoSource', 'type' => 'chips', 'required' => true, 'options' => ['team', 'mine', 'design']],
                ['key' => 'photoTeam', 'type' => 'chips', 'required' => true, 'options' => ['ALP', 'HMS', 'DMS', 'LAT'],
                    'show_if' => [['photoSource', 'in', ['team']]]],
                ['key' => 'tags', 'type' => 'text', 'full' => true, 'extra' => true],
            ],
        ];
    })(),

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
    | Which team covers which governorate (city slug). Design and video editing
    | are done by the whole team for everyone; a photo or video shoot is done by
    | the team of the place (a team member's governorate), unless the media
    | manager sends someone from another place as an exception.
    |
    | "on_site":   the request types that need someone on the spot.
    | "served_by": governorates covered by another place's team, nearest first.
    |              Not listed: the governorate's own team.
    | "agreement": governorates covered through a service agreement.
    */
    'coverage' => [
        'on_site' => ['002' => ['shoot'], '003' => ['shoot']],
        'served_by' => [
            'TAR' => ['LAT'],                 // Tartus: the Latakia team
            'HAM' => ['HMS', 'HAM'],          // Hama: mostly the Homs team
            'IDL' => ['ALP'],                 // Idlib: the Aleppo team
            'DMS' => ['DMS', 'HMS', 'LAT'],   // Damascus: its own team, sometimes Homs or Latakia
            'RID' => ['DMS', 'HMS', 'LAT'],   // Damascus Countryside: as Damascus
        ],
        'agreement' => ['RQA', 'DZR', 'HSK'], // Al-Jazira
    ],

    /*
    | Request files. They are stored with App\Support\StoredFiles (encrypted,
    | private disk) under "root"/<program>/<city>/<reference>/. A draft or
    | result may also be a link. The brief takes the hub upload types
    | (FileType::values()); the team's drafts and results also take
    | "open_files" below.
    */
    'files' => [
        'root' => 'media-requests',
        'max_per_upload' => 10,
        'max_kb' => 51200,
    ],

    // Open (design source) files the team may attach to a draft or result. Every
    // one must be an App\Enums\FileType case; they always download as attachments.
    'open_files' => ['ai', 'psd', 'psb', 'eps', 'indd', 'idml', 'cdr', 'aep', 'prproj', 'drp', 'fig', 'sketch', 'xd', 'afdesign', 'afphoto'],

    // HC_PACK index: one [path, bytes] pair per file, relative to the pack root.
    // Rebuild with: php artisan media-requests:pack-index "D:\000_HC_PACK_012025"
    'pack_index' => storage_path('app/media-requests/hc-pack.json'),

    // The file types the media manager may keep in HC_PACK (design sources, fonts, video, office files).
    // Wider than App\Enums\FileType: only pack files may be these; they download as attachments.
    'pack_extensions' => ['svg', 'png', 'jpg', 'jpeg', 'webp', 'pdf', 'ai', 'eps', 'cdr', 'psd', 'idml', 'indd', 'docx', 'doc', 'xlsx', 'pptx', 'zip', 'ttf', 'otf', 'mp4'],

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

    /*
    | The proofreader. It runs on the hub's AI gateway (config/ai.php: provider,
    | key and model), so there is no key here; without a configured provider it
    | is hidden. This is only the per-person limit of AI checks a day.
    */
    'assistant' => [
        'daily_limit' => (int) env('MEDIA_ASSISTANT_DAILY_LIMIT', 40),
    ],

];
