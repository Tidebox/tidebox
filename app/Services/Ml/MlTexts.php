<?php

namespace App\Services\Ml;

use App\Models\File;
use App\Models\MlSetting;
use App\Models\MlText;

/**
 * Text of the ML task "ocr": what the service read in a photo, line by
 * line. File search matches it as well as the name
 * (File::scopeNameOrTextContains), the details panel shows it.
 *
 * Only photos with text get a row; a photo where nothing was read is
 * settled by its ml_analyses row alone.
 */
class MlTexts
{
    /** Longest text kept for one photo (characters). */
    public const MAX_LENGTH = 20_000;

    /**
     * Keeps what the service read; an empty result removes the old text.
     *
     * @param  array<string, mixed>  $result  the "ocr" result: {model, lines: [{text, ...}], text}
     */
    public function store(File $file, array $result): void
    {
        $lines = [];

        foreach ((array) ($result['lines'] ?? []) as $line) {
            $text = is_array($line) ? (string) ($line['text'] ?? '') : '';
            // Control characters and runs of spaces are noise, not text.
            $text = trim((string) preg_replace(['/[\x00-\x1F\x7F]+/u', '/\s+/u'], ' ', $text));

            if ($text !== '') {
                $lines[] = $text;
            }
        }

        if ($lines === []) {
            MlText::query()->whereKey($file->id)->delete();

            return;
        }

        MlText::query()->updateOrCreate(
            ['file_id' => $file->id],
            [
                'user_id' => $file->user_id,
                'model' => mb_substr((string) ($result['model'] ?? ''), 0, 128),
                'text' => mb_substr(implode("\n", $lines), 0, self::MAX_LENGTH),
                'lines' => min(count($lines), 65535),
                'created_at' => now(),
            ],
        );
    }

    public function forget(int $userId): int
    {
        return MlText::query()->where('user_id', $userId)->delete();
    }

    /** The text read in a photo, when the owner keeps the task on. */
    public function of(File $file): ?string
    {
        if ($file->type !== 'file' || ! $this->searchable((int) $file->user_id)) {
            return null;
        }

        $text = MlText::query()->whereKey($file->id)->value('text');

        return is_string($text) && $text !== '' ? $text : null;
    }

    /**
     * Whether search and the details panel use the texts: the owner has
     * the task switched on (switched off, the texts stay but are not
     * shown, so switching it on again needs no new analysis). The ML
     * service need not be reachable: the texts are already here.
     */
    public function searchable(int $userId): bool
    {
        $chosen = MlSetting::query()->where('user_id', $userId)->first()?->tasks;

        return in_array(MlTasks::OCR, MlTasks::enabled($chosen), true);
    }
}
