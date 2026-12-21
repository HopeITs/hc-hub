<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import;

use App\Support\ArabicText;
use Carbon\CarbonImmutable;
use Modules\Inventory\Enums\AssetCondition;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\CategoryGroup;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Enums\SimStatus;

/**
 * The one map from the legacy sheets' words to the module's enums and names
 * (contracts §1): matching is case-insensitive, trimmed, folds Arabic letter
 * variants and ignores spaces around a hyphen. A word that is not in a map is
 * null (or returned unchanged for a name): the caller reports it, it never
 * becomes "Other". Confirming a map against the real sheet is an edit to one
 * array here.
 */
final class ValueMap
{
    /**
     * Sheet status => asset status (contracts §1, plus the module's own words).
     *
     * @var array<string, AssetStatus>
     */
    private const array AssetStatuses = [
        'In Use' => AssetStatus::InUse,
        'Not Used' => AssetStatus::InStock,
        'Trashed' => AssetStatus::Broken,
        'Missed' => AssetStatus::Missing,
        'Disposed' => AssetStatus::Disposed,
        'Sold' => AssetStatus::Sold,
        'In Stock' => AssetStatus::InStock,
        'Broken' => AssetStatus::Broken,
        'Missing' => AssetStatus::Missing,
    ];

    /**
     * Sheet condition => condition.
     *
     * @var array<string, AssetCondition>
     */
    private const array AssetConditions = [
        'new' => AssetCondition::New, 'جديد' => AssetCondition::New,
        'good' => AssetCondition::Good, 'جيد' => AssetCondition::Good,
        'fair' => AssetCondition::Fair, 'مقبول' => AssetCondition::Fair, 'وسط' => AssetCondition::Fair,
        'poor' => AssetCondition::Poor, 'bad' => AssetCondition::Poor, 'سيء' => AssetCondition::Poor, 'سيئ' => AssetCondition::Poor,
    ];

    /**
     * Sheet item word => category slug (InventoryCategorySeeder), for words that
     * are not a category's own name or slug. "Camera" alone is left out on
     * purpose: it is a security camera or a camera body.
     *
     * @var array<string, string>
     */
    private const array CategorySynonyms = [
        'notebook' => 'laptop', 'لابتوب' => 'laptop', 'لاب توب' => 'laptop',
        'pc' => 'desktop-pc', 'desktop' => 'desktop-pc', 'computer' => 'desktop-pc', 'كمبيوتر' => 'desktop-pc',
        'all in one' => 'all-in-one-pc', 'aio' => 'all-in-one-pc',
        'screen' => 'monitor',
        'ipad' => 'tablet', 'تابلت' => 'tablet',
        'mobile' => 'mobile-phone', 'phone' => 'mobile-phone', 'موبايل' => 'mobile-phone', 'جوال' => 'mobile-phone',
        'external hard' => 'external-hard-drive', 'external hdd' => 'external-hard-drive',
        'ap' => 'access-point',
        'cctv' => 'security-camera', 'cctv camera' => 'security-camera', 'surveillance camera' => 'security-camera',
        'dvr' => 'dvr-nvr', 'nvr' => 'dvr-nvr',
        'fingerprint' => 'fingerprint-device', 'بصمة' => 'fingerprint-device',
        'mic' => 'microphone', 'tripod' => 'tripod-stand', 'stand' => 'tripod-stand',
        'charger' => 'charger-adapter', 'adapter' => 'charger-adapter', 'flash' => 'flash-drive', 'usb' => 'flash-drive',
        'headphones' => 'headset', 'headphone' => 'headset',
        // spellings of the real export (I10 dry run): same device, other words
        'tab' => 'tablet', 'usb flash memory' => 'flash-drive', 'usb flash' => 'flash-drive', 'flash memory' => 'flash-drive',
        'laptop charger' => 'charger-adapter', 'mobile charger' => 'charger-adapter', 'usb battery charger' => 'charger-adapter',
        'ethernet to usb adapter' => 'charger-adapter', 'usb to ethernet adapter' => 'charger-adapter',
        'hdmi to type-c adapter' => 'charger-adapter', 'type-c to usb' => 'charger-adapter', 'adapter cable' => 'charger-adapter',
        '4g router' => 'router', 'fiber optic router' => 'router', 'poe switch' => 'switch',
        'audio record' => 'audio-recorder', 'external speaker' => 'speaker',
        // decided by the developer on 2026-12-18 (I10); "Laptop Bag", "Cooling Pad", "Power Supply", "Power Bank" and
        // "Battery" match their new categories by name
        'printer & scanner' => 'printer', 'time attendance machine' => 'fingerprint-device', 'hard' => 'external-hard-drive',
        '4g hotspot adapter' => 'router', 'vr camera' => 'camera-body', 'pointer' => 'presenter-pointer',
        'roll-up screen' => 'projection-screen', 'roll up screen' => 'projection-screen', 'rollup screen' => 'projection-screen',
    ];

