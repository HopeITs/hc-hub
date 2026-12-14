<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The file formats the hub stores.
 *
 * Shared by `media.type`, `report_files.type` and `task_attachments.type`,
 * all VARCHAR(50). The value is the file's extension, not a display category:
 * the stored `path` is built from it, so a row's type and the extension on
 * disk always agree.
 *
 * Three kinds of member. The five hub types are what every upload form
 * accepts (values() is that list). The design sources (.ai, .psd, ...) are
 * stored only for media request drafts and results, which add them on purpose
 * (media-requests.open_files); they are never shown in the browser. The HR
 * kinds (.webp, .doc, .txt, ...) are what HR's own forms take besides the hub
 * types; they reach `media` only as HR's encrypted files (HrFiles), never
 * through a hub upload form.
 *
 * Values are lower case and casing is part of the value — 'PDF' is not 'pdf'.
 */
enum FileType: string
{
    case Pdf = 'pdf';
    case Docx = 'docx';
    case Xlsx = 'xlsx';
    case Jpg = 'jpg';
    case Png = 'png';

    case Ai = 'ai';
    case Psd = 'psd';
    case Psb = 'psb';
    case Eps = 'eps';
    case Indd = 'indd';
    case Idml = 'idml';
    case Cdr = 'cdr';
    case Aep = 'aep';
    case Prproj = 'prproj';
    case Drp = 'drp';
    case Fig = 'fig';
    case Sketch = 'sketch';
    case Xd = 'xd';
    case Afdesign = 'afdesign';
    case Afphoto = 'afphoto';
    case Webp = 'webp';
    case Gif = 'gif';
    case Doc = 'doc';
    case Pptx = 'pptx';
    case Txt = 'txt';
    case Eml = 'eml';
    case Msg = 'msg';

    /**
     * The hub upload types: what every upload form accepts. Design sources
     * are not among them.
     *
     * @return list<self>
     */
    public static function uploadTypes(): array
    {
        return [self::Pdf, self::Docx, self::Xlsx, self::Jpg, self::Png];
    }

    /**
     * The hub upload type values, for validation rules and console prompts.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::uploadTypes(), 'value');
    }

    /**
     * Whether this is a design source file rather than a hub upload type.
     */
    public function isDesignSource(): bool
    {
        return ! in_array($this, [...self::uploadTypes(), ...self::hrTypes()], true);
    }

    /**
     * The formats HR's own forms take besides the hub upload types, kept in
     * `media` only as HR's encrypted files.
     *
     * @return list<self>
     */
    public static function hrTypes(): array
    {
        return [self::Webp, self::Gif, self::Doc, self::Pptx, self::Txt, self::Eml, self::Msg];
    }

    /**
     * The Content-Type a stored file is served with.
     *
     * Taken from the validated type, never from the stored bytes or the
     * client's declared MIME, so a download or preview cannot be coaxed into
     * another type. A design source is opaque bytes: always a download.
     */
    public function mimeType(): string
    {
        return match ($this) {
            self::Pdf => 'application/pdf',
            self::Docx => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            self::Xlsx => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            self::Jpg => 'image/jpeg',
            self::Png => 'image/png',
            self::Webp => 'image/webp',
            self::Gif => 'image/gif',
            self::Doc => 'application/msword',
            self::Pptx => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            self::Txt => 'text/plain',
            self::Eml => 'message/rfc822',
            self::Msg => 'application/vnd.ms-outlook',
            self::Ai, self::Psd, self::Psb, self::Eps, self::Indd, self::Idml, self::Cdr, self::Aep,
            self::Prproj, self::Drp, self::Fig, self::Sketch, self::Xd, self::Afdesign, self::Afphoto => 'application/octet-stream',
        };
    }
}
