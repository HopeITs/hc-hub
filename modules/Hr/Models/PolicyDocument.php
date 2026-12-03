<?php

declare(strict_types=1);

namespace Modules\Hr\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One policy: a file in the policy library folder (PolicyFolder) and the text
 * read from it, as Markdown, which the policy page shows and the search looks
 * through. media_id is the hr_media row of the file; a policy from before the
 * folder has none.
 *
 * source_modified_at is the version: it moves when a replaced file's new text
 * is in, and an agreement older than it asks the employee to agree again.
 *
 * @property int $id
 * @property int|null $media_id
 * @property string $title
 * @property string|null $mime_type
 * @property string|null $content
 * @property string $read_status
 * @property string|null $read_error
 * @property CarbonImmutable|null $source_modified_at
 * @property bool $required_for_onboarding
 * @property string $onboarding_kind
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['media_id', 'title', 'mime_type', 'content', 'read_status', 'read_error', 'source_modified_at', 'required_for_onboarding', 'onboarding_kind'])]
class PolicyDocument extends Model
{
    /** Read and agreed. */
    public const KIND_POLICY = 'policy';

    /** Made by another team (the Media guideline) and only reviewed. */
    public const KIND_REVIEW = 'review';

    /** @var list<string> */
    public const KINDS = [self::KIND_POLICY, self::KIND_REVIEW];

    public const READING = 'reading';

    public const READY = 'ready';

    public const FAILED = 'failed';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'media_id' => 'integer',
            'source_modified_at' => 'datetime',
            'required_for_onboarding' => 'boolean',
        ];
    }

    /**
     * Documents with text to read.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeReadable(Builder $query): Builder
    {
        return $query->whereNotNull('content')->where('content', '!=', '');
    }

    /**
     * Whether there is text to read: only then can a policy be required for
     * onboarding or agreed to. A replaced file still being read keeps its
     * earlier text.
     */
    public function hasText(): bool
    {
        return trim((string) $this->content) !== '';
    }

    /** rtl when most of the letters are Arabic, whatever the interface language. */
    public function direction(): string
    {
        $text = mb_substr((string) $this->content, 0, 4000);

        return preg_match_all('/\p{Arabic}/u', $text) >= preg_match_all('/[A-Za-z]/', $text) ? 'rtl' : 'ltr';
    }

    public function isPdf(): bool
    {
        return $this->mime_type === 'application/pdf';
    }
}
