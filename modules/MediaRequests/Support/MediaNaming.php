<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Support;

use Carbon\CarbonInterface;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\MediaRequests\Models\MediaRequest;

/**
 * Names follow the archive convention, e.g. 002MP_ALP_Certificate_V3_03212026:
 * program code + slug, city slug, what was made, version, MMDDYYYY.
 *
 * The request name is that prefix plus a short name the requester types. The
 * archive name is set at delivery from the prefix and the version. The item
 * codes are read from media-requests.naming.
 */
final class MediaNaming
{
    /**
     * The short code of what is being made.
     *
     * @param  array<string, mixed>  $answers  the request form's answers
     */
    public function itemCode(string $service, string $type, array $answers = []): string
    {
        $naming = (array) config('media-requests.naming', []);
        $fixed = $naming['service_codes'][$service] ?? null;

        if (is_string($fixed)) {
            return $fixed;
        }

        $default = (string) ($naming['default_code'] ?? 'Design');
        $rule = $naming[$type] ?? null;

        if (is_string($rule)) {
            return $rule;
        }

        if (! is_array($rule)) {
            return $default;
        }

        $answer = $answers[$rule['by'] ?? ''] ?? null;

        $variant = is_string($answer) ? ($rule['variants'][$answer] ?? null) : null;

        if (is_array($variant)) {
            [$key, $value, $then, $otherwise] = $variant;

            return ($answers[$key] ?? null) === $value ? $then : $otherwise;
        }

        return (string) ($rule['codes'][$answer] ?? $rule['default'] ?? $default);
    }

    /**
     * The program's code and slug joined with no spaces, "___" when unknown.
     */
    public function programCode(?Program $program): string
    {
        if ($program === null) {
            return '___';
        }

        return preg_replace('/\s+/', '', trim((string) $program->code).trim($program->slug)) ?: '___';
    }

    public function prefix(?Program $program, ?City $city, string $itemCode): string
    {
        return $this->programCode($program).'_'.($city !== null && trim($city->slug) !== '' ? trim($city->slug) : '___').'_'.$itemCode;
    }

    public function requestPrefix(MediaRequest $request): string
    {
        $request->loadMissing(['program', 'city']);

        return $this->prefix($request->program, $request->city, $request->item_code);
    }

    /**
     * What lists show for a request.
     */
    public function displayName(MediaRequest $request): string
    {
        if ($request->isPack()) {
            return 'HC_PACK · '.$request->title;
        }

        $title = trim($request->title);

        return $this->requestPrefix($request).($title !== '' ? '_'.$title : '');
    }

    /**
     * The archive name set at delivery: prefix, next version, MMDDYYYY.
     */
    public function archiveName(MediaRequest $request, ?CarbonInterface $at = null): string
    {
        $at ??= now();

        return $this->requestPrefix($request).'_V'.($request->revisions + 1).'_'.$at->format('mdY');
    }
}
