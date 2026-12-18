<?php

namespace App\Support;

use Illuminate\Validation\Rule;

/**
 * The icon and colour the owner can give their avatar (users.avatar_icon,
 * users.avatar_color). Names, never raw values: the colours are the folder
 * colour roles of the design system (FolderAppearance::COLORS), the icons
 * Material Symbols. A null icon is the initial of the name, a null colour
 * the primary role. The browser keeps the same icon list in
 * resources/js/lib/avatar.ts: add a value to both together.
 */
final class AvatarAppearance
{
    /** @var list<string> */
    public const ICONS = [
        'person',
        'face',
        'pets',
        'cruelty_free',
        'rocket_launch',
        'sailing',
        'waves',
        'eco',
        'local_florist',
        'bolt',
        'music_note',
        'headphones',
        'photo_camera',
        'palette',
        'sports_esports',
        'sports_soccer',
        'coffee',
        'favorite',
        'star',
        'diamond',
    ];

    /**
     * Validation rules for the two fields of a request; null resets to the
     * default (initial, primary colour).
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'icon' => ['nullable', 'string', Rule::in(self::ICONS)],
            'color' => ['nullable', 'string', Rule::in(FolderAppearance::COLORS)],
        ];
    }
}
