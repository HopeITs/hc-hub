<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import;

use App\Support\ArabicText;
use Carbon\CarbonImmutable;
use Modules\Hr\Models\Department;
use Modules\Inventory\Enums\AssetCondition;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\DisposalType;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Category;
use Modules\Inventory\Support\Import\Profiles\TabProfile;

/**
 * Understands one row of an asset tab (cells keyed by canonical field) for
 * the city it belongs to: maps the sheet words through ValueMap, finds the
 * category, center, program and holder, and lists what is wrong. It reads
 * the hub's data and never writes.
 *
 * Holder rules (I10): "CENTER" is a custody of the row's center, "IT Store"
 * or an empty cell is the store, "Media Team" is a department, anything else
 * is a person matched exactly by name (HolderResolver). A person or team that
 * is not found is kept as the asset's `holder_label` and the asset stays in
 * stock. A "Not Used" row never opens a custody.
 *
 * Any other tab (Communication, Cameras, …) names its own city per row, never
 * opens a custody and never needs a status: its user column, like Old Users,
 * lists past holders. Past holders who match one employee exactly become
 * closed custodies; the others are counted and kept as a "[Tab] …" note.
 */
final class AssetRowReader
{
    /** The fields that hold a computer's specs (`inventory_assets.specs`). */
    private const array SpecFields = ['cpu', 'gpu', 'ram', 'hdd', 'ssd'];

    /** @var array<string, int> folded slug or name => category id */
    private array $categories = [];

    /** @var array<string, list<int>> folded name or code => department ids */
    private array $departments = [];

    /** The tab's city (city tabs); 0 when each row names its own. */
    private int $cityId = 0;

    private TabProfile $profile;

    private string $source = '';

    public function __construct(
        private readonly ValueMap $values,
        private readonly HolderResolver $holders,
        private readonly CityResolver $cities,
        private readonly CenterResolver $centers,
        private readonly ProgramResolver $programs,
    ) {}

    /**
     * Read the current categories, departments, cities, centers and programs,
     * for rows of the given tab (and of its city, for a city tab).
     */
    public function load(TabProfile $profile, string $source, ?int $cityId): void
    {
        $this->profile = $profile;
        $this->source = $source;
        $this->cityId = $cityId ?? 0;
        $this->cities->load();
        $this->centers->load();
        $this->programs->load();

        $this->categories = [];

        foreach (Category::query()->where('is_active', true)->orderBy('id')->get(['id', 'slug', 'name_en', 'name_ar']) as $category) {
            foreach ([$category->slug, $category->name_en, $category->name_ar] as $label) {
                $this->categories[$this->key($label)] ??= $category->id;
            }
        }

        $this->departments = [];

        foreach (Department::query()->get(['id', 'name', 'code']) as $department) {
            foreach ([$department->name, $department->code] as $label) {
                $key = $this->key((string) $label);

                if ($key !== '' && ! in_array($department->id, $this->departments[$key] ?? [], true)) {
                    $this->departments[$key][] = $department->id;
                }
            }
        }
    }

