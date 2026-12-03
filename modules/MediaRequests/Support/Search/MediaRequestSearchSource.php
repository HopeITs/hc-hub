<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Support\Search;

use App\Support\Like;
use App\Support\Modules\Contracts\SearchSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Modules\Core\Models\User;
use Modules\MediaRequests\Models\MediaRequest;

/**
 * Media requests in the Ask bar: found by reference or title, each row
 * opening the request. Who is found is MediaRequestPolicy::view, read as the
 * visibleTo() scope the lists use, so a row never opens a 403.
 */
final class MediaRequestSearchSource implements SearchSource
{
    public function key(): string
    {
        return 'media-requests';
    }

    public function label(): string
    {
        return (string) __('media_requests.search.label');
    }

    public function icon(): string
    {
        return 'file';
    }

    public function words(): array
    {
        return ['media', 'media request', 'media requests', 'request', 'إعلام', 'طلب إعلامي', 'طلبات إعلامية', 'طلب'];
    }

    public function allows(User $user): bool
    {
        return $user->can('viewAny', MediaRequest::class);
    }

    public function search(User $user, string $term, int $limit): array
    {
        if (trim($term) === '' || $limit < 1) {
            return [];
        }

        $requests = MediaRequest::query()
            ->visibleTo($user)
            ->where(Like::everyWord($term, fn (Builder|QueryBuilder $fields, string $word) => $fields
                ->where(Like::word('reference', $word))
                ->orWhere(Like::word('title', $word)), acrossLayouts: false))
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'reference', 'title', 'status']);

        $rows = [];

        foreach ($requests as $request) {
            $rows[] = [
                'title' => $request->title,
                'context' => $request->reference.' · '.$request->status->label(),
                'href' => route('media-requests.show', $request),
            ];
        }

        return $rows;
    }
}
