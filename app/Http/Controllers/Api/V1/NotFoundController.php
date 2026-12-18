<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Every address under /api/v1 no route answers: 405 method_not_allowed
 * (with Allow) when the path exists for other methods, else 404
 * not_found. Never the HTML pages of the web application.
 */
class NotFoundController extends Controller
{
    private const METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'];

    public function __invoke(Request $request): JsonResponse
    {
        $allowed = [];

        foreach (self::METHODS as $method) {
            if ($method === $request->getMethod()) {
                continue;
            }

            try {
                $route = Router::getRoutes()->match(Request::create($request->getPathInfo(), $method));
            } catch (HttpExceptionInterface|Throwable) {
                continue;
            }

            if ($route instanceof Route && $route->getName() !== 'api.v1.not-found') {
                $allowed[] = $method;
            }
        }

        if ($allowed !== []) {
            return response()->json([
                'code' => 'method_not_allowed',
                'message' => 'This endpoint does not take that method.',
            ], 405, ['Allow' => implode(', ', $allowed)]);
        }

        return response()->json([
            'code' => 'not_found',
            'message' => 'There is no such API endpoint.',
        ], 404);
    }
}
