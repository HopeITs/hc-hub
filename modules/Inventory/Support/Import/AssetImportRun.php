<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import;

use Modules\Core\Models\User;
use Modules\Inventory\Support\Import\Profiles\TabProfile;

/**
 * What one import run writes with: the tab's profile and name, the account
 * it acts as, the account that approves its disposals (none without
 * --approver), and every tab name a note line may be tagged with.
 */
final readonly class AssetImportRun
{
    /**
     * @param  list<string>  $tabs
     */
    public function __construct(
        public TabProfile $profile,
        public string $source,
        public User $actor,
        public ?User $approver,
        public array $tabs,
    ) {}
}
