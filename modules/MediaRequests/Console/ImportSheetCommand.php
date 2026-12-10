<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Console;

use App\Models\Activity;
use App\Support\EmployeeLookup;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\MediaRequests\Enums\MediaRequestStatus as S;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\MediaNaming;
use Modules\MediaRequests\Support\MediaRequestReference;
use Modules\MediaRequests\Support\MediaTeam;
use Throwable;

/**
 * Brings the old Google sheet ("MEDIA Request (Responses)", exported as CSV)
 * in as media request history: when, who asked, for which program and place,
 * what, who did it and how it ended. Ported from the old app's
 * media:import-sheet, with one difference: people, programs and cities are
 * only matched to existing hub records, never created.
 *
 *   php artisan media-requests:import-sheet "MEDIA Request (Responses).csv" --dry-run
 *   php artisan media-requests:import-sheet "MEDIA Request (Responses).csv"
 *
 * Names written in several ways are joined with a map kept on the server only
 * (staff names, never in git): storage/app/private/sheet-map.json, or --map.
 * {"drop": ["0"], "people": {"angela samin": "Angela Samin|أنجيلا سامين"},
 *  "officers": {"hikmat": "Hekmat Jouby@ALP"}, "programs": {"006 sz": "SZ"}}
 *
 *   Done, or approved with no status    delivered (the needed-by day stands in for the delivery date)
 *   Rejected / cancelled                rejected / cancelled
 *   Still open, asked in the last 45    open, at the matching stage
 *   days (--open-days)
 *   Still open and older                left out
 *   Publishing (Upload, Publish)        left out, written to storage/app/private/sheet-publishing.csv
 *   Requester not found in HR           left out and listed
 *
 * Rows are keyed by their position in the sheet (imported_from =
 * "sheet:<row>"); running it again skips rows already brought in. Nothing is
 * notified and nothing is written to the activity log.
 */
final class ImportSheetCommand extends Command
{
    protected $signature = 'media-requests:import-sheet
        {file : The sheet, as CSV}
        {--map= : Name map (default storage/app/private/sheet-map.json)}
        {--open-days=45 : Open requests newer than this are brought in as open}
        {--dry-run : Only show what would happen}';

    protected $description = 'Bring the old Google sheet of media requests into the hub';

    /** Sheet column, by its position (the headers have stray spaces). */
    private const array COLUMNS = ['time' => 0, 'name' => 1, 'section' => 4, 'city' => 5, 'for' => 6, 'title' => 7, 'type' => 8,
        'deadline' => 11, 'priority' => 12, 'pmApprv' => 13, 'ctApprv' => 14, 'notes' => 15, 'officer' => 19, 'status' => 20, 'done' => 24];

    private const int CHUNK = 200;

    /**
     * @var array{drop?: list<string>, people?: array<string, string>, officers?: array<string, string>, programs?: array<string, string>}
     */
    private array $map = [];

    /**
     * Employees by every normalized way they can be written: English and
     * Arabic full name, username, account email.
     *
     * @var array<string, list<int>>
     */
    private array $employeesByKey = [];

    /** @var array<int, array{name: string, city_id: int|null, active: bool}> */
    private array $employees = [];

    /** @var array<string, int> City id by slug (upper case). */
    private array $cities = [];

    /** @var array<string, int> Program id by slug (lower case). */
    private array $programs = [];

    /** @var array<string, array<string, int>> */
    private array $unmatched = ['requesters' => [], 'officers' => [], 'programs' => [], 'cities' => []];

