<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Support\Assistant;

use App\Support\Ai\AiGateway;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Core\Models\User;
use Throwable;

/**
 * The proofreader: a local punctuation pass that never changes a word, then
 * spelling and grammar from the hub's AI gateway when a provider is set up.
 *
 * Only the text being checked is sent: no names, e-mails or ids, no request
 * data. The answer is untrusted text: it is cut to size, reduced to plain
 * strings, shown escaped, and only fills a field when the person accepts it.
 *
 * @phpstan-type Result array{original: string, corrected: string, changes: array<int, array{before: string, after: string, note: string}>, suggestions: array<int, string>, summary: string, language: string, ai: bool, error: ?string, localFixes: array<int, string>}
 */
final class Proofreader
{
    public const string Feature = 'media-proofread';

    public const int MaxChars = 5000;

    public function __construct(private readonly Punctuation $punctuation, private readonly AiGateway $gateway) {}

    /**
     * Whether the hub's AI provider is configured; without it the feature is hidden.
     */
    public function isAvailable(): bool
    {
        $provider = config('ai.default');
        $settings = is_string($provider) ? config("ai.providers.{$provider}") : null;

        if (! is_array($settings) || blank(config('ai.models.default'))) {
            return false;
        }

        return filled($settings['key'] ?? null) || (($settings['driver'] ?? null) === 'ollama' && filled($settings['url'] ?? null));
    }

    /**
     * Checks this person has left today.
     */
    public function remaining(User $user): int
    {
        return RateLimiter::remaining($this->limitKey($user), $this->dailyLimit());
    }

    /**
     * @return Result
     */
    public function check(string $text, User $user): array
    {
        $text = mb_substr(trim($text), 0, self::MaxChars);
        $local = $this->punctuation->fix($text);

        $result = [
            'original' => $text,
            'corrected' => $local['text'],
            'changes' => [],
            'suggestions' => [],
            'summary' => '',
            'language' => $this->languageOf($text),
            'ai' => false,
            'error' => null,
            'localFixes' => $local['fixes'],
        ];

        if ($text === '') {
            return $result;
        }

        if (! $this->isAvailable()) {
            return [...$result, 'error' => 'off'];
        }

        if (RateLimiter::tooManyAttempts($this->limitKey($user), $this->dailyLimit())) {
            return [...$result, 'error' => 'limit'];
        }

        RateLimiter::hit($this->limitKey($user), 86400);

        try {
            $answer = $this->gateway->prompt(new ProofreaderAgent, $local['text'], self::Feature, $user);
            $json = $this->decode($this->gateway->answerText($answer));
        } catch (Throwable $exception) {
            Log::warning('Media proofreader: AI check failed', ['error' => mb_substr($exception->getMessage(), 0, 200)]);

            return [...$result, 'error' => 'down'];
        }

        if ($json === null) {
            return [...$result, 'error' => 'down'];
        }

        $changes = [];
        foreach (array_slice((array) ($json['changes'] ?? []), 0, 50) as $change) {
            if (is_array($change)) {
                $changes[] = [
                    'before' => $this->plain($change['before'] ?? ''),
                    'after' => $this->plain($change['after'] ?? ''),
                    'note' => $this->plain($change['note'] ?? ''),
                ];
            }
        }

        return [
            ...$result,
            'corrected' => mb_substr($this->punctuation->fix($this->plain($json['corrected']))['text'], 0, self::MaxChars),
            'changes' => $changes,
            'suggestions' => array_values(array_filter(array_map($this->plain(...), array_slice(array_filter((array) ($json['suggestions'] ?? []), 'is_scalar'), 0, 20)))),
            'summary' => $this->plain($json['summary'] ?? ''),
            'language' => in_array($json['language'] ?? null, ['ar', 'en'], true) ? $json['language'] : $result['language'],
            'ai' => true,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decode(string $raw): ?array
    {
        $json = json_decode((string) preg_replace('/^```(?:json)?\s*|\s*```$/', '', trim($raw)), true);

        return is_array($json) && is_string($json['corrected'] ?? null) ? $json : null;
    }

    private function plain(mixed $value): string
    {
        return is_scalar($value) ? mb_substr(trim((string) $value), 0, self::MaxChars) : '';
    }

    private function languageOf(string $text): string
    {
        return preg_match_all('/\p{Arabic}/u', $text) >= preg_match_all('/[A-Za-z]/', $text) ? 'ar' : 'en';
    }

    private function dailyLimit(): int
    {
        return (int) config('media-requests.assistant.daily_limit', 40);
    }

    private function limitKey(User $user): string
    {
        return 'media-proofread:'.$user->id.':'.now()->toDateString();
    }
}
