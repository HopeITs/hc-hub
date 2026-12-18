{{--
    Where the Ask bar's instant index comes from (App\Support\Desk\AskCommands): resources/js/desk-ask.js
    fetches it when the bar is about to be used and keeps it from page to page. The key names whose
    index it is, so another person, role or language never reads the kept one.
--}}
<div hidden data-ask-index="{{ route('desk.ask-index') }}" data-ask-key="{{ app(\App\Support\Desk\AskCommands::class)->keyFor(auth()->user()) }}"></div>
