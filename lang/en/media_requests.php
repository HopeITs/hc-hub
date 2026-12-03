<?php

declare(strict_types=1);

return [
    'title' => 'Media requests',
    'nav' => 'Media requests',
    'empty' => [
        'heading' => 'No media requests yet',
        'body' => 'Requests to the media team for design, photo, video and posts will appear here.',
    ],
    'status' => [
        'pm_approval' => 'Waiting for program manager',
        'mm_approval' => 'Waiting for media manager',
        'to_claim' => 'Waiting for a team member',
        'assigned' => 'Assigned, not started',
        'in_progress' => 'In progress',
        'int_review' => 'Media manager check',
        'req_review' => 'Requester review',
        'production' => 'In production',
        'delivery' => 'Ready for delivery',
        'text_review' => 'Waiting for the text check',
        'publishing' => 'Ready to post',
        'needs_info' => 'Needs more information',
        'on_hold' => 'On hold',
        'delivered' => 'Delivered and archived',
        'rejected' => 'Rejected',
        'cancelled' => 'Cancelled',
    ],
    'status_production_print' => 'In print',
    'errors' => [
        'illegal_transition' => 'This step (:step) is not possible while the request is :status.',
        'note_required' => 'Please write a note.',
    ],
];
