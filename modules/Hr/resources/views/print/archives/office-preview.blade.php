{{--
    A Word or Excel file from an archive folder, shown as its text: the
    paragraphs of a .docx, or the first rows of an .xlsx's first sheet. Opened
    in its own tab from the folder list. Rendered by ArchiveFileController with
    $name, $preview (OfficePreview::read) and $downloadUrl (null without
    archives.download).
--}}
@use('App\Support\PrintPalette')
@php
    $font = fn (string $weight): string => \Illuminate\Support\Facades\Vite::asset('resources/fonts/somar-sans/SomarSans-'.$weight.'.woff2');
    $rtl = app()->getLocale() === 'ar';
@endphp
<!doctype html>
<html lang="{{ app()->getLocale() }}" dir="{{ $rtl ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $name }}</title>
    <style>
        @font-face { font-family: 'Somar'; font-weight: 400; src: url('{{ $font('Regular') }}') format('woff2'); }
        @font-face { font-family: 'Somar'; font-weight: 700; src: url('{{ $font('Bold') }}') format('woff2'); }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: 'Somar', 'Noto Sans Arabic', Arial, sans-serif; color: {{ PrintPalette::DeskInk }}; background: {{ PrintPalette::Ground }}; }
        .bar { position: sticky; top: 0; display: flex; gap: 12px; align-items: center; justify-content: space-between; padding: 12px 24px; background: {{ PrintPalette::Paper }}; border-bottom: 1px solid {{ PrintPalette::DeskLine }}; }
        .bar h1 { margin: 0; font-size: 16px; font-weight: 700; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .bar p { margin: 2px 0 0; font-size: 12px; color: {{ PrintPalette::SecondaryMedium }}; }
        .bar a { flex: none; padding: 8px 16px; border-radius: 8px; background: {{ PrintPalette::Primary }}; color: {{ PrintPalette::OnBrand }}; font-weight: 700; font-size: 14px; text-decoration: none; }
        .sheet { max-width: 900px; margin: 24px auto; padding: 32px; border: 1px solid {{ PrintPalette::DeskLine }}; border-radius: 12px; background: {{ PrintPalette::Paper }}; }
        .sheet p { margin: 0 0 12px; font-size: 15px; line-height: 1.7; white-space: pre-line; }
        .scroll { overflow-x: auto; }
        table { border-collapse: collapse; font-size: 13px; }
        td { padding: 6px 10px; border: 1px solid {{ PrintPalette::DeskLine }}; white-space: nowrap; }
        tr:first-child td { background: {{ PrintPalette::Ground }}; font-weight: 700; }
        .empty { color: {{ PrintPalette::SecondaryMedium }}; }
    </style>
</head>
<body>
    <div class="bar">
        <div style="min-width: 0">
            <h1 dir="auto">{{ $name }}</h1>
            <p>{{ __('hr_employees.archives.office_preview.lead') }}</p>
        </div>
        @if ($downloadUrl)
            <a href="{{ $downloadUrl }}">{{ __('hr_employees.archives.download') }}</a>
        @endif
    </div>

    <main class="sheet" data-test="office-preview">
        @if (! $preview['available'])
            <p class="empty">{{ __('hr_employees.archives.office_preview.unavailable') }}</p>
        @elseif ($preview['type'] === 'docx')
            @foreach ($preview['paragraphs'] as $paragraph)
                <p dir="auto">{{ $paragraph }}</p>
            @endforeach
        @else
            <div class="scroll">
                <table>
                    @foreach ($preview['rows'] as $row)
                        <tr>
                            @foreach ($row as $cell)
                                <td dir="auto">{{ $cell }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </table>
            </div>
        @endif
    </main>
</body>
</html>
