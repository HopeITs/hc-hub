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

];
