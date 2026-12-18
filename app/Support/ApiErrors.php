<?php

namespace App\Support;

use App\Exceptions\Api\ApiProblem;
use App\Exceptions\Files\CopyFailed;
use App\Exceptions\Files\IncompleteUpload;
use App\Exceptions\Files\InvalidFileName;
use App\Exceptions\Files\InvalidParent;
use App\Exceptions\Files\InvalidPath;
use App\Exceptions\Files\InvalidSource;
use App\Exceptions\Files\MoveConflicts;
use App\Exceptions\Files\NameConflict;
use App\Exceptions\Files\PathBlocked;
use App\Exceptions\Files\QuotaExceeded;
use App\Exceptions\Files\StorageWriteFailed;
use App\Exceptions\Files\StoreUnavailable;
use App\Exceptions\Files\TreeCycle;
use App\Exceptions\Files\UploadRejected;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Throwable;

/**
 * The error shape of the mobile API (/api/v1): {code, message, ...extra}
 * with a stable machine code, for every exception that reaches the
 * framework from an API route. One mapping for every API controller, so
 * a service shared with the web app (which throws domain exceptions or
 * calls abort(404)) answers the app with the codes of docs/mobile-api.md.
 *
 * Registered in bootstrap/app.php as a render callback; it answers only
 * requests under api/v1 and returns null for everything else.
 */
final class ApiErrors
{
    public static function render(Throwable $e, Request $request): ?JsonResponse
    {
        if (! self::applies($request)) {
            return null;
        }

        [$status, $code, $message, $extra, $headers] = self::describe($e);

        $response = response()->json(['code' => $code, 'message' => $message] + $extra, $status, $headers);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    public static function applies(Request $request): bool
    {
        return $request->is('api/v1', 'api/v1/*');
    }

    /**
     * Exceptions that describe a refused request, not a fault of the
     * server: they are answered, never written to the error log.
     */
    public static function isClientError(Throwable $e): bool
    {
        return match (true) {
            $e instanceof ApiProblem => $e->status < 500,
            $e instanceof UploadRejected => $e->status < 500,
            $e instanceof CopyFailed => $e->status() < 500,
            $e instanceof NameConflict,
            $e instanceof InvalidFileName,
            $e instanceof InvalidParent,
            $e instanceof InvalidSource,
            $e instanceof TreeCycle,
            $e instanceof QuotaExceeded,
            $e instanceof IncompleteUpload => true,
            default => false,
        };
    }

    /**
     * @return array{0: int, 1: string, 2: string, 3: array<string, mixed>, 4: array<string, string>}
     */
    private static function describe(Throwable $e): array
    {
        $previous = $e->getPrevious();

        return match (true) {
            $e instanceof ApiProblem => [$e->status, $e->errorCode, $e->getMessage(), $e->extra, $e->headers],

            $e instanceof ValidationException => [
                422,
                'validation_failed',
                (string) (collect($e->errors())->flatten()->first() ?? $e->getMessage()),
                ['errors' => $e->errors()],
                [],
            ],

            $e instanceof UploadRejected => self::upload($e),

            $e instanceof MoveConflicts => [409, 'name_conflict', $e->getMessage(), ['conflicts' => $e->conflicts], []],
            $e instanceof PathBlocked => [409, 'path_blocked', $e->getMessage(), ['path' => $e->path], []],
            $e instanceof NameConflict => [409, $e->reason === 'type_conflict' ? 'type_conflict' : 'name_conflict', $e->getMessage(), [], []],
            $e instanceof InvalidPath => [422, 'invalid_name', $e->getMessage(), ['reason' => $e->reason, 'path' => $e->path], []],
            $e instanceof InvalidFileName => [422, 'invalid_name', $e->getMessage(), ['reason' => $e->reason], []],
            $e instanceof InvalidParent => [422, 'parent_invalid', $e->getMessage(), [], []],
            $e instanceof InvalidSource => [422, 'source_invalid', $e->getMessage(), [], []],
            $e instanceof TreeCycle => [422, 'cycle', $e->getMessage(), [], []],
            $e instanceof QuotaExceeded => [422, 'quota_exceeded', $e->getMessage(), [], []],
            $e instanceof IncompleteUpload => [422, $e->reason, $e->getMessage(), [], []],
            $e instanceof CopyFailed => [$e->status(), self::copyCode($e->reason), $e->getMessage(), [], []],
            $e instanceof StoreUnavailable => [503, $e->reason, $e->getMessage(), [], []],
            $e instanceof StorageWriteFailed => [500, $e->reason, $e->userMessage(), [], []],

            $e instanceof InvalidSignatureException => [403, 'invalid_signature', 'The link is expired, invalid or no longer valid.', [], []],

            // The framework turns these into HTTP exceptions before render
            // callbacks run; the original is kept as the previous one.
            $e instanceof ModelNotFoundException,
            $e instanceof AuthorizationException,
            $previous instanceof ModelNotFoundException,
            $previous instanceof AuthorizationException => [404, 'not_found', 'No such item.', [], []],

            $e instanceof MethodNotAllowedHttpException => [
                405,
                'method_not_allowed',
                'This endpoint does not take that method.',
                [],
                array_intersect_key($e->getHeaders(), ['Allow' => true]),
            ],

            $e instanceof HttpExceptionInterface => self::http($e),

            default => [500, 'server_error', config('app.debug') ? $e->getMessage() : 'Something went wrong on the server.', [], []],
        };
    }

    /**
     * @return array{0: int, 1: string, 2: string, 3: array<string, mixed>, 4: array<string, string>}
     */
    private static function upload(UploadRejected $e): array
    {
        $headers = [];

        if (isset($e->extra['offset']) && is_int($e->extra['offset'])) {
            $headers['Upload-Offset'] = (string) $e->extra['offset'];
        }

        return [$e->status, $e->reason, $e->getMessage(), $e->extra, $headers];
    }

    /**
     * @return array{0: int, 1: string, 2: string, 3: array<string, mixed>, 4: array<string, string>}
     */
    private static function http(HttpExceptionInterface $e): array
    {
        $status = $e->getStatusCode();

        $code = match ($status) {
            400 => 'bad_request',
            401 => 'unauthenticated',
            403 => 'forbidden',
            404 => 'not_found',
            409 => 'conflict',
            410 => 'gone',
            413 => 'too_large',
            415 => 'unsupported_media_type',
            416 => 'range_not_satisfiable',
            429 => 'too_many_requests',
            503 => 'unavailable',
            default => $status >= 500 ? 'server_error' : 'error',
        };

        $message = match ($status) {
            404 => 'No such item.',
            429 => 'Too many requests. Try again later.',
            default => $e->getMessage() !== '' ? $e->getMessage() : 'The request could not be served.',
        };

        $headers = array_intersect_key($e->getHeaders(), array_flip(['Retry-After', 'Allow', 'WWW-Authenticate']));

        return [$status, $code, $message, [], $headers];
    }

    /** The copy endpoint of the web app has its own names for two codes. */
    private static function copyCode(string $reason): string
    {
        return match ($reason) {
            CopyFailed::QUOTA => 'quota_exceeded',
            CopyFailed::NO_SPACE => 'disk_full',
            default => $reason,
        };
    }

    /** The API code of a copy job that failed with a web code. */
    public static function copyJobCode(?string $code): ?string
    {
        return $code === null ? null : self::copyCode($code);
    }
}
