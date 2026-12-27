<?php

namespace App\Services\Import;

use App\Models\Album;
use App\Models\ImportFolder;
use App\Services\Albums;
use App\Support\FileName;
use Illuminate\Support\Collection;

/** The names the albums of an export get in Tidebox. */
final class AlbumNames
{
    public function __construct(private readonly Albums $albums) {}

    /**
     * Two with the same title stay two, and get the same names when the
     * export is imported again.
     *
     * @param  Collection<int, ImportFolder>  $folders
     * @return array<int, array{album_name: string}> by id
     */
    public function for(Collection $folders): array
    {
        $taken = $names = [];

        foreach ($folders->sortBy('path', SORT_STRING) as $folder) {
            $name = $this->nameFrom($folder->title) ?? $this->nameFrom($folder->name()) ?? 'Album';
            $plain = $name;

            for ($number = $taken[mb_strtolower($plain)] ?? 2; isset($taken[mb_strtolower($name)]); $number++) {
                $name = rtrim(mb_substr($plain, 0, Album::NAME_MAX - strlen(" ({$number})")))." ({$number})";
                // Where to go on for the next one.
                $taken[mb_strtolower($plain)] = $number + 1;
            }

            $taken[mb_strtolower($name)] ??= 2;
            $names[$folder->id] = ['album_name' => $name];
        }

        return $names;
    }

    private function nameFrom(?string $title): ?string
    {
        return $this->albums->validName(mb_substr(FileName::normalize(trim((string) $title)), 0, Album::NAME_MAX));
    }
}
