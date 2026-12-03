<?php

use Carbon\CarbonImmutable;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\MediaFolders;
use Modules\MediaRequests\Support\MediaNaming;

/*
| Archive naming and the request folder, read from media-requests.naming and
| media-requests.files.root (M06).
*/

it('names what is being made from the service, type and answers', function (string $service, string $type, array $answers, string $code): void {
    expect((new MediaNaming)->itemCode($service, $type, $answers))->toBe($code);
})->with([
    'pack' => ['000', 'pack', [], 'HCPACK'],
    'photos' => ['002', 'shoot', [], 'Photos'],
    'video' => ['003', 'shoot', [], 'Video'],
    'linkedin' => ['004', 'post', [], 'LNKDN'],
    'social' => ['001', 'new', ['format' => 'social'], 'SocialMedia'],
    'certificate' => ['001', 'new', ['format' => 'cert'], 'Certificate'],
    'brochure' => ['001', 'new', ['format' => 'brochure'], 'Brochure'],
    'flyer' => ['001', 'new', ['format' => 'brochure', 'brochureType' => 'flyer'], 'Flyer'],
    'rollup' => ['001', 'new', ['format' => 'rollup'], 'Rollup'],
    'custom rollup' => ['001', 'new', ['format' => 'rollup', 'rollupSize' => 'custom'], 'Banner'],
    'unknown format' => ['001', 'new', ['format' => 'zzz'], 'Design'],
    'edit' => ['001', 'edit', [], 'Edit'],
    'print' => ['001', 'print', ['printItem' => 'card'], 'Card'],
    'print default' => ['001', 'print', [], 'Print'],
    'production' => ['001', 'production', ['kind' => 'plexi'], 'Plexi'],
    'unknown type' => ['001', 'other', [], 'Design'],
]);

it('builds the prefix, display name and archive name', function (): void {
    $program = Program::factory()->create(['code' => '002', 'slug' => 'MP']);
    $city = City::factory()->create(['slug' => 'ALP']);
    $request = MediaRequest::factory()->make(['title' => 'Annual', 'item_code' => 'Certificate', 'revisions' => 2, 'service' => '001']);
    $request->setRelation('program', $program)->setRelation('city', $city);
    $naming = new MediaNaming;

    expect($naming->programCode($program))->toBe('002MP')
        ->and($naming->programCode(null))->toBe('___')
        ->and($naming->requestPrefix($request))->toBe('002MP_ALP_Certificate')
        ->and($naming->displayName($request))->toBe('002MP_ALP_Certificate_Annual')
        ->and($naming->archiveName($request, CarbonImmutable::parse('2026-03-21')))->toBe('002MP_ALP_Certificate_V3_03212026')
        ->and($naming->prefix(null, null, 'Edit'))->toBe('___'.'_'.'___'.'_Edit');

    $pack = MediaRequest::factory()->make(['service' => '000', 'title' => 'Logo']);
    expect($naming->displayName($pack))->toBe('HC_PACK · Logo');
});

it('builds a safe folder from program, city and reference', function (): void {
    config(['media-requests.files.root' => 'media-requests']);

    expect(MediaFolders::directory('001', 'HC', '001', 'ALP', 'MR-001-26-0005', 9))->toBe('media-requests/001_HC/001_ALP/MR-001-26-0005')
        ->and(MediaFolders::directory(null, null, null, null, null, 9))->toBe('media-requests/000_NONE/000_NONE/request-9')
        ->and(MediaFolders::directory('0 1', 'H/C', '', 'Al ep', '../x', 1))->toBe('media-requests/0_1_H_C/Al_ep/x');
});
