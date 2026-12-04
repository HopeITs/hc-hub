<?php

declare(strict_types=1);

return [
    'title' => 'Proofreader',
    'lead' => 'Paste a text or upload a Word file, check it, and see what changed.',
    'tabs' => ['check' => 'Check', 'history' => 'My checks'],
    'text' => 'Text to check',
    'text_help' => 'Up to :n characters.',
    'file' => 'Word file',
    'file_types' => 'DOCX',
    'file_help' => 'Or upload a Word file: its text is read into the box above.',
    'file_empty' => 'No text could be read from this file.',
    'file_long' => 'The file is longer than :n characters; only the first part was read.',
    'unavailable' => 'The text check is not set up yet.',
    'original' => 'Your text',
    'copy' => 'Copy',
    'copied' => 'Copied',
    'download' => 'Download as Word',
    'again' => 'Check another text',
    'no_employee' => 'This check is not kept because your account is not linked to an employee.',
    'history' => [
        'lead' => 'Your last checks, newest first. Only you can see them. Up to :n are kept.',
        'empty' => 'No checks yet',
        'empty_body' => 'Every text you check is kept here for you.',
        'pasted' => 'Pasted text',
        'open' => 'Open',
        'delete' => 'Delete',
        'delete_title' => 'Delete this check?',
        'delete_confirm' => 'It is removed from your list. This cannot be undone.',
    ],
];
