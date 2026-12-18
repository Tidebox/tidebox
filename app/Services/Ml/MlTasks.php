<?php

namespace App\Services\Ml;

/**
 * The tasks of the ML service, in the order the settings page lists them.
 *
 *  - clip: an embedding of the picture (search by content, similar shots);
 *  - ocr: the text in the picture;
 *  - faces: the faces in the picture, for People.
 *
 * Faces is off until the owner switches it on: grouping people is the
 * most personal thing the service does.
 */
final class MlTasks
{
    public const CLIP = 'clip';

    public const OCR = 'ocr';

    public const FACES = 'faces';

    public const ALL = ['clip', 'ocr', 'faces'];

    public const DEFAULT_ON = ['clip', 'ocr'];

    /** Tasks this instance may run at all (TIDEBOX_ML_TASKS). */
    public static function allowed(): array
    {
        $configured = (array) config('tidebox.ml.tasks', self::ALL);

        return array_values(array_filter(self::ALL, fn (string $task): bool => in_array($task, $configured, true)));
    }

    /**
     * Tasks switched on, from the owner's choice (null: never chosen, the
     * defaults), within what the instance allows.
     *
     * @param  list<string>|null  $chosen
     * @return list<string>
     */
    public static function enabled(?array $chosen): array
    {
        return array_values(array_intersect(self::allowed(), $chosen ?? self::DEFAULT_ON));
    }

    public static function valid(string $task): bool
    {
        return in_array($task, self::ALL, true);
    }
}
