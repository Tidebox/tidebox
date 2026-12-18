<?php

namespace App\Http\Pagination;

use App\Exceptions\Api\ApiProblem;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The opaque page cursor of the mobile API lists: base64url of a small
 * JSON object holding the position (an offset, or the keyset values of the
 * last row) and a fingerprint of the filter and sort parameters it was
 * made for. A cursor used with other parameters, or one that is not a
 * cursor of this API, is a 400 invalid_cursor.
 */
final class ApiCursor
{
    /** Longest cursor accepted, in characters. */
    private const MAX_LENGTH = 512;

    /**
     * @param  array<string, mixed>  $position  e.g. ['o' => 200] or ['k' => [...]]
     * @param  array<string, mixed>  $params  the filter and sort parameters of the list
     */
    public static function encode(array $position, array $params = []): string
    {
        $data = $position + ['h' => self::fingerprint($params)];

        return rtrim(strtr(base64_encode((string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=');
    }

    /**
     * The position a cursor stands for, or null without a cursor.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|null
     *
     * @throws ApiProblem 400 invalid_cursor
     */
    public static function decode(?string $cursor, array $params = []): ?array
    {
        if ($cursor === null || $cursor === '') {
            return null;
        }

        if (strlen($cursor) > self::MAX_LENGTH || preg_match('/\A[A-Za-z0-9_-]+\z/', $cursor) !== 1) {
            throw ApiProblem::invalidCursor();
        }

        $json = base64_decode(strtr($cursor, '-_', '+/'), true);
        $data = is_string($json) ? json_decode($json, true) : null;

        if (! is_array($data) || ($data['h'] ?? null) !== self::fingerprint($params)) {
            throw ApiProblem::invalidCursor();
        }

        unset($data['h']);

        return $data;
    }

    /**
     * The offset of an offset cursor (0 without a cursor).
     *
     * @param  array<string, mixed>  $params
     */
    public static function offset(?string $cursor, array $params = []): int
    {
        $position = self::decode($cursor, $params);

        if ($position === null) {
            return 0;
        }

        $offset = $position['o'] ?? null;

        if (! is_int($offset) || $offset < 0) {
            throw ApiProblem::invalidCursor();
        }

        return $offset;
    }

    /**
     * The page size of a list: `limit` from the query, $default without
     * it, 1 to $max; anything else is a validation error.
     *
     * @throws ValidationException
     */
    public static function limit(Request $request, int $default, int $max): int
    {
        $raw = $request->query('limit');

        if ($raw === null || $raw === '') {
            return $default;
        }

        $limit = is_string($raw) ? filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]) : false;

        if ($limit === false) {
            throw ValidationException::withMessages([
                'limit' => "The limit must be a whole number from 1 to {$max}.",
            ]);
        }

        return $limit;
    }

    /** The cursor query parameter, when it is a string. */
    public static function from(Request $request, string $name = 'cursor'): ?string
    {
        $cursor = $request->query($name);

        if ($cursor !== null && ! is_string($cursor)) {
            throw ApiProblem::invalidCursor();
        }

        return $cursor;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private static function fingerprint(array $params): string
    {
        ksort($params);

        return substr(hash('sha256', (string) json_encode($params)), 0, 12);
    }
}
