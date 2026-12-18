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
        'headphones' => 'headset',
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
            'camera' => 'camera-body', 'video camera' => 'camera-body', 'photo camera' => 'camera-body', 'كاميرا' => 'camera-body',
            'recorder' => 'audio-recorder', 'bag' => 'camera-bag', 'led' => 'light', 'lighting' => 'light',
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
        'center' => [],
        'program' => [],
    ];

    /**
     * Serial cells that mean "no serial".
     *
     * @var list<string>
     */
    private const array NoSerial = ['-', '--', '---', '/', '?', 'n/a', 'na', 'none', 'no', 'nil', 'no serial', 'unknown', 'لا يوجد', 'بدون', 'لا'];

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
     * A sheet price as plain digits with an optional decimal point ("1,987.65"
     * is 1987.65); null when the cell holds anything else.
     */
    public function price(string $sheet): ?string
    {
        $price = str_replace([',', ' ', '$', '€'], '', trim($sheet));

        return preg_match('/^\d+(\.\d+)?$/', $price) === 1 ? $price : null;
    }

    /**
     * The names in a list cell (Old Users): split on new lines, commas,
     * Arabic commas, semicolons, slashes and bars.
     *
     * @return list<string>
     */
    public function names(string $sheet): array
    {
        $names = array_map(trim(...), preg_split('/[\r\n,،;\/|]+/u', $sheet) ?: []);

        return array_values(array_unique(array_filter($names, fn (string $name): bool => $name !== '')));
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
        return $this->name('center', $sheet);
    }

    public function programName(string $sheet): string
    {
        return $this->name('program', $sheet);
    }

    /**
     * Whether a serial cell holds no serial (empty, a dash, "N/A", …).
     */
    public function isNoSerial(string $sheet): bool
    {
        $key = $this->key($sheet);

        return $key === '' || in_array($key, array_map($this->key(...), self::NoSerial), true);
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