    /**
     * A media tab's "Group" word => the category of a row whose type is not a
     * category word (I10: Light, Stand, Bag, Gimbal; "Camera" and "Audio"
     * group several categories and stay unmapped).
     *
     * @var array<string, string>
     */
    private const array GroupCategories = [
        'light' => 'light', 'lights' => 'light', 'stand' => 'tripod-stand', 'stands' => 'tripod-stand',
        'bag' => 'camera-bag', 'bags' => 'camera-bag', 'gimbal' => 'gimbal',
    ];

    /**
     * Category words of rows that are not assets: a "Number" row is a phone
     * line, which the SIM import (I15) brings in.
     */
    private const array SimLineWords = ['number', 'phone number', 'sim', 'sim card', 'line', 'رقم', 'خط'];

    /**
     * Words of a "sold" column => whether the laptop is sold (no longer
     * available).
     *
     * @var array<string, bool>
     */
    private const array SaleStates = [
        'not available' => true, 'not avaliabe' => true, 'not avaliable' => true, 'not availabe' => true, 'sold' => true,
        'yes' => true, 'مباع' => true, 'غير متاح' => true,
        'available' => false, 'avaliable' => false, 'avaliabe' => false, 'no' => false, 'not sold' => false, 'متاح' => false,
    ];

    /**
     * Words that name a category only inside one category group (the tab's):
     * "Camera" is a camera body in the media tab, a security camera in the
     * cameras tab, and needs review anywhere else.
     *
     * @var array<string, array<string, string>>
     */
    private const array GroupCategorySynonyms = [
        'media' => [
            'body' => 'camera-body', 'camera body' => 'camera-body', 'camera' => 'camera-body', 'video camera' => 'camera-body', 'photo camera' => 'camera-body', 'كاميرا' => 'camera-body',
            'recorder' => 'audio-recorder', 'bag' => 'camera-bag', 'led' => 'light', 'lighting' => 'light',
            // Communication "Type" words, decided by the developer on 2026-12-18 (I10)
            'battery' => 'battery', 'card' => 'memory-card', 'filter' => 'lens-filter', 'card reader' => 'card-reader',
        ],
        'security' => [
            'camera' => 'security-camera', 'cam' => 'security-camera', 'ip camera' => 'security-camera', 'dome' => 'security-camera',
            'bullet' => 'security-camera', 'كاميرا' => 'security-camera', 'recorder' => 'dvr-nvr',
        ],
    ];

    /**
     * Sheet currency word or sign => the module's currency code (Asset::CURRENCIES).
     *
     * @var array<string, string>
     */
    private const array Currencies = [
        'usd' => 'USD', '$' => 'USD', 'us$' => 'USD', 'dollar' => 'USD', 'dollars' => 'USD', 'دولار' => 'USD',
        'syp' => 'SYP', 'sp' => 'SYP', 'ل.س' => 'SYP', 'ليرة' => 'SYP', 'ليرة سورية' => 'SYP',
        'eur' => 'EUR', '€' => 'EUR', 'euro' => 'EUR', 'يورو' => 'EUR',
    ];

    /**
     * Holder cells that name a place or a team rather than a person.
     *
     * @var array<string, HolderType>
     */
    private const array HolderWords = [
        'it store' => HolderType::Store, 'store' => HolderType::Store, 'المستودع' => HolderType::Store, 'مستودع' => HolderType::Store,
        'center' => HolderType::Center, 'centre' => HolderType::Center, 'المركز' => HolderType::Center,
        // the row's center holds it: decided by the developer on 2026-12-18 (I10)
        'office' => HolderType::Center, 'teachers' => HolderType::Center, 'team' => HolderType::Center, 'students' => HolderType::Center,
        'media team' => HolderType::Department,
    ];

    /**
     * A team holder word => the department names or codes it may be.
     *
     * @var array<string, list<string>>
     */
    private const array Departments = [
        'media team' => ['Media', 'Media Team'],
    ];

