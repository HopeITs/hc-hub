<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Search;

use App\Support\Modules\Contracts\SearchSource;
use Modules\Core\Models\User;
use Modules\Hr\Support\Policies\PolicyLibrary;

/**
 * The organisation's policies in the Ask bar, by what they say: the passage
 * that answers the typed words, shown as an excerpt under the policy's title.
 * Every signed-in employee reads the policies, so there is no scope; a row
 * opens the policy's own page at that passage, the words marked.
 */
final class PolicySearchSource implements SearchSource
{
    public function __construct(private readonly PolicyLibrary $library) {}

    public function key(): string
    {
        return 'policies';
    }

    public function label(): string
    {
        return __('hr_search.policies.label');
    }

    public function icon(): string
    {
        return 'file';
    }

    public function words(): array
    {
        return ['policy', 'policies', 'سياسة', 'سياسات', 'لائحة', 'نظام'];
    }

    public function allows(User $user): bool
    {
        return true;
    }

    public function search(User $user, string $term, int $limit): array
    {
        $term = trim(mb_substr($term, 0, 80));

        if (mb_strlen($term) < 2 || $limit < 1) {
            return [];
        }

        return array_map(
            fn (array $hit): array => [
                'title' => $hit['title'],
                'context' => $hit['snippet'],
                'href' => route('hr.policies.show', ['document' => $hit['id'], 'q' => $term, 'p' => $hit['position']]),
            ],
            $this->library->search($term, $limit),
        );
    }
}
