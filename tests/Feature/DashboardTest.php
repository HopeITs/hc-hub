<?php

use App\Support\Desk\Panels;
use App\Support\Home\HomeLayout;
use Livewire\Livewire;
use Modules\Core\Models\User;
use Modules\Tracking\Enums\ArStatus;
use Modules\Tracking\Enums\Currency;
use Modules\Tracking\Enums\ProposalStatus;
use Modules\Tracking\Enums\TaskStatus;
use Modules\Tracking\Models\DonorProposal;
use Modules\Tracking\Models\Proposal;
use Modules\Tracking\Models\ProposalReviewer;
use Modules\Tracking\Models\Risk;
use Modules\Tracking\Models\Task;
use Modules\Tracking\Models\TransfersTracking;

beforeEach(function () {
    $this->travelTo('2026-09-15 09:00:00');
});

test('guests are redirected to the login page', function () {
    $response = $this->get(route('dashboard'));
    $response->assertRedirect(route('login'));
});

test('the home page is the home grid: greeting, the role layout as tiles and Add', function () {
    $this->actingAs(User::factory()->role('General Manager')->create())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-desk-hello', false)
        ->assertDontSee('data-desk-hello-figures', false)
        ->assertDontSee('data-key="glance"', false)
        ->assertDontSee('data-key="flow"', false)
        ->assertSeeHtml('x-ref="add"')
        ->assertDontSee('data-desk-customize-trigger', false);
});

test('the greeting says where the viewer works, as on the hc-hr home, and nothing for an account without a contract', function () {
    $me = userWithRole('Team Member', insertHrEmployee(firstNameEn: 'Rana'));
    insertHrContract($me->employee_id, insertHrPosition(insertHrDepartment('Media'), titleEn: 'Media Officer'));

    $this->actingAs($me)->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-desk-position', false)
        ->assertSee('Media Officer');

    $this->actingAs(User::factory()->role('Team Member')->create())->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('data-desk-position', false);
});

test('the greeting row leaves the time to its tile and carries the late strip, as on the hc-hr home', function () {
    $this->actingAs(User::factory()->role('General Manager')->create())->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('data-hello-clock', false)
        ->assertSeeLivewire('desk.late-alert');
});

test('the late strip counts the decisions past their wait and stays away when none is late', function () {
    $employeeId = insertHrEmployee(firstNameEn: 'Lina');
    $reviewer = userWithRole('Team Member', $employeeId);
    $review = ProposalReviewer::factory()->create(['employee_id' => $employeeId, 'proposal_id' => Proposal::factory()->create(['status' => ProposalStatus::ConceptNoteReview])->id]);

    Livewire::actingAs($reviewer)->test('desk.late-alert')->assertDontSee('data-desk-late-alert', false);

    $review->forceFill(['created_at' => now()->subDays(10)])->saveQuietly();

    Livewire::actingAs($reviewer)->test('desk.late-alert')
        ->assertSee('data-desk-late-alert="1"', false)
        ->assertSee(trans_choice('desk.hello.late', 1, ['count' => 1]));
});

test('Add has nothing left to offer once every tile the viewer may have is on the home screen', function () {
    $user = User::factory()->role('General Manager')->create();
    $home = app(HomeLayout::class);
    $home->store($user, array_map(fn (array $item): array => ['hidden' => false] + $item, $home->defaults($user)));

    preg_match('/data-home="([^"]*)"/', $this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent(), $match);
    $layout = json_decode(html_entity_decode($match[1], ENT_QUOTES), true)['layout'];

    // Add lists the hidden tiles only (home-screen.js addable()), so its button is disabled.
    expect($layout)->not->toBeEmpty()
        ->and(array_filter(array_column($layout, 'hidden')))->toBe([])
        ->and(array_column($layout, 'key'))->toEqualCanonicalizing(array_keys(app(Panels::class)->availableTo($user)));
});

test('the copyright sentence shows on the login page only', function () {
    $notice = __('authentication.copyright_notice', ['year' => now()->year]);

    $this->get(route('login'))->assertOk()->assertSeeText($notice);
    $this->get(route('password.request'))->assertOk()->assertDontSeeText($notice);
    $this->get('/no-such-page')->assertNotFound()->assertDontSeeText($notice);

    // Desk pages keep the closing line the chat bar rests on, without the sentence.
    $this->actingAs(User::factory()->role('General Manager')->create())
        ->get(route('tasks.index'))
        ->assertOk()
        ->assertSee('data-desk-footer', false)
        ->assertDontSeeText($notice);
});

