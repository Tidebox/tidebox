<?php

namespace App\Http\Controllers\Photos;

use App\Http\Controllers\Controller;
use App\Services\PhotoPlaces;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Places tab of the Photos page: the countries and cities where the
 * owner's photos were taken (offline reverse geocoding, GeoNames). A place
 * opens as an automatic album (city_<id>, country_<code>). Each city also
 * carries the centre of its photos (lat, lng) for the small map on top.
 */
class PhotoPlacesController extends Controller
{
    /** GET /photos/places */
    public function index(PhotoPlaces $places): Response
    {
        $userId = (int) Auth::id();

        return Inertia::render('photos/Places', [
            'countries' => function () use ($places, $userId): array {
                $centres = $places->centres($userId);

                return array_map(function (array $country) use ($centres): array {
                    $country['cities'] = array_map(fn (array $city): array => [
                        ...$city,
                        'lat' => $centres[$city['id']][0] ?? null,
                        'lng' => $centres[$city['id']][1] ?? null,
                    ], $country['cities']);

                    return $country;
                }, $places->places($userId));
            },
        ]);
    }
}
