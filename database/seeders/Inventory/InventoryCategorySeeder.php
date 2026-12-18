<?php

declare(strict_types=1);

namespace Database\Seeders\Inventory;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\Enums\CategoryGroup;

/**
 * The 49 item categories: the 39 starting ones (I03) and the ten the legacy
 * sheet needed (I10, decided by the developer on 2026-12-18), each appended
 * to its group. Query builder only, so it is
 * idempotent and records no activity. It upserts on `slug`: names, group,
 * flags and `sort` follow this list, but `is_active` and `created_at` are
 * never touched, so a category someone switched off stays off, and a row not
 * in the list is never deleted.
 *
 * Run alone with `php artisan db:seed --class="Database\Seeders\Inventory\InventoryCategorySeeder"`.
 */
class InventoryCategorySeeder extends Seeder
{
    public function run(): void
    {
        $now = now();
        $position = 0;
        $rows = [];

        foreach (self::categories() as [$slug, $nameEn, $nameAr, $group, $requiresSerial, $hasSpecs]) {
            $position++;

            $rows[] = [
                'slug' => $slug,
                'name_en' => $nameEn,
                'name_ar' => $nameAr,
                'group' => $group->value,
                'requires_serial' => $requiresSerial,
                'has_specs' => $hasSpecs,
                'is_active' => true,
                'sort' => $position * 10,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('inventory_categories')->upsert(
            $rows,
            ['slug'],
            ['name_en', 'name_ar', 'group', 'requires_serial', 'has_specs', 'sort', 'updated_at'],
        );
    }

    /**
     * Slug, English name, Arabic name, group, requires a serial number, has specs.
     *
     * @return list<array{string, string, string, CategoryGroup, bool, bool}>
     */
    private static function categories(): array
    {
        return [
            // it
            ['laptop', 'Laptop', 'حاسوب محمول', CategoryGroup::It, true, true],
            ['desktop-pc', 'Desktop PC', 'حاسوب مكتبي', CategoryGroup::It, true, true],
            ['all-in-one-pc', 'All-in-One PC', 'حاسوب مدمج (الكل في واحد)', CategoryGroup::It, true, true],
            ['monitor', 'Monitor', 'شاشة', CategoryGroup::It, true, false],
            ['printer', 'Printer', 'طابعة', CategoryGroup::It, true, false],
            ['scanner', 'Scanner', 'ماسح ضوئي', CategoryGroup::It, true, false],
            ['projector', 'Projector', 'جهاز عرض (بروجكتور)', CategoryGroup::It, true, false],
            ['tablet', 'Tablet', 'جهاز لوحي', CategoryGroup::It, true, false],
            ['mobile-phone', 'Mobile Phone', 'هاتف محمول', CategoryGroup::It, true, false],
            ['ups', 'UPS', 'مزوّد طاقة احتياطي (UPS)', CategoryGroup::It, true, false],
            ['external-hard-drive', 'External Hard Drive', 'قرص صلب خارجي', CategoryGroup::It, true, false],
            ['server', 'Server', 'خادم (سيرفر)', CategoryGroup::It, true, true],

            // network
            ['router', 'Router', 'راوتر', CategoryGroup::Network, true, false],
            ['switch', 'Switch', 'سويتش', CategoryGroup::Network, true, false],
            ['access-point', 'Access Point', 'نقطة وصول (Access Point)', CategoryGroup::Network, true, false],
            ['hub', 'Hub', 'موزّع شبكة (Hub)', CategoryGroup::Network, false, false],
            ['modem', 'Modem', 'مودم', CategoryGroup::Network, true, false],
            ['network-cabinet', 'Network Cabinet', 'خزانة شبكة', CategoryGroup::Network, false, false],

            // security
            ['security-camera', 'Security Camera', 'كاميرا مراقبة', CategoryGroup::Security, true, false],
            ['dvr-nvr', 'DVR / NVR', 'مسجّل كاميرات (DVR / NVR)', CategoryGroup::Security, true, false],
            ['fingerprint-device', 'Fingerprint Device', 'جهاز بصمة', CategoryGroup::Security, true, false],

            // media
            ['camera-body', 'Camera Body', 'كاميرا تصوير (جسم)', CategoryGroup::Media, true, false],
            ['lens', 'Lens', 'عدسة', CategoryGroup::Media, true, false],
            ['light', 'Light', 'إضاءة', CategoryGroup::Media, false, false],
            ['microphone', 'Microphone', 'ميكروفون', CategoryGroup::Media, false, false],
            ['audio-recorder', 'Audio Recorder', 'مسجّل صوت', CategoryGroup::Media, true, false],
            ['gimbal', 'Gimbal', 'مثبّت تصوير (جيمبال)', CategoryGroup::Media, true, false],
            ['tripod-stand', 'Tripod / Stand', 'حامل ثلاثي / ستاند', CategoryGroup::Media, false, false],
            ['camera-bag', 'Camera Bag', 'حقيبة كاميرا', CategoryGroup::Media, false, false],
            ['drone', 'Drone', 'طائرة مسيّرة (درون)', CategoryGroup::Media, true, false],
            ['projection-screen', 'Projection Screen', 'شاشة عرض (رول أب)', CategoryGroup::Media, false, false],

            // accessory
            ['keyboard', 'Keyboard', 'لوحة مفاتيح', CategoryGroup::Accessory, false, false],
            ['mouse', 'Mouse', 'فأرة (ماوس)', CategoryGroup::Accessory, false, false],
            ['headset', 'Headset', 'سماعة رأس', CategoryGroup::Accessory, false, false],
            ['webcam', 'Webcam', 'كاميرا ويب', CategoryGroup::Accessory, false, false],
            ['speaker', 'Speaker', 'مكبّر صوت', CategoryGroup::Accessory, false, false],
            ['charger-adapter', 'Charger / Adapter', 'شاحن / محوّل', CategoryGroup::Accessory, false, false],
            ['docking-station', 'Docking Station', 'قاعدة توصيل (Docking Station)', CategoryGroup::Accessory, false, false],
            ['flash-drive', 'Flash Drive', 'ذاكرة فلاش (USB)', CategoryGroup::Accessory, false, false],
            ['laptop-bag', 'Laptop Bag', 'حقيبة حاسوب محمول', CategoryGroup::Accessory, false, false],
            ['cooling-pad', 'Cooling Pad', 'قاعدة تبريد', CategoryGroup::Accessory, false, false],
            ['power-supply', 'Power Supply', 'مزوّد طاقة', CategoryGroup::Accessory, false, false],
            ['presenter-pointer', 'Presenter Pointer', 'مؤشّر عرض', CategoryGroup::Accessory, false, false],
            ['power-bank', 'Power Bank', 'بطارية محمولة (باور بانك)', CategoryGroup::Accessory, false, false],
            ['battery', 'Battery', 'بطارية', CategoryGroup::Accessory, false, false],
            ['memory-card', 'Memory Card', 'بطاقة ذاكرة', CategoryGroup::Accessory, false, false],
            ['lens-filter', 'Lens Filter', 'فلتر عدسة', CategoryGroup::Accessory, false, false],
            ['card-reader', 'Card Reader', 'قارئ بطاقات', CategoryGroup::Accessory, false, false],

            // other
            ['other', 'Other', 'أخرى', CategoryGroup::Other, false, false],
        ];
    }
}
