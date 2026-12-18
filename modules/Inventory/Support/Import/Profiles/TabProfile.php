<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import\Profiles;

use Modules\Inventory\Enums\CategoryGroup;
use Modules\Inventory\Support\Import\CsvReader;

/**
 * One column layout of the legacy inventory sheet: which tabs use it, and for
 * each canonical field the header names it may carry in the export. Matching
 * ignores case and spaces. A header that is in no list is reported as unknown
 * and never read; a field that is required but missing stops the run.
 *
 * Confirming a profile against a real header row is an edit to columns()
 * (or to the shared names in Aliases). The header names are ASSUMED: the real
 * export was not available when they were written (I10).
 */
abstract class TabProfile
{
    /**
     * Header names the layouts share, by canonical field.
     *
     * @var array<string, list<string>>
     */
    protected const array Aliases = [
        'serial' => ['Serial', 'Serial Number', 'Serial No', 'Serial No.', 'Serial #', 'S.N', 'S.N.', 'S/N', 'SN', 'الرقم التسلسلي', 'السيريال'],
        'category' => ['Item', 'Category', 'Type', 'Device', 'Device Type', 'Item Type', 'الصنف', 'النوع', 'الجهاز'],
        'brand' => ['Brand', 'Make', 'Manufacturer', 'Company', 'الماركة', 'الشركة'],
        'model' => ['Model', 'Model Name', 'Model No', 'الموديل', 'الطراز'],
        'status' => ['Status', 'State', 'الحالة'],
        'condition' => ['Condition', 'الحالة الفنية'],
        'holder' => ['User', 'Holder', 'Custodian', 'Used By', 'Assigned To', 'Employee', 'المستخدم', 'صاحب العهدة', 'العهدة'],
        'old_users' => ['Old Users', 'Old User', 'Previous Users', 'Previous User', 'المستخدمون السابقون'],
        'city' => ['City', 'المدينة'],
        'center' => ['Center', 'Centre', 'المركز'],
        'program' => ['Program', 'Programme', 'Project', 'البرنامج', 'المشروع'],
        'handed_at' => ['Date', 'Handover Date', 'Handed At', 'Delivery Date', 'Date Of Handover', 'تاريخ التسليم', 'التاريخ'],
        'purchased_at' => ['Purchase Date', 'Purchace Date', 'Date Of Purchase', 'تاريخ الشراء'],
        'entered_at' => ['Entry Date', 'Date Of Entry', 'Entered At', 'تاريخ الإدخال'],
        'invoice_number' => ['Invoice', 'Invoice Number', 'Invoice No', 'رقم الفاتورة'],
        'cpu' => ['CPU', 'Processor', 'المعالج'],
        'gpu' => ['GPU', 'Graphics', 'Graphics Card', 'Display Card', 'VGA', 'كرت الشاشة'],
        'ram' => ['RAM', 'Memory', 'الذاكرة'],
        'hdd' => ['HDD', 'Hard Disk', 'Hard Drive', 'القرص الصلب'],
        'ssd' => ['SSD'],
        'buyer' => ['Buyer', 'Buyer Name', 'Sold To', 'المشتري'],
        'price' => ['Price', 'Sale Price', 'Selling Price', 'Sold For', 'السعر', 'سعر البيع'],
        'currency' => ['Currency', 'العملة'],
        'sold_at' => ['Sale Date', 'Sold On', 'Date Sold', 'تاريخ البيع'],
        'notes' => ['Notes', 'Note', 'Note 1', 'Nots', 'Comments', 'Comment', 'Remarks', 'ملاحظات'],
        'notes_more' => ['Note 2', 'Notes 2'],
    ];

    /**
     * Headers every layout knows and does not read: running numbers, the
     * sheet's "checked" ticks (an audit sets `last_verified_at`, not the
     * import) and the spreadsheet's unnamed "Column N" columns.
     */
    protected const array NotRead = ['#', 'i', 'ID', 'F', 'No', 'No.', 'N', 'م', 'ت', 'Checked', 'Visually checked'];

