<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Notifications\Recipients;

use App\Notifications\Recipients\ModuleRecipients;

/**
 * The recipient map of the `media-requests` notification module.
 *
 * The workflow names the people itself (MediaRequestAudience: the requester,
 * the program approver, the media manager, the assignee, the team) and hands
 * them to RecipientFilter, so no activity fans out here. Registering the
 * module (an open one, like HR's) is what puts it on the notification
 * settings page, where a user mutes it or routes it to a channel.
 */
final class MediaRequestRecipients extends ModuleRecipients {}