    /**
     * Sheet spelling => the hub's name, per kind: a city's English name
     * (CityResolver), a center's name, a program's name or code. The center
     * and program lists are empty until the real export is read: add each
     * spelling the dry run lists as an unknown center or program.
     *
     * @var array<string, array<string, string>>
     */
    private const array NameSynonyms = [
        'city' => [
            'حلب' => 'Aleppo', 'دمشق' => 'Damascus', 'الشام' => 'Damascus', 'حمص' => 'Homs',
            'طرطوس' => 'Tartus', 'Tartous' => 'Tartus', 'اللاذقية' => 'Latakia', 'Lattakia' => 'Latakia', 'Latakiya' => 'Latakia',
        ],
        // "TC" is the Training Center program (decided by the developer, 2026-12-18); its rows wait in review until the hub has that program
        'program' => ['TC' => 'Training Center', 'Training Centre' => 'Training Center'],
    ];

    /**
     * Sheet spelling of a center => the hub names it may stand for; the one in
     * the row's city wins ("Hope" is the Christian Hope Center of each city).
     * Filled from the real export against the legacy HR centers (I10 dry run):
     * only spellings of the same center, never a guess.
     *
     * @var array<string, list<string>>
     */
    private const array CenterSynonyms = [
        'hope' => ['Christian Hope Center/Head Office', 'Christian Hope Center'],
        'head office' => ['Christian Hope Center/Head Office'],
        'cu' => ['Children University'],
        'leap' => ['LEAP Aleppo', 'LEAP Homs'],
        'sz bab sharki' => ['Study Zone Bab-Sharqi'], 'bab sharki' => ['Study Zone Bab-Sharqi'],
        'sz bab touma' => ['Study Zone Bab-Touma'], 'bab touma' => ['Study Zone Bab-Touma'],
        'sz ziraa 1' => ['Study Zone Ziraa 1'], 'ziraa 1' => ['Study Zone Ziraa 1'],
        'sz ziraa 2' => ['Study Zone Ziraa 2'], 'ziraa 2' => ['Study Zone Ziraa 2'],
        'sz arman' => ['Study Zone Armenian'], 'arman' => ['Study Zone Armenian'],
        'sz inshaat' => ['Study Zone Al Inshaat'], 'inshaat' => ['Study Zone Al Inshaat'],
        // programs written in the Center column: the city's Christian Hope Center (decided by the developer, 2026-12-18)
        'micro projects' => ['Christian Hope Center/Head Office', 'Christian Hope Center'],
        'micro project' => ['Christian Hope Center/Head Office', 'Christian Hope Center'],
        'sha8er' => ['Christian Hope Center/Head Office', 'Christian Hope Center'],
    ];

    /**
     * Center-column words that name a program: the program a row gets when
     * its own program cell is empty (decided by the developer, 2026-12-18).
     *
     * @var array<string, string>
     */
    private const array CenterPrograms = [
        'micro projects' => 'Micro Project', 'micro project' => 'Micro Project', 'sha8er' => 'Sha8er',
        'micro projects alwadi' => 'Micro Project', 'micro projects al-wadi' => 'Micro Project', 'micro projects al wadi' => 'Micro Project',
        'micro project alwadi' => 'Micro Project', 'micro project al-wadi' => 'Micro Project', 'micro project al wadi' => 'Micro Project',
    ];

    /** The one center of the city Homs Rural in the HR data. */
    private const array AlMzaineh = ['city' => 'Homs Rural', 'center' => 'Christian Hope Center - Al Mzaineh'];

    /**
     * Center-column words that name a center of another city than the row's:
     * the center sets the asset's city (decided by the developer, 2026-12-18).
     *
     * @var array<string, array{city: string, center: string}>
     */
    private const array CentersElsewhere = [
        'micro projects alwadi' => self::AlMzaineh, 'micro projects al-wadi' => self::AlMzaineh, 'micro projects al wadi' => self::AlMzaineh,
        'micro project alwadi' => self::AlMzaineh, 'micro project al-wadi' => self::AlMzaineh, 'micro project al wadi' => self::AlMzaineh,
        'alwadi' => self::AlMzaineh, 'al-wadi' => self::AlMzaineh, 'al wadi' => self::AlMzaineh,
        'al-wadi training center' => self::AlMzaineh, 'alwadi training center' => self::AlMzaineh, 'al wadi training center' => self::AlMzaineh,
        'al-wadi training centre' => self::AlMzaineh, 'alwadi training centre' => self::AlMzaineh, 'al wadi training centre' => self::AlMzaineh,
    ];

    /**
     * Serial cells that mean "no serial".
     *
     * @var list<string>
     */
    private const array NoSerial = ['-', '--', '---', '/', '?', 'n/a', 'n\\a', 'n.a', 'na', 'none', 'no', 'nil', 'no serial', 'unknown', 'لا يوجد', 'بدون', 'لا'];