    /**
     * The tabs this layout reads, as the sheet names them. The name is also
     * the assets' `legacy_source`.
     *
     * @return list<string>
     */
    abstract public function tabs(): array;

    /**
     * Canonical field => the header names it may have.
     *
     * @return array<string, list<string>>
     */
    abstract public function columns(): array;

    /**
     * Fields the run cannot do without.
     *
     * @return list<string>
     */
    abstract public function required(): array;

    /**
     * Headers this layout knows and deliberately does not read (a running
     * number, for example).
     *
     * @return list<string>
     */
    public function ignored(): array
    {
        return self::notRead();
    }

    /**
     * Login-like headers that are plain labels in this layout and may be read
     * (CsvReader::open's `keep`). Never a password, PIN or PUK.
     *
     * @return list<string>
     */
    public function keep(): array
    {
        return [];
    }

    /**
     * Extra header words dropped unread like credentials (CsvReader::open's
     * `drop`), for a layout whose columns hold account data.
     *
     * @return list<string>
     */
    public function drop(): array
    {
        return [];
    }

    /**
     * Whether the tab places its assets (a city tab: location, status and
     * holder). Any other tab only adds detail to an asset a city tab has, and
     * places only the assets no city tab lists.
     */
    public function isCityTab(): bool
    {
        return false;
    }

    /**
     * The category group whose words this tab uses ("Camera" is a camera
     * body in a media tab, a security camera in the cameras tab).
     */
    public function categoryGroup(): ?CategoryGroup
    {
        return null;
    }

    /**
     * The category slug of a row whose category cell is empty or missing.
     */
    public function defaultCategory(): ?string
    {
        return null;
    }

    /**
     * Whether every row of the tab records a sale (Extra Laptops).
     */
    public function sellsEveryRow(): bool
    {
        return false;
    }

    /**
     * NotRead plus "Column 1" … "Column 30".
     *
     * @return list<string>
     */
    protected static function notRead(): array
    {
        return [...self::NotRead, ...array_map(fn (int $number): string => "Column {$number}", range(1, 30))];
    }

    /**
     * The shared header names of the given fields.
     *
     * @param  list<string>  $fields
     * @return array<string, list<string>>
     */
    protected static function pick(array $fields): array
    {
        return array_intersect_key(self::Aliases, array_flip($fields));
    }

    /**
     * The tab's name as this profile spells it, or null when the profile
     * does not read that tab.
     */
    public function tabName(string $tab): ?string
    {
        foreach ($this->tabs() as $name) {
            if (self::key($name) === self::key($tab)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * The headers of a file sorted out against this layout: header as written
     * => field for the ones read (the first header of a field wins), the
     * second header of a field, the unknown headers, and the required fields
     * no header gives.
     *
     * @param  list<string>  $headers
     * @return array{fields: array<string, string>, repeated: list<string>, unknown: list<string>, missing: list<string>}
     */
    public function match(array $headers): array
    {
        $aliases = [];

        foreach ($this->columns() as $field => $names) {
            foreach ($names as $name) {
                $aliases[self::key($name)] = $field;
            }
        }

        $ignored = array_map(self::key(...), $this->ignored());
        $fields = [];
        $repeated = [];
        $unknown = [];

        foreach ($headers as $header) {
            $key = self::key($header);
            $field = $aliases[$key] ?? null;

            if ($field === null) {
                if (! in_array($key, $ignored, true)) {
                    $unknown[] = $header;
                }
            } elseif (in_array($field, $fields, true)) {
                $repeated[] = $header;
            } else {
                $fields[$header] = $field;
            }
        }

        return [
            'fields' => $fields,
            'repeated' => $repeated,
            'unknown' => $unknown,
            'missing' => array_values(array_diff($this->required(), $fields)),
        ];
    }

    /**
     * A header or tab name as compared: lower case, every space removed.
     */
    public static function key(string $name): string
    {
        return str_replace(' ', '', CsvReader::key($name));
    }
}
