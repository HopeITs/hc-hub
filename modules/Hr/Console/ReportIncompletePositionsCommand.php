<?php

declare(strict_types=1);

namespace Modules\Hr\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Modules\Hr\Models\Position;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Positions whose responsibilities or qualifications are empty. The position
 * form requires both, so none of these can be saved, not even to change the
 * electronics its new holders are asked for, until HR fills them in. Reads
 * only; --export writes the list as a spreadsheet for HR.
 */
class ReportIncompletePositionsCommand extends Command
{
    private const HEADINGS = ['ID', 'Title (EN)', 'Title (AR)', 'City', 'Department', 'Active', 'Holders', 'Missing'];

    /**
     * @var string
     */
    protected $signature = 'positions:incomplete
        {--export= : Write the list to this .xlsx path (relative to storage/app)}
        {--inactive : Include inactive positions}';

    /**
     * @var string
     */
    protected $description = 'List positions missing responsibilities or qualifications (they cannot be saved until completed)';

    public function handle(): int
    {
        $rows = $this->rows();

        if ($rows->isEmpty()) {
            $this->info('Every position has its responsibilities and qualifications.');

            return self::SUCCESS;
        }

        $this->table(self::HEADINGS, $rows->map(fn (array $row): array => array_values($row))->all());
        $this->warn("{$rows->count()} position(s) cannot be saved until these fields are filled in.");

        $path = (string) $this->option('export');

        if ($path !== '') {
            $this->export($rows, $path);
            $this->info('Written to '.Storage::disk('local')->path($path));
        }

        return self::SUCCESS;
    }

    /**
     * @return Collection<int, array{id: int, title_en: string, title_ar: string, city: string|null, department: string|null, active: 'no'|'yes', holders: int, missing: string}>
     */
    public function rows(): Collection
    {
        $blank = fn ($query, string $column) => $query->whereNull($column)->orWhereRaw("TRIM({$column}) = ''");

        return Position::query()
            ->with(['city', 'center.city', 'department'])
            ->when(! $this->option('inactive'), fn ($query) => $query->where('is_active', true))
            ->where(fn ($query) => $query
                ->where(fn ($q) => $blank($q, 'responsibilities'))
                ->orWhere(fn ($q) => $blank($q, 'qualifications')))
            ->orderBy('id')
            ->get()
            ->map(fn (Position $position): array => [
                'id' => $position->id,
                'title_en' => $position->title_en,
                'title_ar' => $position->title_ar,
                'city' => $position->city->slug ?? $position->center?->city?->slug,
                'department' => $position->department?->code,
                'active' => $position->is_active ? 'yes' : 'no',
                'holders' => (int) $position->exist_emp,
                'missing' => collect(['responsibilities', 'qualifications'])
                    ->filter(fn (string $column): bool => trim((string) $position->{$column}) === '')
                    ->implode(', '),
            ]);
    }

    /**
     * @param  Collection<int, array{id: int, title_en: string, title_ar: string, city: string|null, department: string|null, active: 'no'|'yes', holders: int, missing: string}>  $rows
     */
    private function export(Collection $rows, string $path): void
    {
        $disk = Storage::disk('local');
        $disk->makeDirectory(dirname($path) === '.' ? '' : dirname($path));

        $writer = new Writer;
        $writer->openToFile($disk->path($path));
        $writer->addRow(Row::fromValues(self::HEADINGS));

        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues(array_map(fn (mixed $value): string|int => is_int($value) ? $value : (string) $value, array_values($row))));
        }

        $writer->close();
    }
}
