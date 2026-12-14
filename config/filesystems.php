<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            // No signed storage/{path} GET or PUT routes: every private file is
            // streamed by its own controller, which checks the record's policy.
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],

        // Chat attachments: encrypted at rest (Modules\Hr\Support\Chat\ChatFileVault)
        // and only ever streamed back to members of the conversation.
        'chat-files' => [
            'driver' => 'local',
            'root' => storage_path('app/private/chat-files'),
            'serve' => false,
            'throw' => true,
            'report' => true,
        ],

        // There is deliberately no usable 'public' disk. Every upload is a
        // record's document (agreements, reports, evidence), so none may ever
        // sit at a URL that skips the record's policy. Anything genuinely
        // public (logos, icons) is a static asset committed under public/.
        // The key must stay: Laravel merges its own default disks into this
        // list, so leaving it out would bring the framework's public disk
        // back. With no driver, Storage::disk('public') throws.
        'public' => [
            'driver' => null,
        ],

        // The files of the hr_media rows (employee photos, attachments, news
        // covers), laid out as <public|private>/<id>/<file>, until they move
        // into the hub's encrypted media. It lives inside the hub, not in the
        // old HR app's folder: `php artisan hub:copy-hr-files` copies the old
        // files here (and never deletes them). Nothing here is served
        // directly: EmployeeAvatarController streams a photo to signed-in
        // users only.
        'hr' => [
            'driver' => 'local',
            'root' => env('HR_STORAGE_PATH') ?: storage_path('app/hr'),
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            // Objects are written private. Serve them through the record's
            // controller or a short-lived temporaryUrl(), never a public ACL.
            'visibility' => 'private',
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    | None: linking a storage folder into public/ would publish every file
    | in it to anyone with the URL.
    |
    */

    'links' => [],

    /*
    |--------------------------------------------------------------------------
    | HR Files
    |--------------------------------------------------------------------------
    |
    | HR's files (the hr_media rows) are kept encrypted in the hub's file store
    | (decision D8). False is the way back: new uploads go to the `hr` disk in
    | the clear again and every read tries the original before the copy.
    |
    */

    'hr_files_encrypted' => (bool) env('HR_FILES_ENCRYPTED', true),

];
