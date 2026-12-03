<?php

declare(strict_types=1);

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\MediaRequests\Enums\MediaRequestStatus;
use Modules\MediaRequests\Models\MediaRequest;

/**
 * @extends Factory<MediaRequest>
 */
class MediaRequestFactory extends Factory
{
    /**
     * Only the NOT NULL columns without a database default (see
     * .ai/rules/seeders.md). The status starts at the first approval.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'reference' => 'MR-001-'.now()->format('y').'-'.fake()->unique()->numerify('#####'),
            'requester_id' => EmployeeFactory::new(),
            'service' => '001',
            'type' => 'new',
            'item_code' => 'Poster',
            'title' => fake()->sentence(3),
            'status' => MediaRequestStatus::ProgramApproval,
        ];
    }

    /**
     * Waiting for a manager's decision.
     */
    public function awaitingApproval(): static
    {
        return $this->state([
            'status' => MediaRequestStatus::MediaApproval,
            'status_changed_at' => now(),
            'program_approved_at' => now(),
        ]);
    }

    /**
     * Taken by a team member and being worked on.
     */
    public function inProgress(): static
    {
        return $this->state([
            'status' => MediaRequestStatus::InProgress,
            'status_changed_at' => now(),
            'media_approved_at' => now(),
            'assignee_id' => EmployeeFactory::new(),
        ]);
    }

    /**
     * Paused until the requester answers.
     */
    public function needsInfo(): static
    {
        return $this->state([
            'status' => MediaRequestStatus::NeedsInfo,
            'return_to' => MediaRequestStatus::MediaApproval,
            'status_changed_at' => now(),
        ]);
    }

    /**
     * Finished and handed over.
     */
    public function delivered(): static
    {
        return $this->state([
            'status' => MediaRequestStatus::Delivered,
            'status_changed_at' => now(),
            'delivered_at' => now(),
            'media_approved_at' => now(),
            'assignee_id' => EmployeeFactory::new(),
        ]);
    }

    /**
     * Stopped without delivery.
     */
    public function rejected(): static
    {
        return $this->state([
            'status' => MediaRequestStatus::Rejected,
            'status_changed_at' => now(),
        ]);
    }
}
