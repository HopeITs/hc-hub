<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Laravel's password reset email, queued. Sent synchronously, a known email
 * would answer POST /forgot-password slower than an unknown one (which sends
 * nothing), telling anyone who asks which addresses have an account. The
 * language follows the user's preferred locale (HasLocalePreference), as for
 * NewDeviceSignIn.
 */
final class QueuedResetPassword extends ResetPassword implements ShouldQueue
{
    use Queueable;
}