    /**
     * Sheet value => status.
     *
     * @var array<string, SimStatus>
     */
    private const array SimStatuses = [
        'فعال' => SimStatus::Active,
        'فعال-هجين' => SimStatus::Hybrid,
        'ايقاف مؤقت' => SimStatus::Suspended,
        'ملغى' => SimStatus::Cancelled,
    ];

    public function simStatus(string $sheet): ?SimStatus
    {
        $key = $this->key($sheet);

        foreach (self::SimStatuses as $word => $status) {
            if ($this->key($word) === $key) {
                return $status;
            }
        }

        return null;
    }

    /**
     * The words the licence sheet's key column holds instead of a key:
     * "expired" or "activated" (also منتهي, مفعل), null for any other text.
     */
    public function keyMarker(string $sheet): ?string
    {
        $key = $this->key($sheet);

        return match (true) {
            in_array($key, ['expired', $this->key('منتهي'), $this->key('منتهية')], true) => 'expired',
            in_array($key, ['activated', 'active', $this->key('مفعل'), $this->key('مفعّل')], true) => 'activated',
            default => null,
        };
    }

    /**
     * The licence sheet's "inNeed?" cell: yes / نعم is true, no / لا is false,
     * empty is true; any other word is true with `known` false so the caller
     * can count it.
     *
     * @return array{needed: bool, known: bool}
     */
    public function inNeed(string $sheet): array
    {
        $key = $this->key($sheet);

        return match (true) {
            $key === '' => ['needed' => true, 'known' => true],
            in_array($key, ['yes', 'y', $this->key('نعم')], true) => ['needed' => true, 'known' => true],
            in_array($key, ['no', 'n', $this->key('لا')], true) => ['needed' => false, 'known' => true],
            default => ['needed' => true, 'known' => false],
        };
    }

    public function assetStatus(string $sheet): ?AssetStatus
    {
        return $this->lookup(self::AssetStatuses, $sheet);
    }

    public function assetCondition(string $sheet): ?AssetCondition
    {
        return $this->lookup(self::AssetConditions, $sheet);
    }

    /**
     * The category slug a sheet word stands for, when it is not a category's
     * own name or slug (the caller matches those).
     */
    public function categorySlug(string $sheet, ?CategoryGroup $group = null): ?string
    {
        $inGroup = $group === null ? null : $this->lookup(self::GroupCategorySynonyms[$group->value] ?? [], $sheet);

        return $inGroup ?? $this->lookup(self::CategorySynonyms, $sheet);
    }

    /**
     * The currency code a sheet word or sign stands for; null when unknown.
     */
    public function currency(string $sheet): ?string
    {
        $code = mb_strtoupper(trim($sheet));

        return in_array($code, ['USD', 'SYP', 'EUR'], true) ? $code : $this->lookup(self::Currencies, $sheet);
    }

