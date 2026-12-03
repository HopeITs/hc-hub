<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Recruitment;

use Closure;
use Modules\Hr\Enums\ContractType as ContractTypeEnum;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\OnboardingJourney;
use Modules\Hr\Support\Journeys\OnboardingDeliveries;
use Modules\Hr\Support\Journeys\OnboardingJourneys;

/**
 * Starts a hire's onboarding journey: the old OnboardingJourneys::startForContract(),
 * the one step of it that hiring needs. Bound as 'hr.recruitment.onboarding'
 * (HiringHandoff) until the journeys area has its own service; the rest of the
 * journey (orientation, card hand-over) belongs to that area.
 *
 * Only a first real contract starts a journey, and only once per employee.
 * The electronics asked for are HR's choice at the hire when there is one
 * (item ids), otherwise the contract position's list; null asks for every item. A new journey puts each item on its deliverer's
 * list straight away.
 */
final class OnboardingStarter
{
    /** The old OnboardingJourneys::ORIENTATION_DAYS (DEC-09). */
    public const ORIENTATION_DAYS = 14;

    /**
     * HR's electronics choice while the hire saves its contract: the contract
     * observer (JourneyHooks) starts the journey on that save, before the
     * hand-off runs, so it reads the choice from here.
     *
     * @var array{electronics: array<int, int|string>|null}|null
     */
    private static ?array $held = null;

    public function __construct(private readonly ActivityLogger $activity) {}

    /**
     * Run $callback (the hire's contract save) with HR's electronics choice
     * held for any journey it starts.
     *
     * @template T
     *
     * @param  array<int, int|string>|null  $electronics
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function holdingElectronics(?array $electronics, Closure $callback): mixed
    {
        $previous = self::$held;
        self::$held = ['electronics' => $electronics];

        try {
            return $callback();
        } finally {
            self::$held = $previous;
        }
    }

    /**
     * @param  array<int, int|string>|null  $electronics
     */
    public function __invoke(Employee $employee, Contract $contract, ?array $electronics = null): ?OnboardingJourney
    {
        $electronics ??= self::$held['electronics'] ?? null;

        if ((int) $contract->type === ContractTypeEnum::Draft->value) {
            return null;
        }

        if ($employee->realContracts()->whereKeyNot($contract->getKey())->exists()) {
            return null;
        }

        $existing = OnboardingJourney::query()->where('employee_id', $employee->getKey())->first();

        if ($existing !== null) {
            return $existing;
        }

        $start = $contract->start_date ?? now(config('app.timezone'));

        $journey = new OnboardingJourney;
        $journey->forceFill([
            'employee_id' => $employee->getKey(),
            'contract_id' => $contract->getKey(),
            'started_at' => now(),
            'orientation_due_on' => $start->copy()->addDays(self::ORIENTATION_DAYS)->toDateString(),
            'electronics_item_ids' => app(OnboardingDeliveries::class)->electronicsSelection($electronics ?? $contract->position?->onboarding_electronics),
        ])->save();

        $this->activity->log('onboarding_started', $journey, properties: [
            'employee_id' => $employee->getKey(),
            'contract_id' => $contract->getKey(),
        ], logName: 'onboarding');

        app(OnboardingJourneys::class)->assignElectronics($employee->unsetRelation('onboardingJourney'));

        return $journey;
    }
}
