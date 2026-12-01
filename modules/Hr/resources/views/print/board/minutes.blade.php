{{--
    The board's minutes as a printable A4 page (hr.board.meetings.print), saved
    as a PDF from the browser: the hub has no server-side PDF renderer. A draft
    is marked as one on the sheet.
--}}
@use('App\Support\PrintPalette')
@php
    $font = fn (string $weight): string => \Illuminate\Support\Facades\Vite::asset('resources/fonts/somar-sans/SomarSans-'.$weight.'.woff2');
@endphp
<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ pathinfo($fileName, PATHINFO_FILENAME) }}</title>
    <style>
        @font-face { font-family: 'somar'; src: url('{{ $font('Regular') }}') format('woff2'); font-weight: 400; }
        @font-face { font-family: 'somar'; src: url('{{ $font('Bold') }}') format('woff2'); font-weight: 700; }
        @page { size: A4 portrait; margin: 16mm 14mm 18mm 14mm; }
        * { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; background: {{ PrintPalette::Ground }}; font-family: 'somar', sans-serif; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .page { width: 210mm; max-width: 100%; margin: 8mm auto; padding: 16mm 14mm; background: {{ PrintPalette::Paper }}; border-radius: 12px; }
        .print-bar { position: sticky; top: 0; z-index: 10; display: flex; gap: 8px; justify-content: center; padding: 10px 16px; background: rgba(255, 255, 255, .92); border-bottom: 1px solid {{ PrintPalette::SecondarySoft }}; }
        .print-bar button, .print-bar a { border-radius: 8px; padding: 6px 14px; font-size: 14px; border: 1px solid {{ PrintPalette::Primary }}; text-decoration: none; cursor: pointer; font-family: inherit; }
        .print-bar button { background: {{ PrintPalette::Primary }}; color: {{ PrintPalette::OnBrand }}; }
        .print-bar a { background: {{ PrintPalette::Paper }}; color: {{ PrintPalette::Primary }}; }
        @media print {
            html, body { background: {{ PrintPalette::Paper }}; }
            .print-bar { display: none; }
            .page { margin: 0; padding: 0; border-radius: 0; width: auto; }
        }
    </style>
</head>
<body>
    <div class="print-bar">
        <button type="button" onclick="window.print()">{{ __('hr_board.minutes.print') }}</button>
        <a href="{{ route('hr.board.meetings.show', $meeting->id) }}">{{ __('hr_board.minutes.back') }}</a>
    </div>
    <div class="page">
        @include('hr::print.board.minutes-sheet')
    </div>
</body>
</html>
