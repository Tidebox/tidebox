import { router } from '@inertiajs/vue3';
import axios, { isAxiosError } from 'axios';
import {
    destroy,
    destroyPairing,
    index,
    storePairing,
} from '@/actions/App/Http/Controllers/Settings/DevicesController';

/** Device::PLATFORMS */
export type DevicePlatform =
    | 'android'
    | 'ios'
    | 'windows'
    | 'macos'
    | 'linux'
    | 'desktop'
    | 'other';

/** A phone or tablet; anything else is drawn as a computer. */
export function isMobilePlatform(platform: string | null | undefined): boolean {
    return platform === 'android' || platform === 'ios';
}

/** Material Symbols glyph for a device of that platform. */
export function platformIcon(platform: string | null | undefined): string {
    switch (platform) {
        case 'android':
            return 'phone_android';
        case 'ios':
            return 'phone_iphone';
        case 'macos':
            return 'laptop_mac';
        case 'windows':
            return 'desktop_windows';
        case 'linux':
        case 'desktop':
            return 'computer';
        default:
            return 'devices';
    }
}

/** One paired device, as DevicesController::index() lists it. */
export type PairedDevice = {
    id: string;
    name: string;
    platform: DevicePlatform | string;
    created_at: string | null;
    last_used_at: string | null;
    last_ip: string | null;
    revoked_at: string | null;
    /** The camera backup the app set up; null when it never did. */
    camera_backup: CameraBackup | null;
    /** The WebDAV app password issued at pairing; null once revoked on its own. */
    app_password: {
        id: number;
        name: string;
        hint: string;
        last_used_at: string | null;
    } | null;
};

/** Camera backup of a device, as DevicesController::index() reports it. */
export type CameraBackup = {
    enabled: boolean;
    folder_id: string | null;
    /** Names joined by " / ", "" for the root. */
    folder_path: string | null;
    /** ok, trashed, missing (deleted for good), or null when none was chosen. */
    folder_status: 'ok' | 'trashed' | 'missing' | null;
    last_success_at: string | null;
};

export type DeviceList = {
    devices: PairedDevice[];
    limit: number;
};

/** A one-time pairing code, as DevicesController::storePairing() returns it. */
export type PairingCode = {
    code: string;
    /** tidebox://pair?url=…&code=… */
    link: string;
    server: string;
    /** This page came through Cloudflare Access: the app cannot pass it. */
    behind_access: boolean;
    /** data: URI of the QR code image. */
    qr: string;
    expires_at: string;
    expires_in: number;
};

/**
 * The settings endpoints sit behind the password confirmation. When it has
 * expired they answer 423: reloading the page leads to the confirmation
 * form, and back here afterwards.
 */
export function needsPasswordConfirmation(error: unknown): boolean {
    if (isAxiosError(error) && error.response?.status === 423) {
        router.reload();

        return true;
    }

    return false;
}

/** The stable error code of a JSON error answer, if any. */
export function errorCode(error: unknown): string | null {
    if (!isAxiosError(error)) {
        return null;
    }

    const code = (error.response?.data as { code?: unknown } | undefined)?.code;

    return typeof code === 'string' ? code : null;
}

export async function fetchDevices(): Promise<DeviceList> {
    const response = await axios.get<DeviceList>(index.url());

    return response.data;
}

export async function createPairingCode(): Promise<PairingCode> {
    const response = await axios.post<PairingCode>(storePairing.url());

    return response.data;
}

export async function discardPairingCode(): Promise<void> {
    await axios.delete(destroyPairing.url());
}

export async function revokeDevice(id: string): Promise<void> {
    await axios.delete(destroy.url(id));
}

/** "abcdefgh…" as "abcd efgh …", easier to read and type. */
export function groupCode(code: string, size = 4): string {
    return (code.match(new RegExp(`.{1,${size}}`, 'g')) ?? [code]).join(' ');
}
