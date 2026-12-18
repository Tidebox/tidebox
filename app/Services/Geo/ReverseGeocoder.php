<?php

namespace App\Services\Geo;

/**
 * Offline reverse geocoding: the nearest populated place to a position,
 * from the GeoNames dump bundled in resources/geo/ (cities with at least
 * 1000 inhabitants, CC BY 4.0, see scripts/geonames/build.php). Nothing is
 * ever requested from another server.
 *
 * The places are kept in a grid of one-degree cells, each cell one string
 * of rows that is split only when a lookup needs it: the whole dataset
 * costs about as much memory as its uncompressed size (~8 MB) and a lookup
 * reads the cells within MAX_KM of the position. Loaded once per process
 * (queue workers and the scan command keep it between files).
 */
class ReverseGeocoder
{
    /** Farther than this from every known place means "nowhere" (sea, wilderness). */
    public const MAX_KM = 100.0;

    private const EARTH_KM = 6371.0;

    /** Radius of a city's built-up area per square root of its population (Milan ~14 km, Lisbon ~9 km). */
    private const URBAN_KM_PER_SQRT_POP = 0.012;

    /** A city wins over a nearer place only when it is this many times larger. */
    private const CITY_OVER_DISTRICT = 20;

    /** @var array<string, string>|null cell key => rows */
    private static ?array $cells = null;

    /** @var array<string, array{0: string, 1: ?string}>|null "CC.code" => [name, Italian name] */
    private static ?array $admin1 = null;

    /** @var array<string, array{en: string, it: string}>|null */
    private static ?array $countries = null;

    public function __construct(private readonly ?string $directory = null) {}

    /**
     * The nearest place within MAX_KM, or null.
     *
     * @return array{id: int, city: string, city_it: ?string, region: ?string, region_it: ?string, country: string, km: float}|null
     */
    public function lookup(float $lat, float $lng): ?array
    {
        if (! is_finite($lat) || ! is_finite($lng) || abs($lat) > 90 || abs($lng) > 180) {
            return null;
        }

        $cells = $this->cells();

        if ($cells === []) {
            return null;
        }

        $cellLat = (int) floor($lat);
        $cellLng = (int) floor($lng);
        $cos = max(0.01, cos(deg2rad($lat)));
        $ringLat = (int) ceil(self::MAX_KM / 111.2);
        $ringLng = min(180, (int) ceil(self::MAX_KM / (111.2 * $cos)));

        // The nearest place, and the largest one whose built-up area
        // (URBAN_KM_PER_SQRT_POP x sqrt(population)) reaches the position:
        // a district of a big city (Baixa in Lisbon, The Rocks in Sydney)
        // is listed as a place of its own, and the city is what a person
        // means when they say where they were.
        $best = null;
        $bestKm = self::MAX_KM;
        $big = null;
        $bigPop = 0;

        for ($dy = -$ringLat; $dy <= $ringLat; $dy++) {
            $y = $cellLat + $dy;

            if ($y < -90 || $y > 89) {
                continue;
            }

            for ($dx = -$ringLng; $dx <= $ringLng; $dx++) {
                // Wrap around the antimeridian.
                $x = ((($cellLng + $dx) + 180) % 360 + 360) % 360 - 180;
                $rows = $cells[$y.':'.$x] ?? null;

                if ($rows === null) {
                    continue;
                }

                foreach (explode("\n", $rows) as $row) {
                    $c = explode("\t", $row);
                    $km = $this->distance($lat, $lng, (float) $c[1], (float) $c[2]);

                    if ($km < $bestKm) {
                        $bestKm = $km;
                        $best = $c;
                    }

                    $pop = (int) ($c[7] ?? 0);

                    if ($pop > $bigPop && $km <= self::URBAN_KM_PER_SQRT_POP * sqrt($pop)) {
                        $bigPop = $pop;
                        $big = [$c, $km];
                    }
                }
            }
        }

        if ($best === null) {
            return null;
        }

        if ($big !== null && $bigPop >= self::CITY_OVER_DISTRICT * max(1, (int) ($best[7] ?? 0))) {
            [$best, $bestKm] = $big;
        }

        // id, lat, lng, country, admin1, name, Italian name
        $c = $best;
        $admin = $this->admin1()[$c[3].'.'.$c[4]] ?? null;

        return [
            'id' => (int) $c[0],
            'city' => $c[5],
            'city_it' => ($c[6] ?? '') !== '' ? $c[6] : null,
            'region' => $admin[0] ?? null,
            'region_it' => $admin[1] ?? null,
            'country' => $c[3],
            'km' => round($bestKm, 2),
        ];
    }

    /**
     * The name of a country in a locale (it or en), else the code.
     */
    public function countryName(?string $code, string $locale = 'en'): ?string
    {
        if ($code === null || $code === '') {
            return null;
        }

        $names = $this->countries()[strtoupper($code)] ?? null;

        if ($names === null) {
            return strtoupper($code);
        }

        return $names[$locale === 'it' ? 'it' : 'en'];
    }

    /**
     * Great-circle distance in km (haversine).
     */
    public function distance(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * self::EARTH_KM * asin(min(1.0, sqrt($a)));
    }

    /** Whether the dataset is present (a deployment without resources/geo just has no places). */
    public function available(): bool
    {
        return $this->cells() !== [];
    }

    private function path(string $file): string
    {
        return rtrim($this->directory ?? resource_path('geo'), '/').'/'.$file;
    }

    /** @return array<string, string> */
    private function cells(): array
    {
        if (self::$cells !== null) {
            return self::$cells;
        }

        $raw = $this->gunzip('cities.tsv.gz');
        $cells = [];

        if ($raw !== null) {
            foreach (explode("\n", $raw) as $row) {
                if ($row === '') {
                    continue;
                }

                $c = explode("\t", $row, 4);

                if (count($c) < 4) {
                    continue;
                }

                $key = ((int) floor((float) $c[1])).':'.((int) floor((float) $c[2]));

                $cells[$key] = isset($cells[$key]) ? $cells[$key]."\n".$row : $row;
            }
        }

        return self::$cells = $cells;
    }

    /** @return array<string, array{0: string, 1: ?string}> */
    private function admin1(): array
    {
        if (self::$admin1 !== null) {
            return self::$admin1;
        }

        $raw = $this->gunzip('admin1.tsv.gz');
        $admin = [];

        foreach (explode("\n", (string) $raw) as $row) {
            $c = explode("\t", $row);

            if (count($c) >= 2 && $c[0] !== '') {
                $admin[$c[0]] = [$c[1], ($c[2] ?? '') !== '' ? $c[2] : null];
            }
        }

        return self::$admin1 = $admin;
    }

    /** @return array<string, array{en: string, it: string}> */
    private function countries(): array
    {
        if (self::$countries !== null) {
            return self::$countries;
        }

        $json = @file_get_contents($this->path('countries.json'));
        $data = is_string($json) ? json_decode($json, true) : null;

        return self::$countries = is_array($data) ? $data : [];
    }

    private function gunzip(string $file): ?string
    {
        $path = $this->path($file);

        if (! is_file($path)) {
            return null;
        }

        $data = @gzdecode((string) file_get_contents($path));

        return is_string($data) ? $data : null;
    }
}
