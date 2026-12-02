<?php

declare(strict_types=1);

namespace Modules\Hr\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * One numbered part of the minutes (أولاً، ثانياً…): a title and what the
 * secretary wrote under it.
 *
 * @property int $id
 * @property int $board_meeting_id
 * @property string $title
 * @property string|null $body
 * @property int $sort
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['board_meeting_id', 'title', 'body', 'sort'])]
class BoardMeetingSection extends Model {}
