<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Recruitment\Http;

use App\Http\Controllers\Controller;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\User;
use Modules\Hr\Models\RecruitmentJobOffer;

/**
 * The offer letter (خطاب عرض عمل) of a sent offer, ported from hc-hr
 * (scenario P5, finding 3). hc-hr renders it as a PDF with Browsershot,
 * which the hub does not ship, so it is a print page like the contract's:
 * the browser prints it to paper or PDF. The offer is reached as on its
 * page (visibleTo + the policy; a guessed id is a 404) and only once a
 * version went to the candidate. The pay line follows the offer's pay gate
 * (viewSalary). Nothing is emailed: HR hands it over.
 */
class RecruitmentJobOfferLetterController extends Controller
{
    public function __invoke(int $offerId): Response
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        $offer = RecruitmentJobOffer::query()->visibleTo($user)->findOrFail($offerId);
        Gate::authorize('view', $offer);

        $version = $offer->currentVersion()->with('contractType:id,name_en,name_ar')->first();
        abort_if($version?->sent_at === null, 404);

        $offer->loadMissing(['application.applicant', 'position:id,title_en,title_ar']);

        $canSeeSalary = Gate::allows('viewSalary', [$offer, $version]);
        $previous = app()->getLocale();

        // The letter is Arabic whatever the reader's language: the terms' labels follow.
        app()->setLocale('ar');

        try {
            $html = view('hr::print.recruitment.offer-letter', [
                'offer' => $offer,
                'version' => $version,
                'canSeeSalary' => $canSeeSalary,
            ])->render();
        } finally {
            app()->setLocale($previous);
        }

        return response($html);
    }
}
