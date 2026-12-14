<?php

declare(strict_types=1);

namespace Modules\Hr\Support\News\Notifications;

use Modules\Hr\Support\Recruitment\Notifications\NamesItsRecipient;

/**
 * HR's decision on a manager's item, to its author (hc-hr's
 * NewsApprovalDecided). It names its one recipient, so a mute never hides it.
 */
class NewsDecisionNotice extends NewsNotice implements NamesItsRecipient {}
