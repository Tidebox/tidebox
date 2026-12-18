<?php

namespace App\Services;

use App\Http\Middleware\AuthenticateDevice;
use App\Models\Device;
use App\Support\UserAgentSummary;
use Illuminate\Http\Request;

/**
 * Which client opened an upload session, kept on the row so the web app
 * can show "Pixel 8 is uploading" (App\Services\UploadActivity):
 *
 *  - a paired device (the API with the device token);
 *  - a browser tab, by the "<browser>:<tab>" key its upload client sends
 *    in X-Tidebox-Client, with a "Firefox · Linux" label;
 *  - nothing (an older client): shown as "a browser".
 *
 * Visitors of an upload-only link are told apart by the session's share_id.
 */
final readonly class UploadSource
{
    public const HEADER = 'X-Tidebox-Client';

    /** The same header as sent by tabs opened before the rename to Tidebox. */
    public const LEGACY_HEADER = 'X-CloudSpace-Client';

    /** "<browser id>:<tab id>", each 8 to 36 url-safe characters. */
    private const KEY_PATTERN = '/\A[A-Za-z0-9_-]{8,36}(?::[A-Za-z0-9_-]{8,36})?\z/';

    public function __construct(
        public ?string $deviceId = null,
        public ?string $clientKey = null,
        public ?string $clientLabel = null,
    ) {}

    public static function device(Device $device): self
    {
        return new self(deviceId: (string) $device->getKey());
    }

    /** The device of an API request (AuthenticateDevice put it there). */
    public static function fromApiRequest(Request $request): self
    {
        return self::device(AuthenticateDevice::device($request));
    }

    /** A browser upload: its tab key (when sent and well formed) and a label from the User-Agent. */
    public static function fromBrowserRequest(Request $request): self
    {
        return new self(
            clientKey: self::cleanKey($request->header(self::HEADER) ?? $request->header(self::LEGACY_HEADER)),
            clientLabel: self::label($request->userAgent()),
        );
    }

    public static function cleanKey(mixed $key): ?string
    {
        return is_string($key) && preg_match(self::KEY_PATTERN, $key) === 1 ? $key : null;
    }

    /** The columns of upload_sessions this source fills. */
    public function columns(): array
    {
        return [
            'device_id' => $this->deviceId,
            'client_key' => $this->clientKey,
            'client_label' => $this->clientLabel,
        ];
    }

    /** "Firefox · Linux", "Chrome", "Android" or null. */
    private static function label(?string $userAgent): ?string
    {
        $userAgent = UserAgentSummary::clean($userAgent);
        $parts = array_filter([UserAgentSummary::family($userAgent), UserAgentSummary::system($userAgent)]);

        return $parts === [] ? null : mb_substr(implode(' · ', $parts), 0, 80);
    }
}
