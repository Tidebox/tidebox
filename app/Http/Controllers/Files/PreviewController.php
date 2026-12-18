<?php

namespace App\Http\Controllers\Files;

use App\Http\Controllers\Controller;
use App\Http\Responses\PreviewResponder;
use App\Models\File;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The image shown in the owner's preview (see
 * App\Http\Responses\PreviewResponder). Downloads and "open original" keep
 * using the stream route.
 */
class PreviewController extends Controller
{
    public function show(Request $request, File $file): Response
    {
        $this->authorize('view', $file);

        return PreviewResponder::respond($request, $file);
    }
}
