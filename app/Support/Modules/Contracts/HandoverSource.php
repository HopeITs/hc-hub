<?php

declare(strict_types=1);

namespace App\Support\Modules\Contracts;

/**
 * Open work a module still holds in an employee's name, so a departure can
 * ask for it to be handed over without HR naming that module (D10).
 * Registered with ModuleRegistry::addHandoverSources().
 */
interface HandoverSource
{
    /**
     * The person's open work in this module, one entry per record, with the
     * page where somebody else can be put on it.
     *
     * @return list<array{kind: string, label: string, url: string}>
     */
    public function openWorkFor(int $employeeId): array;
}