    /**
     * @param  array<string, string>  $cells  canonical field => trimmed text
     */
    public function read(array $cells): AssetRow
    {
        $text = fn (string $field): string => $cells[$field] ?? '';
        $cityTab = $this->profile->isCityTab();
        $review = [];
        $notices = [];
        $dateTexts = [];

        $serial = $this->values->isNoSerial($text('serial')) ? null : Asset::normalizeSerial($text('serial'));

        if ($serial !== null && $this->values->isRoundedSerial($text('serial'))) {
            $review[] = ['field' => 'serial', 'reason' => 'serial_rounded'];
        }

        $status = $this->values->assetStatus($text('status'));

        if ($status === null && ($cityTab || $text('status') !== '')) {
            $review[] = ['field' => 'status', 'reason' => $text('status') === '' ? 'status_empty' : 'unknown_status'];
        }

        $status ??= $cityTab ? null : AssetStatus::InStock;
        $sold = $this->profile->sellsEveryRow() && $this->saleState($text('sale_state'), $review);
        $disposal = match (true) {
            $sold, $status === AssetStatus::Sold => DisposalType::Sold,
            $status === AssetStatus::Disposed => DisposalType::Disposed,
            default => null,
        };
        $deferred = $disposal !== null;

        $categoryId = $this->category($text('category'), $text('category_group'), $review);
        $cityId = $this->city($text('city'), $review);
        [$cityId, $centerId] = $cityId === null ? [null, null] : $this->place($text('center'), $cityId, $review);
        $programId = $this->program($text('program') === '' ? (string) $this->values->centerProgram($text('center')) : $text('program'), $review);

        $condition = $this->values->assetCondition($text('condition'));

        if ($condition === null && $text('condition') !== '') {
            $notices[] = ['field' => 'condition', 'reason' => 'unknown_condition'];
        }

        $condition ??= $status === AssetStatus::Broken ? AssetCondition::Poor : AssetCondition::Good;

        $holder = ! $cityTab || $status === null || $deferred
            ? ['type' => null, 'id' => null, 'label' => null, 'unmatched' => false]
            : $this->holder($text('holder'), $status, $centerId, $notices);

        [$pastHolders, $pastUnmatched] = $this->pastHolders($cityTab ? [$text('old_users')] : [$text('holder'), $text('old_users')]);
        $sale = $disposal === null ? [null, null] : $this->sale($disposal, $text, $notices);

        $specs = array_filter(array_combine(self::SpecFields, array_map($text, self::SpecFields)), fn (string $value): bool => $value !== '');
        $notes = trim($text('notes')."\n".$text('notes_more'));

        return new AssetRow(
            serial: $serial,
            data: [
                'category_id' => $categoryId,
                'brand' => $this->limited($text('brand')),
                'model' => $this->limited($text('model')),
                'serial_number' => $serial,
                'condition' => $condition,
                'city_id' => $cityId,
                'center_id' => $centerId,
                'program_id' => $programId,
                'specs' => $specs === [] ? null : $specs,
                'purchased_at' => $this->date($text('purchased_at'), 'purchased_at', $notices, $dateTexts),
                'entered_at' => $this->date($text('entered_at'), 'entered_at', $notices, $dateTexts),
                'invoice_number' => $this->limited($text('invoice_number')),
                'notes' => ! $cityTab || $notes === '' ? null : $notes,
            ],
            status: $status,
            condition: $condition,
            holderType: $holder['type'],
            holderId: $holder['id'],
            holderLabel: $holder['label'],
            holderText: $text('holder'),
            handedAt: $holder['type'] === null ? null : $this->date($text('handed_at'), 'handed_at', $notices),
            deferred: $deferred,
            unmatchedHolder: $holder['unmatched'],
            pastHolders: $pastHolders,
            pastUnmatched: count($pastUnmatched),
            notes: $this->noteLines($cityTab ? '' : $notes, $text('location'), $pastUnmatched, $dateTexts),
            disposal: $disposal,
            sale: $sale[0],
            saleMissing: $sale[1],
            review: $review,
            notices: $notices,
        );
    }

    /**
     * The category a cell names (in the tab's category group), else the one
     * its group word names; a phone line ("Number") is not an asset.
     *
     * @param  list<array{field: string, reason: string}>  $review
     */
    private function category(string $cell, string $group, array &$review): ?int
    {
        $cell = $cell === '' ? (string) $this->profile->defaultCategory() : $cell;

        if ($cell === '') {
            $review[] = ['field' => 'category', 'reason' => 'category_empty'];

            return null;
        }

        if ($this->values->isSimLine($cell)) {
            $review[] = ['field' => 'category', 'reason' => 'sim_line'];

            return null;
        }

        $id = $this->categories[$this->key($this->values->categorySlug($cell, $this->profile->categoryGroup()) ?? $cell)] ?? null;
        $id ??= $this->categories[$this->key((string) $this->values->groupCategory($group))] ?? null;

        if ($id === null) {
            $review[] = ['field' => 'category', 'reason' => 'unknown_category'];
        }

        return $id;
    }

    /**
     * Whether a sale tab's row is sold: an empty "sold" cell is (every row
     * is a sale), "available" is not, any other word needs review.
     *
     * @param  list<array{field: string, reason: string}>  $review
     */
    private function saleState(string $cell, array &$review): bool
    {
        if ($cell === '') {
            return true;
        }

        $sold = $this->values->saleState($cell);

        if ($sold === null) {
            $review[] = ['field' => 'sale_state', 'reason' => 'unknown_sale_state'];
        }

        return $sold ?? false;
    }

    /**
     * The row's city: a city tab's own (a filled cell must name it), or the
     * one the cell names in any other tab, where it is required.
     *
     * @param  list<array{field: string, reason: string}>  $review
     */
    private function city(string $cell, array &$review): ?int
    {
        if ($cell === '') {
            if ($this->cityId === 0) {
                $review[] = ['field' => 'city', 'reason' => 'city_empty'];

                return null;
            }

            return $this->cityId;
        }

        $id = $this->cities->resolve($this->values->cityName($cell));

        if ($id === null) {
            $review[] = ['field' => 'city', 'reason' => 'unknown_city'];
        } elseif ($this->cityId !== 0 && $id !== $this->cityId) {
            $review[] = ['field' => 'city', 'reason' => 'other_city'];

            return $this->cityId;
        }

        return $id;
    }

