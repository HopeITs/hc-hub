<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Livewire\Concerns;

use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Modules\MediaRequests\Support\Assistant\Proofreader;

/**
 * Lets a page proofread one of its text fields. A check never saves
 * anything: accepting only puts the corrected text back into the field,
 * and saving still goes through the page's normal action.
 */
trait ProofreadsText
{
    #[Locked]
    public ?string $proofreadField = null;

    /** @var array<string, mixed> */
    #[Locked]
    public array $proofreadResult = [];

    /**
     * The fields that may be proofread, by property name.
     *
     * @return array<int, string>
     */
    abstract protected function proofreadableFields(): array;

    /**
     * Whether this person may proofread right now (page-specific).
     */
    protected function mayProofread(): bool
    {
        return true;
    }

    public function proofread(string $field): void
    {
        $proofreader = app(Proofreader::class);

        if (! in_array($field, $this->proofreadableFields(), true) || ! $proofreader->isAvailable() || ! $this->mayProofread()) {
            return;
        }

        $this->proofreadField = $field;
        $this->proofreadResult = $proofreader->check((string) $this->{$field}, Auth::user());
    }

    public function acceptProofread(): void
    {
        $field = $this->proofreadField;

        if ($field !== null && in_array($field, $this->proofreadableFields(), true) && $this->mayProofread() && isset($this->proofreadResult['corrected'])) {
            $this->{$field} = (string) $this->proofreadResult['corrected'];
        }

        $this->dismissProofread();
    }

    public function dismissProofread(): void
    {
        $this->reset(['proofreadField', 'proofreadResult']);
    }
}
