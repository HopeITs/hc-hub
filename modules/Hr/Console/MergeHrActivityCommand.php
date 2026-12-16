<?php

declare(strict_types=1);

namespace Modules\Hr\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Hr\Support\HrTables;
use Modules\Hr\Support\LegacyHrActivityChanges;
use stdClass;

final class MergeHrActivityCommand extends Command
{
    protected $signature = 'hub:merge-hr-activity {--dry-run : Report the rows without writing them}';

    protected $description = 'Copy legacy HR activity into the hub activity log';

    private const array CoreSubjects = [
        'Center' => Center::class,
        'City' => City::class,
        'Program' => Program::class,
        'User' => User::class,
    ];

    private const array PrivateFields = [
        'salary', 'currency', 'salary_per', 'pay_mode', 'session_duration', 'reason_of_termination',
        'national_number', 'civil_registry_office', 'civil_registry_number', 'actual_dob', 'dob',
        'pob_en', 'pob_ar', 'father_name_en', 'father_name_ar', 'mother_name_en', 'mother_name_ar',
        'personal_phone', 'personal_email', 'address_en', 'address_ar', 'work_phone', 'whatsapp_work',
        'telegram_work', 'reason', 'reject_reason', 'decision_basis',
    ];

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $totals = DB::transaction(fn (): array => $this->merge($dryRun), attempts: 3);

        $this->line(($dryRun ? 'Would copy: ' : 'Copied: ').$totals['copied']);
        $this->line('Skipped: '.$totals['skipped']);
        $this->line('Unmapped rows: '.$totals['unmapped']);
        $this->line('Unmapped actors: '.$totals['unmappedActors']);

        return self::SUCCESS;
    }

    /** @return array{copied: int, skipped: int, unmapped: int, unmappedActors: int} */
    private function merge(bool $dryRun): array
    {
        $totals = ['copied' => 0, 'skipped' => 0, 'unmapped' => 0, 'unmappedActors' => 0];

        // Lock the source chunks in ID order before checking their destination
        // markers so concurrent invocations cannot both copy a source row.
        DB::table('hr_activity_log')
            ->when(! $dryRun, fn ($query) => $query->lockForUpdate())
            ->chunkById(250, function (Collection $rows) use ($dryRun, &$totals): void {
                $alreadyCopied = DB::table('activities')
                    ->where('module', 'hr')
                    ->whereIn('properties->hr_activity_log_id', $rows->pluck('id'))
                    ->select('properties->hr_activity_log_id as source_id')
                    ->pluck('source_id')
                    ->flip();
                $pending = $rows->reject(fn (stdClass $row): bool => $alreadyCopied->has($row->id));
                $totals['skipped'] += $rows->count() - $pending->count();

                $actors = DB::table('users')->whereIn('id', $pending->pluck('causer_id')->filter()->unique())->pluck('id')->flip();
                $subjects = $this->subjects($pending);
                $inserts = [];

                foreach ($pending as $row) {
                    $actorId = $row->causer_id !== null && $actors->has($row->causer_id) ? (int) $row->causer_id : null;
                    $subject = $subjects[(string) $row->subject_type][(int) $row->subject_id] ?? null;
                    $missingActor = $row->causer_id !== null && $actorId === null;
                    $missingSubject = ($row->subject_type !== null || $row->subject_id !== null) && $subject === null;
                    $totals['unmapped'] += (int) ($missingActor || $missingSubject);
                    $totals['unmappedActors'] += (int) $missingActor;
                    $inserts[] = $this->activityRow($row, $actorId, $subject);
                }

                if (! $dryRun && $inserts !== []) {
                    DB::table('activities')->insert($inserts);
                }

                $totals['copied'] += count($inserts);
            });

        return $totals;
    }

    /**
     * @param  Collection<int, stdClass>  $rows
     * @return array<string, array<int, array{type: string, employee: bool, hidden: list<string>}>>
     */
    private function subjects(Collection $rows): array
    {
        $subjects = [];

        foreach ($rows->whereNotNull('subject_type')->whereNotNull('subject_id')->groupBy('subject_type') as $type => $group) {
            $model = $this->subjectModel((string) $type);

            if ($model === null) {
                continue;
            }

            $class = $model::class;
            $morph = array_search($class, Relation::morphMap(), true);
            if (! is_string($morph)) {
                continue;
            }

            foreach (DB::table($model->getTable())->whereIn('id', $group->pluck('subject_id')->unique())->pluck('id') as $id) {
                $subjects[$type][(int) $id] = [
                    'type' => $morph,
                    'employee' => $model instanceof Employee,
                    'hidden' => array_values($model->getHidden()),
                ];
            }
        }

        return $subjects;
    }

    private function subjectModel(string $type): ?Model
    {
        if (preg_match('/^App\\\\Models\\\\([A-Za-z][A-Za-z0-9]*)$/D', $type, $matches) !== 1) {
            return null;
        }

        $basename = $matches[1];
        $class = self::CoreSubjects[$basename] ?? 'Modules\Hr\Models\\'.$basename;

        if (! is_subclass_of($class, Model::class)) {
            return null;
        }

        $model = new $class;

        return isset(self::CoreSubjects[$basename]) || in_array($model->getTable(), HrTables::OWNED, true) ? $model : null;
    }

    /**
     * The old log keeps its raw payload. The hub copy excludes private values,
     * including payroll and personal contact fields, from the wider log format.
     *
     * @param  array{type: string, employee: bool, hidden: list<string>}|null  $subject
     * @return array<string, int|string|null>
     */
    private function activityRow(stdClass $row, ?int $actorId, ?array $subject): array
    {
        $legacy = LegacyHrActivityChanges::decode($row->properties);
        $changes = array_diff_key(LegacyHrActivityChanges::pairs($legacy), array_flip([...self::PrivateFields, ...($subject['hidden'] ?? [])]));
        $changes = array_filter($changes, fn (string|int $field): bool => preg_match('/password|token|secret/i', (string) $field) !== 1, ARRAY_FILTER_USE_KEY);

        $properties = [
            'hr_activity_log_id' => (int) $row->id,
            'label' => $row->description,
            'legacy_log_name' => $row->log_name,
            'notify' => false,
        ];

        if ($actorId === null && $row->causer_id !== null) {
            $properties['legacy_causer_id'] = (int) $row->causer_id;
            $name = $legacy['causer_name'] ?? $legacy['actor_name'] ?? null;
            $properties['legacy_actor_name'] = is_string($name) && trim($name) !== '' ? $name : '#'.$row->causer_id;
        }

        if ($subject === null) {
            $properties['legacy_subject_type'] = $row->subject_type;
            $properties['legacy_subject_id'] = $row->subject_id === null ? null : (int) $row->subject_id;
        }

        return [
            'actor_id' => $actorId,
            // Both subject columns are non-nullable; ID 0 never points to an auto-incremented activity.
            'subject_type' => $subject['type'] ?? 'legacy_hr_activity',
            'subject_id' => $subject !== null ? (int) $row->subject_id : 0,
            'employee_id' => ($subject['employee'] ?? false) ? (int) $row->subject_id : null,
            'program_id' => null,
            'module' => 'hr',
            'event' => mb_substr($row->event ?: 'legacy_import', 0, 100),
            'changes' => json_encode((object) $changes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'properties' => json_encode($properties, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'created_at' => $row->created_at,
            'updated_at' => $row->updated_at,
        ];
    }
}
