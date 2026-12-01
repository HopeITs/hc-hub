<?php

declare(strict_types=1);

namespace Modules\Hr\Console\Journeys;

use Illuminate\Console\Command;
use Modules\Hr\Support\Journeys\NewColleagueWelcome;

/** Welcomes, on their first day, the new employees whose contract was saved before it started. */
class SendNewColleagueWelcomes extends Command
{
    protected $signature = 'hr:send-new-colleague-welcomes';

    protected $description = 'Tell colleagues about new employees whose first contract starts today';

    public function handle(NewColleagueWelcome $welcomes): int
    {
        $this->info('Welcomed '.$welcomes->sendDue().' new employee(s).');

        return self::SUCCESS;
    }
}