test('an empty portfolio renders the empty lines of the work panels', function () {
    $user = User::factory()->role('General Manager')->create();

    Livewire::actingAs($user)->test('desk.panels.needs', ['size' => 'L'])->assertSee(__('desk-cards.deck.done_title'));
    Livewire::actingAs($user)->test('desk.panels.coming', ['size' => 'M'])->assertSee(__('desk.panel.coming.empty'));
});

test('needs you leaves late work and materialised risks to other cards', function () {
    $task = Task::factory()->create(['title' => 'Submit the water survey', 'due_date' => '2026-09-10']);
    Task::factory()->create(['title' => 'Finished task', 'due_date' => '2026-09-01', 'status' => TaskStatus::Done]);
    Task::factory()->create(['title' => 'Future task', 'due_date' => '2026-11-20']);
    Risk::factory()->happened()->create(['name' => 'Road closure']);

    Livewire::actingAs(User::factory()->role('General Manager')->create())
        ->test('desk.panels.needs', ['size' => 'L'])
        ->assertDontSee('Submit the water survey')
        ->assertDontSee(route('tasks.show', $task), false)
        ->assertDontSee('Road closure');
});

test('late transfers stay off needs you', function () {
    TransfersTracking::factory()->create([
        'payment_amount' => 25000,
        'amount_transfered_currency' => Currency::Eur->value,
        'scheduled_date' => '2026-09-05',
    ]);

    Livewire::actingAs(User::factory()->role('General Manager')->create())
        ->test('desk.panels.needs', ['size' => 'L'])
        ->assertDontSee('25,000 EUR from');
});

test('the attention queue keeps room for materialised risks when late work fills it', function () {
    Task::factory(9)->create(['due_date' => '2026-09-01']);
    Risk::factory()->happened()->create(['name' => 'Road closure']);

    $items = Livewire::actingAs(User::factory()->role('General Manager')->create())
        ->test('desk.panels.glance', ['size' => 'XL'])
        ->instance()
        ->attentionItems;

    expect($items->whereNotNull('allRank'))->toHaveCount(8)
        ->and($items->firstWhere('title', 'Road closure')['allRank'])->toBe(7);
});

test('funding position keeps each currency on its own line, in full figures', function () {
    $dollarAgreement = DonorProposal::factory()->create(['budget' => 1000000, 'currency' => Currency::Usd]);
    DonorProposal::factory()->create(['budget' => 400000, 'currency' => Currency::Eur]);
    TransfersTracking::factory()->received()->create([
        'donor_proposal_id' => $dollarAgreement->id,
        'payment_amount' => 250000,
        'amount_received' => 250000,
        'amount_received_currency' => Currency::Usd->value,
        'scheduled_date' => '2026-06-01',
    ]);

    $component = Livewire::actingAs(User::factory()->role('General Manager')->create())->test('desk.panels.money', ['size' => 'L']);

    $lines = $component->instance()->fundingPosition->keyBy('currency');

    expect($lines->keys()->all())->toBe(['EUR', 'USD'])
        ->and($lines['USD']['committed'])->toBe(1000000.0)
        ->and($lines['USD']['share'])->toBe(24)
        ->and($lines['EUR']['committed'])->toBe(400000.0)
        ->and($lines['EUR']['received'])->toBe(0.0);

    $component->assertDontSee('1.4M')->assertSee('$1,000,000')->assertSee('€400,000');
});

test('pending transfers are not counted as money received', function () {
    TransfersTracking::factory()->create([
        'payment_amount' => 90000,
        'amount_received' => 90000,
        'net_amount_received' => 90000,
        'scheduled_date' => '2026-10-01',
        'ar_status' => ArStatus::Pending,
    ]);

    $lines = Livewire::actingAs(User::factory()->role('General Manager')->create())
        ->test('desk.panels.money', ['size' => 'L'])
        ->instance()
        ->fundingPosition;

    expect($lines->sum('received'))->toBe(0.0);
});

test('the proposal pipeline counts every status and its status dropdown filters the list', function () {
    Proposal::factory()->create(['name' => 'Winter shelter appeal', 'status' => ProposalStatus::Submitted]);
    Proposal::factory()->create(['name' => 'Closed appeal', 'status' => ProposalStatus::Rejected]);

    $panel = Livewire::actingAs(User::factory()->role('General Manager')->create())->test('desk.panels.pipeline', ['size' => 'L']);

    expect($panel->instance()->counts['submitted'])->toBe(1)
        ->and($panel->instance()->counts['rejected'])->toBe(1);

    $panel->set('status', 'submitted')
        ->assertSee('Winter shelter appeal')
        ->assertDontSee('Closed appeal');
});