    public function handle(MediaNaming $naming, MediaTeam $team, EmployeeLookup $lookup): int
    {
        $file = (string) $this->argument('file');

        if (! is_file($file) || ! is_readable($file) || ($handle = fopen($file, 'r')) === false) {
            $this->components->error("Cannot read {$file}");

            return self::FAILURE;
        }

        if (! $this->loadMap()) {
            fclose($handle);

            return self::FAILURE;
        }

        $headers = fgetcsv($handle, escape: '\\') ?: [];
        $needed = max(self::COLUMNS) + 1;

        if (count($headers) < $needed) {
            fclose($handle);
            $this->components->error('The sheet has '.count($headers)." columns; the import needs at least {$needed} (Timestamp in A … Done in Y).");

            return self::FAILURE;
        }

        $this->loadLookups($lookup);

        $since = now()->subDays((int) $this->option('open-days'))->startOfDay();
        $already = array_flip(MediaRequest::withTrashed()->where('imported_from', 'like', 'sheet:%')->pluck('imported_from')->all());
        $count = ['delivered' => 0, 'rejected' => 0, 'cancelled' => 0, 'open' => 0];
        $skipped = ['Unreadable date or no name' => 0, 'Already imported' => 0, 'Publishing: kept aside' => 0,
            'Open, older than '.(int) $this->option('open-days').' days' => 0, 'Requester not found in HR' => 0];
        $read = 0;
        $plans = [];
        $publishing = [];

        for ($n = 2; ($line = fgetcsv($handle, escape: '\\')) !== false; $n++) {
            $line = array_map(fn (mixed $cell): string => $this->utf8((string) $cell), $line);
            $v = fn (string $key): string => trim($line[self::COLUMNS[$key]] ?? '');

            if ($v('time') === '') {
                continue;
            }

            $read++;
            $at = $this->date($v('time'));
            $who = $this->person($v('name'), $v('city'));

            if ($who === null || $at === null) {
                $skipped['Unreadable date or no name']++;

                continue;
            }

            if (isset($already['sheet:'.$n])) {
                $skipped['Already imported']++;

                continue;
            }

            [$service, $type] = $this->kind($v('section'), $v('type'));

            if ($service === null) {
                $skipped['Publishing: kept aside']++;
                $publishing[] = $line;

                continue;
            }

            $status = $this->status($v('status'), $v('ctApprv'), $v('done'), $v('officer'));

            if ($status->isOpen() && $at->lt($since)) {
                $skipped['Open, older than '.(int) $this->option('open-days').' days']++;

                continue;
            }

            $requesterId = $this->employeeId($who['en'], $this->citySlug($v('city')))
                ?? ($who['ar'] !== $who['en'] ? $this->employeeId($who['ar'], $this->citySlug($v('city'))) : null)
                ?? ($who['raw'] !== $who['en'] ? $this->employeeId($who['raw'], $this->citySlug($v('city'))) : null);

            if ($requesterId === null) {
                $skipped['Requester not found in HR']++;
                $this->miss('requesters', $who['en']);

                continue;
            }

            $count[match ($status) {
                S::Delivered => 'delivered', S::Rejected => 'rejected', S::Cancelled => 'cancelled', default => 'open'
            }]++;

            $plans[$n] = [
                'at' => $at,
                'requester' => $requesterId,
                'service' => $service,
                'type' => $type,
                'status' => $status,
                'program' => $this->program($v('for')),
                'city' => $this->cityId($v('city')),
                'officers' => $this->officers($v('officer')),
                'title' => $v('title'),
                'sheetType' => $v('type'),
                'deadline' => $v('deadline'),
                'priority' => $v('priority'),
                'notes' => $v('notes'),
                'ctApprv' => $v('ctApprv'),
            ];
        }

        fclose($handle);

        $this->report($read, $count, $skipped, $plans);

        if ($this->option('dry-run')) {
            $this->components->info('Dry run: nothing was saved.');

            return self::SUCCESS;
        }

        $mediaManagerId = $team->managers()->first()?->employee_id;
        uasort($plans, fn (array $a, array $b): int => $a['at']->timestamp <=> $b['at']->timestamp);

        Activity::withoutRecording(function () use ($plans, $naming, $mediaManagerId): void {
            foreach (array_chunk($plans, self::CHUNK, preserve_keys: true) as $chunk) {
                DB::transaction(function () use ($chunk, $naming, $mediaManagerId): void {
                    foreach ($chunk as $n => $plan) {
                        $this->save($n, $plan, $naming, $mediaManagerId);
                    }
                });
            }
        });

        if ($publishing !== []) {
            $this->writePublishing($publishing);
        }

        $this->components->info(count($plans).' requests brought in.'.($publishing !== [] ? ' Publishing rows kept in storage/app/private/sheet-publishing.csv.' : ''));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function save(int $n, array $plan, MediaNaming $naming, ?int $mediaManagerId): void
    {
        /** @var Carbon $at */
        $at = $plan['at'];
        /** @var S $status */
        $status = $plan['status'];
        /** @var list<int> $officers */
        $officers = $plan['officers'];
        $due = $this->date($plan['deadline']) ?? $at->copy();
        $closed = in_array($status, S::closed(), true);
        $waitingApproval = in_array($status, [S::MediaApproval, S::ProgramApproval], true);
        $note = array_filter([
            'Imported from the Google sheet (row '.$n.').',
            count($officers) > 1 ? 'Team: '.collect($officers)->map(fn (int $id): string => $this->employees[$id]['name'])->implode(', ').'.' : null,
            $plan['sheetType'] !== '' && ! in_array($plan['sheetType'], ['New', 'Edit', 'Export', 'Print'], true) ? 'Type in the sheet: '.$plan['sheetType'] : null,
            $plan['notes'] !== '' ? 'Manager notes: '.$plan['notes'] : null,
            in_array($plan['ctApprv'], ['Missing Details', 'On Hold', 'Need Edit'], true) ? 'Sheet status: '.$plan['ctApprv'] : null,
        ]);

        $request = new MediaRequest([
            'reference' => MediaRequestReference::next($plan['service'], $at),
            'requester_id' => $plan['requester'],
            'program_id' => $plan['program'],
            'city_id' => $plan['city'],
            'service' => $plan['service'],
            'type' => $plan['type'],
            'item_code' => $naming->itemCode($plan['service'], $plan['type']),
            'title' => Str::limit($plan['title'] !== '' ? $plan['title'] : 'Request', 117),
            'description' => implode("\n", $note),
            'answers' => $plan['sheetType'] === 'New, Print' ? ['alsoPrint' => 'yes'] : [],
            'needed_by' => $due->toDateString(),
            'status' => $status,
            'status_changed_at' => $this->stored($closed ? $due : $at),
            'needs_program_approval' => $status === S::ProgramApproval,
            'media_approver_id' => $waitingApproval ? null : $mediaManagerId,
            'media_approved_at' => $waitingApproval ? null : $this->stored($at),
            'assignee_id' => in_array($status, [S::ToClaim, S::MediaApproval, S::ProgramApproval], true) ? null : ($officers[0] ?? null),
            'priority' => match ($plan['priority']) {
                '5', '4' => 'high', '1', '2' => 'low', default => 'normal'
            },
            'delivered_at' => $status === S::Delivered ? $this->stored($due) : null,
            'imported_from' => 'sheet:'.$n,
        ]);
        $request->created_at = $this->stored($at);
        $request->updated_at = $this->stored($at);
        $request->save();
    }

    /**
     * @param  array<string, int>  $count
     * @param  array<string, int>  $skipped
     * @param  array<int, array<string, mixed>>  $plans
     */
    private function report(int $read, array $count, array $skipped, array $plans): void
    {
        $this->components->twoColumnDetail('Rows read', (string) $read);
        $this->components->twoColumnDetail($this->option('dry-run') ? 'Would import' : 'To import', (string) count($plans));
        $this->table(['Delivered', 'Rejected', 'Cancelled', 'Open (recent)'], [array_values($count)]);
        $this->table(['Skipped because', 'Rows'], collect($skipped)->map(fn (int $rows, string $reason): array => [$reason, $rows])->values()->all());

        $titles = ['requesters' => 'Requesters not found (rows skipped)', 'officers' => 'Media officers not found (left unassigned)',
            'programs' => 'Programs not found (left empty)', 'cities' => 'Cities not found (left empty)'];

        foreach ($titles as $kind => $title) {
            if ($this->unmatched[$kind] === []) {
                continue;
            }

            arsort($this->unmatched[$kind]);
            $this->components->warn($title.': '.count($this->unmatched[$kind]));
            $this->table(['Value in the sheet', 'Rows'], collect($this->unmatched[$kind])->take(25)
                ->map(fn (int $rows, string|int $value): array => [(string) $value, $rows])->values()->all());
        }
    }

    private function loadMap(): bool
    {
        $given = $this->option('map');
        $mapFile = (string) ($given ?: storage_path('app/private/sheet-map.json'));

        if (! is_readable($mapFile)) {
            if ($given) {
                $this->components->error("Cannot read the name map {$mapFile}");

                return false;
            }

            $this->components->warn('No name map: names are matched to HR as written.');

            return true;
        }

        $map = json_decode($this->utf8((string) file_get_contents($mapFile)), true);

        if (! is_array($map)) {
            $this->components->error("The name map {$mapFile} is not valid JSON.");

            return false;
        }

        $lower = fn (mixed $list): array => collect(is_array($list) ? $list : [])
            ->mapWithKeys(fn (mixed $to, mixed $from): array => [$this->key((string) $from) => (string) $to])->all();

        $this->map = [
            'drop' => array_values(array_map(fn (mixed $name): string => $this->key((string) $name), (array) ($map['drop'] ?? []))),
            'people' => $lower($map['people'] ?? []),
            'officers' => $lower($map['officers'] ?? []),
            'programs' => $lower($map['programs'] ?? []),
        ];

        return true;
    }

    /**
     * Every employee, city and program once, so a few thousand rows cost a
     * handful of queries. Employees are read through the 'employee' morph
     * key (HR's model) so this module does not import HR.
     */
    private function loadLookups(EmployeeLookup $lookup): void
    {
        $this->cities = City::query()->whereNotNull('slug')->get(['id', 'slug'])
            ->mapWithKeys(fn (City $city): array => [strtoupper(trim((string) $city->slug)) => (int) $city->id])->all();
        $this->programs = Program::query()->whereNotNull('slug')->get(['id', 'slug'])
            ->mapWithKeys(fn (Program $program): array => [mb_strtolower(trim((string) $program->slug)) => (int) $program->id])->all();
        $active = array_flip($lookup->activeIds());

        /** @var class-string<Model> $employee */
        $employee = Relation::getMorphedModel('employee');

        $employee::query()
            ->select(['id', 'city_id', 'first_name_en', 'last_name_en', 'first_name_ar', 'last_name_ar', 'username'])
            ->lazyById(500)
            ->each(function (Model $row) use ($active): void {
                $id = (int) $row->getKey();
                $en = trim($row->getAttribute('first_name_en').' '.$row->getAttribute('last_name_en'));
                $ar = trim($row->getAttribute('first_name_ar').' '.$row->getAttribute('last_name_ar'));
                $cityId = $row->getAttribute('city_id');
                $this->employees[$id] = ['name' => $en !== '' ? $en : $ar, 'city_id' => $cityId === null ? null : (int) $cityId, 'active' => isset($active[$id])];

                foreach ([$en, $ar, (string) $row->getAttribute('username')] as $name) {
                    $this->index($name, $id);
                }
            });

        User::query()->whereNotNull('employee_id')->select(['email', 'employee_id'])->each(function (User $user): void {
            if (isset($this->employees[(int) $user->employee_id])) {
                $this->index((string) $user->email, (int) $user->employee_id);
            }
        });
    }

    private function index(string $name, int $id): void
    {
        $key = $this->key($name);

        if ($key !== '' && ! in_array($id, $this->employeesByKey[$key] ?? [], true)) {
            $this->employeesByKey[$key][] = $id;
        }
    }

    /**
     * The employee written so: active ones first, then one in the given city.
     */
    private function employeeId(string $name, ?string $citySlug): ?int
    {
        $ids = $this->employeesByKey[$this->key($name)] ?? [];

        if (count($ids) > 1) {
            $cityId = $citySlug === null ? null : ($this->cities[$citySlug] ?? null);
            usort($ids, fn (int $a, int $b): int => [! $this->employees[$a]['active'], $this->employees[$a]['city_id'] !== $cityId, $a]
                <=> [! $this->employees[$b]['active'], $this->employees[$b]['city_id'] !== $cityId, $b]);
        }

        return $ids[0] ?? null;
    }

    /**
     * Who asked, as the map names them: English and Arabic name, plus the
     * name as written; null for an empty or dropped name.
     *
     * @return array{en: string, ar: string, raw: string}|null
     */
    private function person(string $raw, string $city): ?array
    {
        $key = $this->key($raw);

        if ($key === '' || in_array($key, $this->map['drop'] ?? [], true)) {
            return null;
        }

        $to = $this->map['people'][$key.'@'.mb_strtolower($this->citySlug($city))] ?? $this->map['people'][$key] ?? null;
        [$en, $ar] = array_pad(explode('|', (string) $to), 2, '');
        $en = trim($en) !== '' ? trim($en) : trim($raw);

        return ['en' => $en, 'ar' => trim($ar) !== '' ? trim($ar) : $en, 'raw' => trim($raw)];
    }

    /**
     * Who worked on it, first one the assignee. The map gives an email or
     * "Name@CITY"; without an entry the short name is matched as written.
     *
     * @return list<int>
     */
    private function officers(string $raw): array
    {
        $ids = [];

        foreach (preg_split('/\s*[,،]\s*/u', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $short) {
            $to = $this->map['officers'][$this->key($short)] ?? $short;
            $id = filter_var($to, FILTER_VALIDATE_EMAIL)
                ? $this->employeeId($to, null)
                : $this->employeeId((string) Str::before($to, '@'), Str::contains($to, '@') ? strtoupper(Str::after($to, '@')) : null);

            if ($id === null) {
                $this->miss('officers', trim($short));

                continue;
            }

            $ids[] = $id;
        }

        return array_values(array_unique($ids));
    }

    /**
     * The program by the map ("006 sz" => "SZ"), else by the slug the sheet
     * writes after the code ("006 SZ").
     */
    private function program(string $raw): ?int
    {
        if (trim($raw) === '') {
            return null;
        }

        $slug = $this->map['programs'][$this->key($raw)] ?? Str::afterLast(trim($raw), ' ');
        $id = $this->programs[mb_strtolower(trim($slug))] ?? null;

        if ($id === null) {
            $this->miss('programs', trim($raw));
        }

        return $id;
    }

    private function cityId(string $raw): ?int
    {
        if (trim($raw) === '') {
            return null;
        }

        $id = $this->cities[$this->citySlug($raw)] ?? null;

        if ($id === null) {
            $this->miss('cities', trim($raw));
        }

        return $id;
    }

    private function miss(string $kind, string $value): void
    {
        $this->unmatched[$kind][$value] = ($this->unmatched[$kind][$value] ?? 0) + 1;
    }

    /**
     * [service, type]; [null, null] for publishing, kept aside.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function kind(string $section, string $type): array
    {
        $t = mb_strtolower($type);

        if (preg_match('/upload|publish|نشر|facebook/u', $t)) {
            return [null, null];
        }

        $photoWords = preg_match('/تصوير|نصوير|photo|coverage/u', $t) === 1;
        $sendPhotos = str_contains($t, 'export') || str_contains($t, 'ارسال');

        return match (true) {
            $section === 'Photo' || ($section === 'Other' && $photoWords) => ['002', $sendPhotos ? 'export' : 'shoot'],
            $section === 'Video' => ['003', str_contains($t, 'edit') || str_contains($t, 'export') ? 'export' : 'shoot'],
            str_starts_with($t, 'print') => ['001', 'print'],
            str_starts_with($t, 'edit') || str_starts_with($t, 'export') => ['001', 'edit'],
            default => ['001', 'new'],
        };
    }

    private function status(string $status, string $ct, string $done, string $officer): S
    {
        return match (true) {
            $ct === 'Rejected' => S::Rejected,
            mb_strtolower($status) === 'cancelled' => S::Cancelled,
            $status === 'Done' || strtoupper($done) === 'TRUE' => S::Delivered,
            $status === '' && $ct === 'Approved' => S::Delivered,
            $ct === 'Waiting Prgm M APRV' => S::ProgramApproval,
            $status === 'In Progress' || $ct === 'Need Edit' => $officer !== '' ? S::InProgress : S::ToClaim,
            $ct === 'Approved' => $officer !== '' ? S::Assigned : S::ToClaim,
            default => S::MediaApproval,
        };
    }

    /** "002 HMS" → HMS */
    private function citySlug(string $raw): string
    {
        return strtoupper(trim(Str::afterLast(trim($raw), ' ')));
    }

    /**
     * The sheet's dates: "1/16/2026 9:21:16" or "1/19/2026" (month first),
     * Damascus time.
     */
    private function date(string $raw): ?Carbon
    {
        foreach (['n/j/Y G:i:s', 'n/j/Y G:i', 'n/j/Y'] as $format) {
            try {
                $date = Carbon::createFromFormat($format, trim($raw), 'Asia/Damascus');
            } catch (Throwable) {
                continue;
            }

            if ($date instanceof Carbon) {
                return $format === 'n/j/Y' ? $date->startOfDay() : $date;
            }
        }

        return null;
    }

    /**
     * A sheet time in the application's zone, as it is stored.
     */
    private function stored(Carbon $at): CarbonImmutable
    {
        return CarbonImmutable::instance($at)->setTimezone((string) config('app.timezone'));
    }

    /**
     * A name as compared: trimmed, single-spaced, lower case, with Arabic
     * letter forms, diacritics and tatweel folded.
     */
    private function key(string $name): string
    {
        $name = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}\x{200C}-\x{200F}]/u', '', $name) ?? $name;
        $name = strtr($name, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ة' => 'ه', 'ؤ' => 'و', 'ئ' => 'ي']);

        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? $name));
    }

    /**
     * A cell as UTF-8 without a byte-order mark; invalid bytes are dropped
     * rather than failing the database write.
     */
    private function utf8(string $value): string
    {
        $value = str_starts_with($value, "\xEF\xBB\xBF") ? substr($value, 3) : $value;

        return mb_check_encoding($value, 'UTF-8') ? $value : mb_scrub($value, 'UTF-8');
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private function writePublishing(array $rows): void
    {
        $path = storage_path('app/private/sheet-publishing.csv');

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        $out = fopen($path, 'w');

        if ($out === false) {
            $this->components->warn("Cannot write {$path}");

            return;
        }

        fwrite($out, "\xEF\xBB\xBF");

        foreach ($rows as $row) {
            fputcsv($out, $row, escape: '\\');
        }

        fclose($out);
    }
}
