<?php

declare(strict_types=1);

namespace Modules\Hr\Livewire\Assistant;

use Illuminate\View\View;
use Livewire\Component;
use Modules\Hr\Livewire\Concerns\Assistant\AsksHrAssistant;
use Modules\Hr\Support\Assistant\HrAssistant;

/**
 * The assistant's small chat panel behind the floating button on every page
 * (hc-hr's assistant widget). Mounted lazily, the first time the panel is
 * opened; the conversation is the assistant page's (AsksHrAssistant).
 */
class Panel extends Component
{
    use AsksHrAssistant;

    public function mount(HrAssistant $assistant): void
    {
        abort_unless($this->mayAsk($assistant), 403);
        $this->loadConversation();
    }

    /**
     * Read the conversation again when the panel is reopened (the page may
     * have moved it on).
     */
    public function refreshConversation(): void
    {
        $this->loadConversation();
    }

    public function placeholder(): string
    {
        return '<div class="p-6 text-center"><span class="sr-only">…</span></div>';
    }

    public function render(): View
    {
        return view('hr::assistant.panel');
    }
}
