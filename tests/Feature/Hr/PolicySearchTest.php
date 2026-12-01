<?php

use App\Support\Modules\ModuleRegistry;
use Livewire\Livewire;
use Modules\Core\Models\User;
use Modules\Hr\Models\PolicyDocument;
use Modules\Hr\Support\Policies\Highlight;
use Modules\Hr\Support\Policies\PolicyLibrary;
use Modules\Hr\Support\Search\PolicySearchSource;
use Modules\Hr\Support\Settings\HrAccess;
use Spatie\Permission\Models\Permission;

/*
| The policies by what they say: the passage that answers the typed words
| appears under the policy's title, for every employee, and opens the
| policy's page at that passage with the words marked.
*/

beforeEach(function () {
    HrAccess::flush();

    $this->security = PolicyDocument::query()->create([
        'title' => 'سياسة الأمن المعلوماتي',
        'read_status' => PolicyDocument::READY,
        'content' => "تُحفظ كلمات المرور في مكان آمن ولا تُشارك مع أحد.\nيُمنع نقل الأجهزة الإلكترونية خارج مقر العمل إلا بموافقة خطية من المدير المباشر.\nيجب تسجيل كل جهاز في سجل الأصول.",
    ]);

    $this->finance = PolicyDocument::query()->create([
        'title' => 'السياسة المالية',
        'read_status' => PolicyDocument::READY,
        'content' => "تُصرف النفقات بعد موافقة المحاسب المسؤول.\nتُرفق الفواتير الأصلية بكل طلب صرف.",
    ]);

    PolicyDocument::query()->create(['title' => 'Leave policy', 'read_status' => PolicyDocument::READY, 'content' => 'Annual leave is requested through the system and approved by the direct manager.']);
    $this->empty = PolicyDocument::query()->create(['title' => 'Empty draft', 'read_status' => PolicyDocument::READY, 'content' => null]);

    $this->employee = User::factory()->create();
});

test('a typed sentence finds the passage that answers it', function () {
    $hits = app(PolicyLibrary::class)->search('بدي سياسة نقل الكترونيات');

    expect($hits)->toHaveCount(1)
        ->and($hits[0]['id'])->toBe($this->security->id)
        ->and($hits[0]['position'])->toBe(0)
        ->and($hits[0]['snippet'])->toContain('نقل الأجهزة الإلكترونية')
        ->and($hits[0]['snippet'])->not->toContain('كلمات المرور');
});

test('accounting and english are found too and unknown words find nothing', function () {
    $library = app(PolicyLibrary::class);

    expect($library->search('الفواتير الأصلية')[0]['id'])->toBe($this->finance->id)
        ->and($library->search('المحاسب')[0]['id'])->toBe($this->finance->id)
        ->and($library->search('annual leaves')[0]['title'])->toBe('Leave policy')
        ->and($library->search('زرافة فضائية'))->toBe([])
        ->and($library->search('ا'))->toBe([]);
});

test('every employee finds the policies in Ask, each row opening the passage', function () {
    expect(array_map(get_class(...), app(ModuleRegistry::class)->searchSources()))->toContain(PolicySearchSource::class);

    $source = app(PolicySearchSource::class);
    $rows = $source->search($this->employee, 'نقل الكترونيات', 5);

    expect($source->allows($this->employee))->toBeTrue()
        ->and($rows)->toHaveCount(1)
        ->and($rows[0]['title'])->toBe('سياسة الأمن المعلوماتي')
        ->and($rows[0]['context'])->toContain('الأجهزة')
        ->and($rows[0]['href'])->toBe(route('hr.policies.show', ['document' => $this->security->id, 'q' => 'نقل الكترونيات', 'p' => 0]))
        ->and($source->search($this->employee, 'ن', 5))->toBe([]);
});

test('the policy page marks the words and points at the passage', function () {
    $this->actingAs($this->employee)
        ->get(route('hr.policies.show', ['document' => $this->security->id, 'q' => 'نقل الكترونيات', 'p' => 0]))
        ->assertOk()
        ->assertSee('سياسة الأمن المعلوماتي')
        ->assertSee('<mark class="policy-mark">نقل</mark>', false)
        ->assertSee('<mark class="policy-mark">الإلكترونية</mark>', false)
        ->assertSee('id="policy-passage-0"', false);
});

test('a policy without text or a missing one is not found', function () {
    $this->actingAs($this->employee)->get(route('hr.policies.show', $this->empty->id))->assertNotFound();
    $this->actingAs($this->employee)->get(route('hr.policies.show', 99999))->assertNotFound();
});

test('the list page searches and lists only readable policies, for hr', function () {
    $hr = User::factory()->role('HR-ALP')->create();
    $hr->givePermissionTo(Permission::findOrCreate('employees.update', 'web'));

    $this->actingAs($hr->fresh())->get(route('hr.policies.index'))
        ->assertOk()
        ->assertSee('السياسة المالية')
        ->assertDontSee('Empty draft');

    Livewire::actingAs($hr->fresh())->test('hr::policies.index')
        ->set('q', 'نقل الكترونيات')
        ->assertSeeHtml('data-test="policy-hit"')
        ->assertSee('الأجهزة')
        ->set('q', 'زرافة فضائية')
        ->assertDontSeeHtml('data-test="policy-hit"');

    $this->actingAs($this->employee)->get(route('hr.policies.index'))->assertForbidden();
});

test('highlight escapes the text and matches spelling variants', function () {
    $html = Highlight::html('<b>الإلكترونيّة</b> & الألكترونية', ['الكترونيه']);

    expect($html)->not->toContain('<b>')
        ->and(substr_count($html, '<mark'))->toBe(2)
        ->and($html)->toContain('&lt;b&gt;')
        ->and(Highlight::html('a & b', []))->toBe('a &amp; b');
});
