<?php

/*
 * Builds the offline reverse-geocoding dataset in resources/geo/ from a
 * GeoNames dump (https://download.geonames.org/export/dump/, CC BY 4.0).
 * Run by hand when the dataset should be refreshed; the result is
 * committed, so neither the build nor the app ever downloads anything.
 *
 *   mkdir /tmp/gn && cd /tmp/gn
 *   curl -O https://download.geonames.org/export/dump/cities1000.zip \
 *        -O https://download.geonames.org/export/dump/admin1CodesASCII.txt \
 *        -O https://download.geonames.org/export/dump/alternateNamesV2.zip
 *   unzip cities1000.zip
 *   unzip -p alternateNamesV2.zip alternateNamesV2.txt | awk -F'\t' '$3=="it"' > alt-it.txt
 *   php scripts/geonames/build.php /tmp/gn resources/geo
 *
 * Output (all UTF-8, tab separated, gzip):
 *   cities.tsv.gz   geonameid, lat, lng, country code, admin1 code, name, Italian name or "", population
 *   admin1.tsv.gz   "CC.code", name, Italian name or ""
 * and countries.json: {"IT": {"en": "Italy", "it": "Italia"}, ...} (needs ext-intl here only).
 */

[$self, $in, $out] = $argv + [null, null, null];

if (! is_dir((string) $in) || ! is_dir((string) $out)) {
    fwrite(STDERR, "usage: php build.php <download dir> <output dir>\n");
    exit(1);
}

// Sections, historical, abandoned and destroyed places are not where a photo was taken.
$skipCodes = ['PPLX' => true, 'PPLH' => true, 'PPLQ' => true, 'PPLW' => true, 'PPLCH' => true];

// Italian names: preferred first, never colloquial or historic.
$italian = [];
$rank = [];
$alt = fopen("$in/alt-it.txt", 'r');
while (($line = fgets($alt)) !== false) {
    $c = explode("\t", rtrim($line, "\n"));
    if (count($c) < 8 || $c[2] !== 'it' || $c[6] === '1' || $c[7] === '1' || ($c[9] ?? '') !== '') {
        continue;
    }
    $id = (int) $c[1];
    $r = ($c[4] === '1' ? 2 : 0) + ($c[5] === '1' ? 0 : 1);
    if (! isset($rank[$id]) || $r > $rank[$id]) {
        $rank[$id] = $r;
        $italian[$id] = trim($c[3]);
    }
}
fclose($alt);

$rows = [];
$cities = fopen("$in/cities1000.txt", 'r');
while (($line = fgets($cities)) !== false) {
    $c = explode("\t", rtrim($line, "\n"));
    if (count($c) < 19 || $c[6] !== 'P' || isset($skipCodes[$c[7]])) {
        continue;
    }
    $id = (int) $c[0];
    $name = trim($c[1]);
    $it = $italian[$id] ?? '';
    $rows[] = implode("\t", [
        $id,
        round((float) $c[4], 4),
        round((float) $c[5], 4),
        $c[8],
        $c[10],
        $name,
        $it !== $name ? $it : '',
        (int) $c[14],
    ]);
}
fclose($cities);
file_put_contents("$out/cities.tsv.gz", gzencode(implode("\n", $rows)."\n", 9));

$admin = [];
$a1 = fopen("$in/admin1CodesASCII.txt", 'r');
while (($line = fgets($a1)) !== false) {
    $c = explode("\t", rtrim($line, "\n"));
    if (count($c) < 4) {
        continue;
    }
    $it = $italian[(int) $c[3]] ?? '';
    $admin[] = implode("\t", [$c[0], trim($c[1]), $it !== trim($c[1]) ? $it : '']);
}
fclose($a1);
file_put_contents("$out/admin1.tsv.gz", gzencode(implode("\n", $admin)."\n", 9));

$countries = [];
foreach (file("$in/countryInfo.txt") as $line) {
    if ($line[0] === '#') {
        continue;
    }
    $c = explode("\t", $line);
    $code = $c[0] ?? '';
    if (strlen($code) !== 2) {
        continue;
    }
    $en = class_exists(Locale::class) ? Locale::getDisplayRegion('-'.$code, 'en') : $c[4];
    $it = class_exists(Locale::class) ? Locale::getDisplayRegion('-'.$code, 'it') : $c[4];
    $countries[$code] = ['en' => $en !== $code ? $en : $c[4], 'it' => $it !== $code ? $it : $c[4]];
}
ksort($countries);
file_put_contents("$out/countries.json", json_encode($countries, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)."\n");

printf("%d cities, %d admin1 regions, %d countries, %d Italian names\n", count($rows), count($admin), count($countries), count($italian));