    /**
     * The row's city and center. A center the value map places in another
     * city ("Micro Projects AlWadi" → Homs Rural) sets the city too, as a
     * center must belong to its asset's city; when that city or center is not
     * in the hub the row keeps its city and waits for review.
     *
     * @param  list<array{field: string, reason: string}>  $review
     * @return array{0: int, 1: int|null}
     */
    private function place(string $cell, int $cityId, array &$review): array
    {
        $elsewhere = $this->values->centerElsewhere($cell);

        if ($elsewhere === null) {
            return [$cityId, $this->center($cell, $cityId, $review)];
        }

        $otherCityId = $this->cities->resolve($elsewhere['city']);
        $centerId = $otherCityId === null ? null : $this->centers->resolve($elsewhere['center'], $otherCityId);

        if ($otherCityId === null || $centerId === null) {
            $review[] = ['field' => 'center', 'reason' => 'unknown_center'];

            return [$cityId, null];
        }

        return [$otherCityId, $centerId];
    }

    /**
     * @param  list<array{field: string, reason: string}>  $review
     */
    private function center(string $cell, int $cityId, array &$review): ?int
    {
        if ($cell === '') {
            return null;
        }

        $id = null;

        foreach ($this->values->centerNames($cell) as $name) {
            $id ??= $this->centers->resolve($name, $cityId);
        }

        if ($id === null) {
            $review[] = ['field' => 'center', 'reason' => 'unknown_center'];
        }

        return $id;
    }

    /**
     * @param  list<array{field: string, reason: string}>  $review
     */
    private function program(string $cell, array &$review): ?int
    {
        if ($cell === '') {
            return null;
        }

        $id = $this->programs->resolve($this->values->programName($cell));

        if ($id === null) {
            $review[] = ['field' => 'program', 'reason' => 'unknown_program'];
        }

        return $id;
    }

    /**
     * Who should hold the asset: a custody to open (type and id), or none,
     * with the text to keep as `holder_label` when a person or team was named
     * but not found. A cell without a letter ("-") names nobody.
     *
     * @param  list<array{field: string, reason: string}>  $notices
     * @return array{type: HolderType|null, id: int|null, label: string|null, unmatched: bool}
     */
    private function holder(string $cell, AssetStatus $status, ?int $centerId, array &$notices): array
    {
        $cell = preg_match('/\p{L}/u', $cell) === 1 ? $cell : '';
        $word = $cell === '' ? HolderType::Store : $this->values->holderWord($cell);
        $none = ['type' => null, 'id' => null, 'label' => null, 'unmatched' => false];
        $unmatched = function (string $reason) use ($cell, &$notices): array {
            $notices[] = ['field' => 'holder', 'reason' => $reason];

            return ['type' => null, 'id' => null, 'label' => $this->limited($cell), 'unmatched' => true];
        };

        if ($status === AssetStatus::InStock) {
            if ($word !== null) {
                return $none;
            }

            $notices[] = ['field' => 'holder', 'reason' => 'holder_on_not_used'];

            return [...$none, 'label' => $this->limited($cell)];
        }

        if ($word === HolderType::Store) {
            if ($status === AssetStatus::InUse) {
                $notices[] = ['field' => 'holder', 'reason' => 'in_use_without_holder'];
            }

            return $none;
        }

        if ($word === HolderType::Center) {
            return $centerId === null
                ? $unmatched('center_holder_without_center')
                : ['type' => HolderType::Center, 'id' => $centerId, 'label' => null, 'unmatched' => false];
        }

        if ($word === HolderType::Department) {
            $id = $this->department($this->values->departmentNames($cell));

            return $id === null
                ? $unmatched('department_not_found')
                : ['type' => HolderType::Department, 'id' => $id, 'label' => null, 'unmatched' => false];
        }

        $employeeId = $this->holders->resolve($cell);

        return $employeeId === null
            ? $unmatched('unmatched_holder')
            : ['type' => HolderType::Employee, 'id' => $employeeId, 'label' => null, 'unmatched' => false];
    }

