<?php

declare(strict_types=1);

namespace Modules\Inventory\Support;

use Illuminate\Support\Facades\DB;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;

/**
 * Asset tags `{CITY}-{PROGRAM}-{0001}` (D4, contracts §5): one sequence per
 * city and program in `inventory_tag_sequences`, GEN for an asset without a
 * program. The city part is `cities.slug`, the 3-letter code (ALP), not
 * `cities.code`, the number printed on digital IDs; the program part is
 * `programs.code`. A tag never changes, so a missing code is refused rather
 * than replaced by GEN.
 *
 * The number is allocated under row locks: the city row first (it serialises
 * the first allocation of a pair, which a unique index cannot do for a NULL
 * program), then the sequence row. A number whose tag already exists on an
 * asset, trashed ones included, is skipped; the unique index on `asset_tag`
 * stays the last guard.
 */
final class AssetTagGenerator
{
    public const int MAX_LENGTH = 32;

    public const string NO_PROGRAM = 'GEN';

    public function next(City $city, ?Program $program): string
    {
        $prefix = $this->prefix($city, $program);

        return DB::transaction(function () use ($city, $program, $prefix): string {
            DB::table('cities')->where('id', $city->id)->lockForUpdate()->value('id');

            $sequence = DB::table('inventory_tag_sequences')
                ->where('city_id', $city->id)
                ->where('program_id', $program?->id)
                ->lockForUpdate()
                ->first(['id', 'last_number']);

            $sequenceId = $sequence === null
                ? DB::table('inventory_tag_sequences')->insertGetId([
                    'city_id' => $city->id,
                    'program_id' => $program?->id,
                    'last_number' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ])
                : (int) $sequence->id;

            $number = $sequence === null ? 0 : (int) $sequence->last_number;

            do {
                $number++;
                $tag = $prefix.str_pad((string) $number, 4, '0', STR_PAD_LEFT);
            } while (Asset::withTrashed()->where('asset_tag', $tag)->exists());

            if (mb_strlen($tag) > self::MAX_LENGTH) {
                throw InvalidAssetState::tagTooLong();
            }

            DB::table('inventory_tag_sequences')->where('id', $sequenceId)->update(['last_number' => $number, 'updated_at' => now()]);

            return $tag;
        });
    }

    /**
     * `{CITY}-{PROGRAM}-`, refused when a code is missing or the shortest
     * possible tag would already be too long.
     */
    private function prefix(City $city, ?Program $program): string
    {
        $cityCode = self::code($city->slug);

        if ($cityCode === '') {
            throw InvalidAssetState::cityWithoutCode();
        }

        $programCode = self::NO_PROGRAM;

        if ($program !== null) {
            $programCode = self::code($program->code);

            if ($programCode === '') {
                throw InvalidAssetState::programWithoutCode();
            }
        }

        $prefix = $cityCode.'-'.$programCode.'-';

        if (mb_strlen($prefix) + 4 > self::MAX_LENGTH) {
            throw InvalidAssetState::tagTooLong();
        }

        return $prefix;
    }

    /**
     * Upper-cased, with everything but A-Z and 0-9 removed.
     */
    private static function code(?string $value): string
    {
        return (string) preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $value));
    }
}
