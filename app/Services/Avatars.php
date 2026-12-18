<?php

namespace App\Services;

use App\Models\File;
use App\Models\User;
use GdImage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The owner's avatar: an icon and a colour (users.avatar_icon and
 * avatar_color, see App\Support\AvatarAppearance), or a picture.
 *
 * A picture, uploaded or taken from one of the owner's photos, is always
 * re-encoded here: cropped to the centre square, scaled down to EDGE pixels
 * and written as WebP (PNG where GD has no WebP), so whatever was sent
 * never reaches a browser as is. The bytes are kept, base64, in
 * user_avatars; users.avatar_image_at says a picture is in use and versions
 * its URL. Choosing an icon removes the picture.
 */
final class Avatars
{
    /** Side of the stored square picture, in pixels. */
    public const EDGE = 256;

    /** Largest upload accepted, in kilobytes (the browser sends a smaller copy). */
    public const MAX_UPLOAD_KB = 15 * 1024;

    /** Largest picture decoded, in pixels (GD holds about 4 bytes each). */
    private const MAX_PIXELS = 25_000_000;

    /**
     * What the pages need to draw the avatar (shared as auth.avatar).
     *
     * @return array{icon: ?string, color: ?string, image: ?string}|null
     */
    public function payload(?User $user): ?array
    {
        if ($user === null) {
            return null;
        }

        return [
            'icon' => $user->avatar_icon,
            'color' => $user->avatar_color,
            'image' => $user->avatar_image_at !== null
                ? route('settings.avatar.image', ['v' => $user->avatar_image_at->getTimestamp()])
                : null,
        ];
    }

    /** An icon and colour (null: the initial, the primary colour); the picture goes. */
    public function setAppearance(User $user, ?string $icon, ?string $color): void
    {
        DB::transaction(function () use ($user, $icon, $color): void {
            DB::table('user_avatars')->where('user_id', $user->id)->delete();

            $user->forceFill([
                'avatar_icon' => $icon,
                'avatar_color' => $color,
                'avatar_image_at' => null,
            ])->save();
        });
    }

    /**
     * A picture from the bytes of an image file.
     *
     * @throws ValidationException when the bytes are not an image GD can read
     */
    public function setImage(User $user, string $bytes, string $field = 'image'): void
    {
        [$mime, $encoded] = $this->render($bytes, $field);
        $now = now();

        DB::transaction(function () use ($user, $mime, $encoded, $now): void {
            DB::table('user_avatars')->updateOrInsert(
                ['user_id' => $user->id],
                ['mime' => $mime, 'image' => base64_encode($encoded), 'created_at' => $now, 'updated_at' => $now],
            );

            $user->forceFill(['avatar_image_at' => $now])->save();
        });
    }

    /**
     * The bytes of one of the owner's photos to make a picture from: its
     * thumbnail, or the original of a small image without one.
     *
     * @throws ValidationException when the file has neither
     */
    public function bytesOf(File $file, string $field = 'file'): string
    {
        try {
            if ($file->thumb_path) {
                $thumbs = File::thumbStorage();

                if ($thumbs->exists($file->thumb_path)) {
                    return (string) $thumbs->get($file->thumb_path);
                }
            }

            if ($file->isImage() && $file->disk_path && (int) $file->size <= File::THUMB_FALLBACK_MAX_BYTES) {
                return (string) File::storage()->get($file->disk_path);
            }
        } catch (Throwable) {
            // Unreadable store: the same answer as no picture.
        }

        throw ValidationException::withMessages([$field => __('settings.avatar.no_picture')]);
    }

    /**
     * The stored picture.
     *
     * @return array{mime: string, bytes: string}|null
     */
    public function image(User $user): ?array
    {
        if ($user->avatar_image_at === null) {
            return null;
        }

        $row = DB::table('user_avatars')->where('user_id', $user->id)->first(['mime', 'image']);
        $bytes = $row ? base64_decode((string) $row->image, true) : false;

        return $bytes === false ? null : ['mime' => (string) $row->mime, 'bytes' => $bytes];
    }

    /**
     * Crop to the centre square, scale to EDGE and encode.
     *
     * @return array{0: string, 1: string} mime and bytes
     */
    private function render(string $bytes, string $field): array
    {
        $info = @getimagesizefromstring($bytes);

        if ($info === false) {
            throw ValidationException::withMessages([$field => __('settings.avatar.unreadable')]);
        }

        [$width, $height] = $info;

        if ($width < 1 || $height < 1 || $width * $height > self::MAX_PIXELS) {
            throw ValidationException::withMessages([$field => __('settings.avatar.too_large')]);
        }

        $source = @imagecreatefromstring($bytes);

        if (! $source instanceof GdImage) {
            throw ValidationException::withMessages([$field => __('settings.avatar.unreadable')]);
        }

        if (($info[2] ?? null) === IMAGETYPE_JPEG) {
            $source = $this->upright($source, $bytes);
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $side = min($width, $height);
        $edge = min(self::EDGE, $side);

        $out = imagecreatetruecolor($edge, $edge);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, (int) imagecolorallocatealpha($out, 0, 0, 0, 127));
        imagecopyresampled(
            $out, $source, 0, 0,
            intdiv($width - $side, 2), intdiv($height - $side, 2),
            $edge, $edge, $side, $side,
        );

        ob_start();

        if (function_exists('imagewebp')) {
            imagewebp($out, null, 86);
            $mime = 'image/webp';
        } else {
            imagepng($out);
            $mime = 'image/png';
        }

        return [$mime, (string) ob_get_clean()];
    }

    /** A JPEG turned the way its EXIF orientation says (phones store it rotated). */
    private function upright(GdImage $image, string $bytes): GdImage
    {
        if (! function_exists('exif_read_data')) {
            return $image;
        }

        try {
            $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($bytes));
        } catch (Throwable) {
            return $image;
        }

        $angle = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180,
            6 => 270,
            8 => 90,
            default => 0,
        };

        if ($angle === 0) {
            return $image;
        }

        $rotated = imagerotate($image, $angle, 0);

        return $rotated instanceof GdImage ? $rotated : $image;
    }
}
