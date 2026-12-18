/**
 * The icons the owner can give their avatar. The same list lives on the
 * server (app/Support/AvatarAppearance.php, the validation): add a value to
 * both together. The colours are the folder colours (lib/folderAppearance).
 */
export const AVATAR_ICONS = [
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
] as const;

export type AvatarIcon = (typeof AVATAR_ICONS)[number];

export function avatarIcon(value: unknown): AvatarIcon | null {
    return AVATAR_ICONS.includes(value as AvatarIcon)
        ? (value as AvatarIcon)
        : null;
}

/** The first letter of a name, for the default avatar. */
export function initialOf(name: string | null | undefined): string {
    return Array.from(name?.trim() ?? '')[0]?.toUpperCase() ?? '?';
}
