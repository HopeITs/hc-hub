{{--
    Every dialog of proposals/show, grouped: status and approval, change request, the proposal
    form, then lifecycle, funding and file dialogs. Included by ⚡show.blade.php.
--}}
@include('tracking::pages.proposals._status-modals')
@include('tracking::pages.proposals._approve-modal')
@include('tracking::pages.proposals._center-fill-modal')
@include('tracking::pages.proposals._final-report-modal')
@include('tracking::pages.proposals._change-request-modal')
@include('tracking::pages.proposals._proposal-form')
@include('tracking::pages.proposals._show-modals-lifecycle')
@include('tracking::pages.proposals._show-modals-funding')
@include('tracking::pages.proposals._show-modals-files')
