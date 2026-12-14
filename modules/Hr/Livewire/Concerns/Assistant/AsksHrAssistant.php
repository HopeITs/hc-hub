<?php

declare(strict_types=1);

namespace Modules\Hr\Livewire\Concerns\Assistant;

use App\Jobs\RunAiPrompt;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;
use Modules\Hr\Support\Assistant\HrAssistant;

/**
 * Asking HR's assistant, shared by the assistant page and the floating panel
 * on every page (hc-hr's assistant widget). The conversation is kept in the
 * session, so "open the full page" continues the same one, and each copy
 * re-reads it when it mounts.
 */
trait AsksHrAssistant
{
    public const string ConversationKey = 'hr-assistant.exchanges';

    public string $question = '';

    /**
     * @var list<array{question: string, key: string, status: string, text: string|null}>
     */
    #[Locked]
    public array $exchanges = [];

    protected function mayAsk(HrAssistant $assistant): bool
    {
        return (auth()->user()->employee_id !== null || auth()->user()->isAdministrator()) && $assistant->isAvailable();
    }

    protected function loadConversation(): void
    {
        $this->exchanges = array_values((array) session(self::ConversationKey, []));
    }

    public function ask(HrAssistant $assistant): void
    {
        abort_unless($this->mayAsk($assistant), 403);
        $this->validate(['question' => ['required', 'string', 'min:3', 'max:'.HrAssistant::MaxQuestion]], [], ['question' => __('hr_communications.assistant.question')]);

        $limit = 'hr-assistant:'.auth()->id();

        if (RateLimiter::tooManyAttempts($limit, 20)) {
            $this->addError('question', __('hr_communications.assistant.too_many'));

            return;
        }

        RateLimiter::hit($limit, 3600);

        $this->loadConversation();
        $this->exchanges[] = [
            'question' => trim($this->question),
            'key' => $assistant->ask(auth()->user(), $this->question),
            'status' => 'pending',
            'text' => null,
        ];
        $this->exchanges = array_slice($this->exchanges, -10);
        $this->saveConversation();
        $this->reset('question');
    }

    public function collect(): void
    {
        foreach ($this->exchanges as $index => $exchange) {
            if ($exchange['status'] !== 'pending') {
                continue;
            }

            $result = RunAiPrompt::resultFor($exchange['key'], auth()->user());

            if ($result === null) {
                $this->exchanges[$index]['status'] = 'failed';
            } elseif ($result['status'] !== 'pending') {
                $this->exchanges[$index]['status'] = $result['status'];
                $this->exchanges[$index]['text'] = $result['text'];
            }
        }

        $this->saveConversation();
    }

    public function waiting(): bool
    {
        return collect($this->exchanges)->contains('status', 'pending');
    }

    private function saveConversation(): void
    {
        session()->put(self::ConversationKey, $this->exchanges);
    }
}
