{{-- Every e-mail Tidebox sends (App\Mail\ServerMail). Tables and inline
     styles because mail programs know little else; hex colours because they
     have no variables (the light theme of resources/css/app.css). No image,
     nothing loaded from anywhere. --}}
@php
    $font = "font-family: 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;";
    $tones = [
        'problem' => 'border-left: 4px solid #ba1a1a; padding-left: 16px;',
        'solved' => 'border-left: 4px solid #006a71; padding-left: 16px;',
    ];
    $several = count($mail['blocks']) > 1;
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">
    <title>{{ $mail['subject'] }}</title>
</head>
<body style="margin: 0; padding: 0; background-color: #f4fbfb; -webkit-text-size-adjust: 100%;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #f4fbfb;">
<tr>
<td align="center" style="padding: 32px 16px;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width: 560px;">
    <tr>
        <td style="{{ $font }} padding: 0 8px 16px; font-size: 18px; font-weight: 600; color: #006a71;">{{ config('app.name') }}</td>
    </tr>
    <tr>
        <td style="background-color: #ffffff; border: 1px solid #dde4e4; border-radius: 24px; padding: 32px 28px;">
            <h1 style="{{ $font }} margin: 0 0 20px; font-size: 22px; line-height: 28px; font-weight: 600; color: #161d1d;">{{ $mail['title'] }}</h1>
            @foreach ($mail['blocks'] as $block)
                <div style="{{ $several ? ($tones[$block['tone'] ?? ''] ?? '') : '' }} margin: 0 0 {{ $several ? 24 : 0 }}px;">
                    @isset($block['heading'])
                        <h2 style="{{ $font }} margin: 0 0 6px; font-size: 16px; line-height: 24px; font-weight: 600; color: #161d1d;">{{ $block['heading'] }}</h2>
                    @endisset
                    @foreach ($block['lines'] ?? [] as $line)
                        <p style="{{ $font }} margin: 0 0 12px; font-size: 16px; line-height: 24px; color: #3f4949;">{{ $line }}</p>
                    @endforeach
                    @if (! empty($block['detail']))
                        <p style="margin: 0 0 12px; padding: 10px 12px; background-color: #eff5f5; border-radius: 12px; font-family: Consolas, Menlo, monospace; font-size: 13px; line-height: 19px; color: #3f4949; word-break: break-word;">{{ $block['detail'] }}</p>
                    @endif
                </div>
            @endforeach
            @if ($mail['action'])
                <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 12px 0 4px;">
                    <tr>
                        <td style="background-color: #006a71; border-radius: 24px;">
                            <a href="{{ $mail['action']['url'] }}" target="_blank" rel="noopener" style="{{ $font }} display: inline-block; padding: 12px 24px; font-size: 15px; line-height: 24px; font-weight: 600; color: #ffffff; text-decoration: none;">{{ $mail['action']['label'] }}</a>
                        </td>
                    </tr>
                </table>
                <p style="{{ $font }} margin: 16px 0 0; font-size: 13px; line-height: 19px; color: #3f4949;">{{ __('mail.button_hint') }}<br><a href="{{ $mail['action']['url'] }}" target="_blank" rel="noopener" style="color: #006a71; word-break: break-all;">{{ $mail['action']['url'] }}</a></p>
            @endif
        </td>
    </tr>
    @if ($mail['notes'] !== [])
        <tr>
            <td style="{{ $font }} padding: 16px 8px 0; font-size: 13px; line-height: 19px; color: #3f4949;">
                @foreach ($mail['notes'] as $note)
                    <p style="margin: 0 0 6px;">{{ $note }}</p>
                @endforeach
            </td>
        </tr>
    @endif
</table>
</td>
</tr>
</table>
</body>
</html>