    /**
     * The currency a price cell is written in ("$150", "150 SYP"); null when
     * it carries no sign or word.
     */
    public function currencyIn(string $price): ?string
    {
        $words = preg_split('/[\d\s.,]+/u', trim($price), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return count($words) === 1 ? $this->currency($words[0]) : null;
    }

    /**
     * A sheet price as plain digits with an optional decimal point ("1,987.65"
     * and "$1,987.65" are 1987.65); null when the cell holds anything else.
     */
    public function price(string $sheet): ?string
    {
        $currency = $this->currencyIn($sheet);
        $words = $currency === null ? [] : (preg_split('/[\d\s.,]+/u', trim($sheet), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $price = str_replace([',', ' ', ...$words], '', trim($sheet));

        return preg_match('/^\d+(\.\d+)?$/', $price) === 1 ? $price : null;
    }

    /**
     * The category of a media row from its group word, for a row whose type
     * is not a category word.
     */
    public function groupCategory(string $sheet): ?string
    {
        return $this->lookup(self::GroupCategories, $sheet);
    }

    /**
     * Whether a category word names a phone line rather than a device.
     */
    public function isSimLine(string $sheet): bool
    {
        $key = $this->key($sheet);

        return $key !== '' && in_array($key, array_map($this->key(...), self::SimLineWords), true);
    }

    /**
     * Whether a "sold" cell says the laptop is sold (true), still available
     * (false), or neither (null).
     */
    public function saleState(string $sheet): ?bool
    {
        return $this->lookup(self::SaleStates, $sheet);
    }

    /**
     * The names in a list cell (Old Users): split on new lines, commas,
     * Arabic commas, semicolons, slashes and bars; a part without a letter
     * ("-") is no name.
     *
     * @return list<string>
     */
    public function names(string $sheet): array
    {
        $names = array_map(trim(...), preg_split('/[\r\n,،;\/|]+/u', $sheet) ?: []);

        return array_values(array_unique(array_filter($names, fn (string $name): bool => preg_match('/\p{L}/u', $name) === 1)));
    }

    /**
     * The holder kind a place or team word names (store, center, department);
     * null for anything else, which the caller treats as a person's name.
     */
    public function holderWord(string $sheet): ?HolderType
    {
        return $this->lookup(self::HolderWords, $sheet);
    }

    /**
     * The department names or codes a team holder word may be.
     *
     * @return list<string>
     */
    public function departmentNames(string $sheet): array
    {
        return $this->lookup(self::Departments, $sheet) ?? [];
    }

    public function cityName(string $sheet): string
    {
        return $this->name('city', $sheet);
    }

    public function centerName(string $sheet): string
    {
        return $this->centerNames($sheet)[0];
    }

    /**
     * The city and center a Center-column word names when that center lies in
     * another city than the row's ("Micro Projects AlWadi", "Al-Wadi Training
     * Center" → Christian Hope Center - Al Mzaineh, Homs Rural); null otherwise.
     *
     * @return array{city: string, center: string}|null
     */
    public function centerElsewhere(string $sheet): ?array
    {
        return $this->lookup(self::CentersElsewhere, $sheet);
    }

    /**
     * The program a Center-column word names ("Micro Projects" → Micro
     * Project), for a row whose program cell is empty; null for a real center.
     */
    public function centerProgram(string $sheet): ?string
    {
        return $this->lookup(self::CenterPrograms, $sheet);
    }

    /**
     * The hub names a sheet center may stand for, most likely first; the
     * spelling itself last.
     *
     * @return non-empty-list<string>
     */
    public function centerNames(string $sheet): array
    {
        return array_values(array_unique([...($this->lookup(self::CenterSynonyms, $sheet) ?? []), $sheet]));
    }

    public function programName(string $sheet): string
    {
        return $this->name('program', $sheet);
    }

    /**
     * Whether a serial cell holds no serial: empty, a dash, "N/A", zeros, or
     * one or two characters (a counter, not a maker's serial).
     */
    public function isNoSerial(string $sheet): bool
    {
        $key = $this->key($sheet);

        return mb_strlen(str_replace(' ', '', $key)) < 3 || preg_match('/^0+$/', $key) === 1
            || in_array($key, array_map($this->key(...), self::NoSerial), true);
    }

    /**
     * Whether a serial cell is a long number the spreadsheet rounded to
     * scientific notation ("1.23457E+12"): its digits are lost.
     */
    public function isRoundedSerial(string $sheet): bool
    {
        return preg_match('/^\d(\.\d+)?e\+\d+$/i', trim($sheet)) === 1;
    }

    /**
     * A sheet date: dd/mm/yyyy, d/m/yyyy, d-m-yyyy, d.m.yyyy or yyyy-mm-dd
     * (day first, as the sheets write them); null when empty or unreadable.
     */
    public function date(string $sheet): ?CarbonImmutable
    {
        $sheet = trim($sheet);

        if (preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})$#', $sheet, $m) === 1) {
            [$day, $month, $year] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('#^(\d{4})-(\d{1,2})-(\d{1,2})$#', $sheet, $m) === 1) {
            [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            return null;
        }

        return checkdate($month, $day, $year) ? CarbonImmutable::create($year, $month, $day)->startOfDay() : null;
    }

    /**
     * The hub's name for a sheet spelling of a city, center or program; the
     * spelling itself when no synonym is listed.
     */
    private function name(string $kind, string $sheet): string
    {
        return $this->lookup(self::NameSynonyms[$kind] ?? [], $sheet) ?? $sheet;
    }

    /**
     * The value a map gives a sheet word, compared as key() does.
     *
     * @template TValue
     *
     * @param  array<string, TValue>  $map
     * @return TValue|null
     */
    private function lookup(array $map, string $sheet): mixed
    {
        $key = $this->key($sheet);

        if ($key === '') {
            return null;
        }

        foreach ($map as $word => $value) {
            if ($this->key($word) === $key) {
                return $value;
            }
        }

        return null;
    }

    /**
     * A sheet value as compared.
     */
    private function key(string $value): string
    {
        $value = (string) preg_replace('/\s*-\s*/u', '-', trim((string) preg_replace('/\s+/u', ' ', $value)));

        return ArabicText::fold($value);
    }
}