    /**
     * The employees the cells name as past holders (each matched exactly, as
     * a holder is) and the names no single employee matches. Place and team
     * words ("IT Store", "CENTER") are not people and are left out.
     *
     * @param  list<string>  $cells
     * @return array{0: list<int>, 1: list<string>}
     */
    private function pastHolders(array $cells): array
    {
        $ids = [];
        $unmatched = [];

        foreach ($cells as $cell) {
            foreach ($this->values->names($cell) as $name) {
                if ($this->values->holderWord($name) !== null) {
                    continue;
                }

                $id = $this->holders->resolve($name);

                if ($id === null) {
                    $unmatched[] = mb_substr($name, 0, 120);
                } elseif (! in_array($id, $ids, true)) {
                    $ids[] = $id;
                }
            }
        }

        return [$ids, array_values(array_unique($unmatched))];
    }

    /**
     * The RequestDisposal data of a sold or disposed row, or the first sale
     * field (buyer, price, currency) a Sold row lacks.
     *
     * @param  callable(string): string  $text
     * @param  list<array{field: string, reason: string}>  $notices
     * @return array{0: array<string, mixed>|null, 1: string|null}
     */
    private function sale(DisposalType $type, callable $text, array &$notices): array
    {
        $soldAt = $type === DisposalType::Sold ? $this->date($text('sold_at'), 'sold_at', $notices) : null;
        $reason = __('inventory.import.disposal_reason', ['tab' => $this->source])
            .($soldAt === null ? '' : ' '.__('inventory.import.sold_on', ['date' => $soldAt->toDateString()]));

        if ($type !== DisposalType::Sold) {
            return [['reason' => $reason], null];
        }

        $buyer = $this->limited($text('buyer'));
        $price = $this->values->price($text('price'));
        $currency = $this->values->currency($text('currency')) ?? $this->values->currencyIn($text('price'));

        if ($buyer === null || $price === null || $currency === null) {
            return [null, $buyer === null ? 'buyer' : ($price === null ? 'price' : 'currency')];
        }

        $buyerId = $this->holders->resolve($buyer);

        return [[
            'reason' => $reason,
            'price' => $price,
            'currency' => $currency,
            ...($buyerId === null ? ['buyer_name' => $buyer] : ['buyer_employee_id' => $buyerId]),
        ], null];
    }

    /**
     * The "[Tab] …" note lines a row adds: another tab's notes cell (one
     * line), the device's place, the past holders no employee matched, and
     * the text of a date cell that is not a date.
     *
     * @param  list<string>  $unmatched
     * @param  array<string, string>  $dateTexts  field => the text of a date cell that is not a date
     * @return list<string>
     */
    private function noteLines(string $notes, string $location, array $unmatched, array $dateTexts): array
    {
        $lines = [];
        $flat = fn (string $text): string => trim((string) preg_replace('/\s+/u', ' ', $text));

        if ($flat($notes) !== '') {
            $lines[] = $flat($notes);
        }

        if ($flat($location) !== '') {
            $lines[] = __('inventory.import.location', ['place' => $flat($location)]);
        }

        if ($unmatched !== []) {
            $lines[] = __('inventory.import.unmatched_past_holders', ['names' => implode(', ', array_map($flat, $unmatched))]);
        }

        foreach ($dateTexts as $field => $text) {
            $lines[] = __('inventory.import.date_text', ['field' => __("inventory.import.date_fields.{$field}"), 'text' => $flat($text)]);
        }

        return array_map(fn (string $line): string => "[{$this->source}] {$line}", $lines);
    }

    /**
     * The one department any of the names or codes matches uniquely.
     *
     * @param  list<string>  $names
     */
    private function department(array $names): ?int
    {
        foreach ($names as $name) {
            $ids = $this->departments[$this->key($name)] ?? [];

            if (count($ids) === 1) {
                return $ids[0];
            }
        }

        return null;
    }

    /**
     * A past date from the sheet; an unreadable or future one is not used
     * and its text is kept for the notes.
     *
     * @param  list<array{field: string, reason: string}>  $notices
     * @param  array<string, string>  $texts
     */
    private function date(string $cell, string $field, array &$notices, array &$texts = []): ?CarbonImmutable
    {
        if ($cell === '') {
            return null;
        }

        $date = $this->values->date($cell);

        if ($date === null || $date->isFuture()) {
            $notices[] = ['field' => $field, 'reason' => 'unreadable_date'];
            $texts[$field] = $cell;

            return null;
        }

        return $date;
    }

    private function limited(string $cell): ?string
    {
        return $cell === '' ? null : mb_substr($cell, 0, 255);
    }

    private function key(string $label): string
    {
        return ArabicText::fold(trim((string) preg_replace('/\s+/u', ' ', $label)));
    }
}
