<?php

namespace App\Http\Controllers\Files;

use App\Http\Controllers\Controller;
use App\Http\Responses\ThumbnailResponder;
use App\Models\File;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Thumbnail of a file of the owner (see App\Http\Responses\ThumbnailResponder).
 */
class ThumbController extends Controller
{
    public const IMMUTABLE = ThumbnailResponder::IMMUTABLE;

    public function thumb(Request $request, File $file): Response
    {
        $this->authorize('view', $file);

        return ThumbnailResponder::respond($request, $file);
    }
}
