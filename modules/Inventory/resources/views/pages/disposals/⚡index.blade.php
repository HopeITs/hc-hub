<?php

use App\Enums\FileType;
use App\Rules\SecureUpload;
use Flux\Flux;
use App\Models\Media;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Actions\Disposals\DecideDisposal;
use Modules\Inventory\Actions\Disposals\RequestDisposal;
use Modules\Inventory\Enums\DisposalStatus;
use Modules\Inventory\Enums\DisposalType;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Disposal;
use Modules\Inventory\Support\DisposalFiles;

/*
 * Disposals and sales (I13): the requests to take an asset out of the register
 * that the viewer may see (Disposal::visibleTo), in two tabs, Pending and
 * Decided. One dialog opens a request by id: it shows the request and its
 * documents, lets an approver approve or reject (DecideDisposal) and lets the
 * requester add or remove documents while it is pending (DisposalFiles). A
 * second dialog files a new request for the asset named in `?request=<id>`
 * (the asset page links here); it is opened on the server only, for an asset
 * the viewer may see and request a disposal for. Every id the browser sends
 * is looked up again through visibleTo and authorized: a forged id is a 404
 * or 403. The price is read only for a viewer who passes `viewPrice`.
 */
new #[Layout('layouts::desk'), Title('inventory.disposals.title')] class extends Component
{
    use WithFileUploads;
    use WithPagination;

    private const TABS = ['pending', 'decided'];

    #[Url(except: 'pending')]
    public string $tab = 'pending';

    /** The asset the page was linked to (`?request=`): only an invitation, checked on the server. */
    #[Url(as: 'request', except: '')]
    public string $requestLink = '';

    public bool $showRequestModal = false;

    #[Locked]
    public ?int $requestAssetId = null;

    /** @var array<string, string> */
    public array $form = [];

    public bool $showReviewModal = false;

    #[Locked]
    public ?int $reviewingId = null;

    public string $note = '';

    /** The documents chosen in the request dialog (Livewire temporary uploads). */
    public array $documents = [];

    /** The document chosen in the review dialog (a Livewire temporary upload). */
    public $reviewUpload = null;

    public function mount(): void
    {
        Gate::authorize('viewAny', Disposal::class);

        $this->normaliseTab();
        $this->resetRequestForm();

        if ($this->requestLink !== '') {
            $this->openRequestFor((int) $this->requestLink);
        }
    }

    public function updatedTab(): void
    {
        $this->normaliseTab();
        $this->resetPage();
    }

    /**
     * @return LengthAwarePaginator<int, Disposal>
     */
    #[Computed]
    public function disposals(): LengthAwarePaginator
    {
        $statuses = $this->tab === 'decided' ? [DisposalStatus::Approved, DisposalStatus::Rejected] : [DisposalStatus::Pending];

        return Disposal::query()
            ->visibleTo(Auth::user())
            ->whereIn('status', array_map(fn (DisposalStatus $status): string => $status->value, $statuses))
            ->with('asset:id,asset_tag,city_id,holder_type,employee_id')
            ->orderByDesc('id')
            ->paginate(25);
    }

    /**
     * The price of each listed sale the viewer may see, by disposal id.
     *
     * @return array<int, array{amount: string, currency: string|null}>
     */
    #[Computed]
    public function prices(): array
    {
        $user = Auth::user();
        $prices = [];

        foreach ($this->disposals as $disposal) {
            $price = $disposal->priceFor($user);

            if ($price !== null) {
                $prices[$disposal->id] = $price;
            }
        }

        return $prices;
    }

    /**
     * Who asked, in one query for the whole page.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function userNames(): array
    {
        return $this->namesOf($this->disposals->pluck('requested_by')->all());
    }

    /**
     * The tab labels with the number of requests each holds.
     *
     * @return list<array{key: string, label: string, test: string, count: int}>
     */
    #[Computed]
    public function tabs(): array
    {
        $counts = Disposal::query()->visibleTo(Auth::user())->toBase()
            ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $pending = (int) ($counts[DisposalStatus::Pending->value] ?? 0);
        $decided = (int) ($counts[DisposalStatus::Approved->value] ?? 0) + (int) ($counts[DisposalStatus::Rejected->value] ?? 0);

        return [
            ['key' => 'pending', 'label' => __('inventory.disposals.tabs.pending'), 'test' => 'disposals-tab-pending', 'count' => $pending],
            ['key' => 'decided', 'label' => __('inventory.disposals.tabs.decided'), 'test' => 'disposals-tab-decided', 'count' => $decided],
        ];
    }

    /**
     * The request the dialog is open on, looked up again through the scope.
     */
    #[Computed]
    public function current(): ?Disposal
    {
        if ($this->reviewingId === null) {
            return null;
        }

        return $this->findVisible($this->reviewingId);
    }

    /**
     * The names the open request shows: who asked and who decided.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function currentNames(): array
    {
        $disposal = $this->current;

        return $disposal === null ? [] : $this->namesOf([$disposal->requested_by, $disposal->decided_by]);
    }

    /**
     * @return Collection<int, Media>
     */
    #[Computed]
    public function reviewDocuments(): Collection
    {
        return $this->current?->files()->get() ?? new Collection;
    }

    /**
     * The asset a new request is about: in the viewer's scope and one they may request a disposal for.
     */
    #[Computed]
    public function requestTarget(): ?Asset
    {
        if ($this->requestAssetId === null) {
            return null;
        }

        $asset = Asset::query()->visibleTo(Auth::user())->findOrFail($this->requestAssetId);

        Gate::authorize('requestDisposal', $asset);

        return $asset;
    }

    /**
     * @return list<string>
     */
    #[Computed]
    public function currencyOptions(): array
    {
        return Asset::CURRENCIES;
    }

    public function openReview(int $disposalId): void
    {
        $disposal = $this->findVisible($disposalId);

        $this->resetValidation();
        $this->reset('note', 'reviewUpload');
        $this->reviewingId = $disposal->id;
        unset($this->current, $this->reviewDocuments, $this->currentNames);
        $this->showReviewModal = true;
    }

    public function closeReview(): void
    {
        $this->showReviewModal = false;
        $this->reviewingId = null;
        $this->reset('note', 'reviewUpload');
        $this->resetValidation();
        unset($this->current, $this->reviewDocuments, $this->currentNames);
    }

    public function approve(int $disposalId): void
    {
        $this->decide($disposalId, true);
    }

    public function reject(int $disposalId): void
    {
        $this->decide($disposalId, false);
    }

    /**
     * Add the chosen file to the open request (while it is pending).
     */
    public function attachDocument(): void
    {
        $disposal = $this->openOrFail();

        Gate::authorize('attachFile', $disposal);

        $types = implode(',', FileType::values());

        $this->validate(
            ['reviewUpload' => ['required', 'bail', 'file', 'max:5120', 'mimes:'.$types, 'extensions:'.$types, new SecureUpload]],
            ['reviewUpload.required' => __('inventory.disposals.files.validation.required')],
            ['reviewUpload' => __('inventory.disposals.files.file')],
        );

        try {
            app(DisposalFiles::class)->attach($disposal, Auth::user(), $this->reviewUpload);
        } catch (InvalidAssetState $refused) {
            $this->addError('reviewUpload', $refused->getMessage());

            return;
        }

        $this->reset('reviewUpload');
        unset($this->reviewDocuments);

        Flux::toast(variant: 'success', text: __('inventory.disposals.toasts.file_added'));
    }

    /**
     * Remove one document of the open request; a media id of another record is a 404.
     */
    public function removeDocument(int $mediaId): void
    {
        $disposal = $this->openOrFail();

        Gate::authorize('attachFile', $disposal);

        try {
            app(DisposalFiles::class)->remove($disposal, Auth::user(), $mediaId);
        } catch (InvalidAssetState $refused) {
            $this->addError('reviewUpload', $refused->getMessage());

            return;
        }

        unset($this->reviewDocuments);

        Flux::toast(variant: 'success', text: __('inventory.disposals.toasts.file_removed'));
    }

    public function closeRequest(): void
    {
        $this->showRequestModal = false;
        $this->requestAssetId = null;
        $this->requestLink = '';
        $this->resetRequestForm();
        unset($this->requestTarget);
    }

    /**
     * File the request through RequestDisposal, then attach the optional
     * document. A refusal of the Action lands on the field it is about.
     */
    public function submitRequest(): void
    {
        $asset = $this->requestTarget;

        abort_if($asset === null, 404);

        $type = DisposalType::tryFrom($this->form['type'] ?? '');

        if ($type === null) {
            $this->addError('form.type', __('inventory.disposals.validation.type'));

            return;
        }

        $sale = $type === DisposalType::Sold;
        $kind = $this->form['buyer_kind'] ?? '';

        if ($sale && ! in_array($kind, ['employee', 'name'], true)) {
            $this->addError('form.buyer_kind', __('inventory.disposals.validation.buyer_kind'));

            return;
        }

        $this->validateDocuments();

        $data = ['reason' => $this->form['reason'] ?? ''];

        if ($sale) {
            $data += [
                'price' => $this->form['price'] ?? '',
                'currency' => $this->form['currency'] ?? '',
                'buyer_employee_id' => $kind === 'employee' ? ($this->form['buyer_employee_id'] ?? '') : null,
                'buyer_name' => $kind === 'name' ? ($this->form['buyer_name'] ?? '') : null,
            ];
        }

        try {
            $disposal = app(RequestDisposal::class)->handle($asset, $type, $data);
        } catch (InvalidAssetState $refused) {
            $this->addError($this->fieldOf($refused), $refused->getMessage());

            return;
        }

        foreach (array_filter($this->documents) as $document) {
            try {
                app(DisposalFiles::class)->attach($disposal, Auth::user(), $document);
            } catch (InvalidAssetState $refused) {
                Flux::toast(variant: 'danger', text: $refused->getMessage());
            }
        }

        Flux::toast(variant: 'success', text: __('inventory.disposals.toasts.requested'));

        $this->closeRequest();
        $this->tab = 'pending';
        $this->resetPage();
        unset($this->disposals, $this->tabs, $this->prices, $this->userNames);
    }

    /**
     * Approve or reject the open request. Rejecting needs a note.
     */
    protected function decide(int $disposalId, bool $approve): void
    {
        $disposal = $this->findVisible($disposalId);

        Gate::authorize('approve', $disposal);

        if (! $approve && trim($this->note) === '') {
            $this->addError('note', __('inventory.disposals.decide.note_required'));

            return;
        }

        try {
            app(DecideDisposal::class)->handle($disposal, $approve, $this->note);
        } catch (InvalidAssetState $refused) {
            $this->addError('decide', $refused->getMessage());

            return;
        }

        Flux::toast(variant: 'success', text: __($approve ? 'inventory.disposals.toasts.approved' : 'inventory.disposals.toasts.rejected'));

        $this->closeReview();
        unset($this->disposals, $this->tabs, $this->prices, $this->userNames);
    }

    /**
     * Open the request dialog for the asset a link named, if the viewer may
     * file one. Anything else (an unknown or out-of-scope id, an asset that
     * cannot leave the register, a viewer without the right) opens nothing and
     * says nothing about the asset.
     */
    protected function openRequestFor(int $assetId): void
    {
        $asset = Asset::query()->visibleTo(Auth::user())->find($assetId);

        if ($asset === null || Gate::denies('requestDisposal', $asset) || ! in_array($asset->status, Disposal::REQUESTABLE_STATUSES, true) || $asset->isOnOpenTransfer()) {
            $this->requestLink = '';
            Flux::toast(variant: 'danger', text: __('inventory.disposals.request.unavailable'));

            return;
        }

        $this->requestAssetId = $asset->id;
        $this->resetRequestForm();
        $this->showRequestModal = true;
    }

    /**
     * The request the dialog is open on, authorized to be seen; 404 when none is open.
     */
    protected function openOrFail(): Disposal
    {
        $disposal = $this->current;

        abort_if($disposal === null, 404);

        return $disposal;
    }

    /**
     * A request in the viewer's scope, 403 when they may not view it.
     */
    protected function findVisible(int $disposalId): Disposal
    {
        $disposal = Disposal::query()
            ->visibleTo(Auth::user())
            ->with(['asset:id,asset_tag,city_id,holder_type,employee_id', 'buyerEmployee:'.implode(',', Employee::NameColumns)])
            ->findOrFail($disposalId);

        Gate::authorize('view', $disposal);

        return $disposal;
    }

    /**
     * The form field a refusal of RequestDisposal is about; `request` for the rest.
     */
    protected function fieldOf(InvalidAssetState $refused): string
    {
        $fields = [
            'form.reason' => InvalidAssetState::disposalReasonRequired(),
            'form.price' => InvalidAssetState::disposalPriceInvalid(),
            'form.currency' => InvalidAssetState::disposalCurrencyInvalid(),
            'form.buyer_kind' => InvalidAssetState::disposalBuyerInvalid(),
            'form.buyer_employee_id' => InvalidAssetState::disposalBuyerUnavailable(),
        ];

        foreach ($fields as $field => $known) {
            if ($known->getMessage() === $refused->getMessage()) {
                return $field;
            }
        }

        return 'request';
    }

    /**
     * Validate the documents of the request as the asset files tab does: type, size, content.
     */
    protected function validateDocuments(): void
    {
        $types = implode(',', FileType::values());

        $this->validate(
            ['documents.*' => ['nullable', 'bail', 'file', 'max:5120', 'mimes:'.$types, 'extensions:'.$types, new SecureUpload]],
            [],
            ['documents.*' => __('inventory.disposals.files.file')],
        );
    }

    /**
     * Users' names in the interface language: their employee's name, else their email. One query.
     *
     * @param  list<int|null>  $userIds
     * @return array<int, string>
     */
    protected function namesOf(array $userIds): array
    {
        $ids = array_values(array_unique(array_filter($userIds)));

        if ($ids === []) {
            return [];
        }

        $arabic = app()->getLocale() === 'ar';

        return User::query()
            ->toBase()
            ->leftJoin('employees', 'employees.id', '=', 'users.employee_id')
            ->whereIn('users.id', $ids)
            ->get(['users.id', 'users.email', 'employees.first_name_en', 'employees.last_name_en', 'employees.first_name_ar', 'employees.last_name_ar'])
            ->mapWithKeys(function (object $row) use ($arabic): array {
                $english = trim($row->first_name_en.' '.$row->last_name_en);
                $local = $arabic ? trim($row->first_name_ar.' '.$row->last_name_ar) : $english;

                return [(int) $row->id => $local !== '' ? $local : ($english !== '' ? $english : (string) $row->email)];
            })
            ->all();
    }

    protected function resetRequestForm(): void
    {
        $this->resetValidation();
        $this->reset('documents', 'reviewUpload');
        $this->form = [
            'type' => DisposalType::Disposed->value, 'reason' => '', 'price' => '', 'currency' => Asset::CURRENCIES[0],
            'buyer_kind' => 'name', 'buyer_employee_id' => '', 'buyer_name' => '',
        ];
    }

    protected function normaliseTab(): void
    {
        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'pending';
        }
    }
};
?>

@php
    $disposals = $this->disposals;
@endphp

<x-desk.register class="@container/directory" heading-id="inventory-disposals-heading" :title="__('inventory.disposals.title')" :count="$disposals->total()">
    <x-ui.relation-tabs :tabs="$this->tabs" :active="$tab" class="mb-3" />

    @include('inventory::pages.disposals._index-table', ['disposals' => $disposals])

    @include('inventory::pages.disposals._index-disposal-modal')

    @include('inventory::pages.disposals._index-request-modal')
</x-desk.register>
