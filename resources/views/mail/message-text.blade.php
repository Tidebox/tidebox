{{-- The plain text of App\Mail\ServerMail: nothing is HTML here, so nothing is escaped. --}}
@php
    $parts = [$mail['title']];
    foreach ($mail['blocks'] as $block) {
        $parts[] = implode("\n", array_filter([
            isset($block['heading']) ? '* '.$block['heading'] : null,
            ...($block['lines'] ?? []),
            $block['detail'] ?? null,
        ]));
    }
    if ($mail['action']) {
        $parts[] = $mail['action']['label'].":\n".$mail['action']['url'];
    }
    if ($mail['notes'] !== []) {
        $parts[] = "--\n".implode("\n", $mail['notes']);
    }
@endphp
{!! implode("\n\n", array_filter($parts)) !!}
