<?php

namespace App\Services\Alerts;

use App\Mail\MailDate;

/**
 * An alert in words, in the current language (lang/<locale>/alerts.php),
 * for the e-mails and for Settings > E-mail and alerts.
 */
final class AlertText
{
    /** Codes of backup_runs.error_code with a sentence of their own. */
    private const REASONS = [
        'not_installed', 'repo_missing', 'repo_changed', 'locked', 'wrong_key', 'disk_missing', 'disk_unset', 'no_space',
        'unreachable', 'auth_failed', 'host_key_changed', 'stalled', 'cancelled', 'dump_failed',
    ];

    private const DETAIL_CHARS = 500;

    /** @param  array<string, mixed>  $data */
    public static function title(string $kind, array $data): string
    {
        return __("alerts.{$kind}.title", self::values($data));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{heading: string, lines: list<string>, detail: ?string}
     */
    public static function problem(string $kind, array $data): array
    {
        $values = self::values($data);
        $reason = $data['reason'] ?? null;
        $lines = [__("alerts.{$kind}.text", $values)];

        if (in_array($reason, self::REASONS, true)) {
            $lines[] = __("alerts.reasons.{$reason}");
        }

        if (array_key_exists('last_ok_at', $data)) {
            $lines[] = $values['last_ok'] === '' ? __('alerts.last_ok_never') : __('alerts.last_ok', $values);
        }

        $lines[] = __("alerts.{$kind}.todo", $values);

        if (($data['files_unsaved'] ?? false) === true) {
            $lines[] = __('alerts.files_unsaved');
        }

        $detail = is_string($data['detail'] ?? null) ? trim($data['detail']) : '';

        return [
            'heading' => self::title($kind, $data),
            'lines' => $lines,
            'detail' => $detail === '' ? null : mb_strimwidth($detail, 0, self::DETAIL_CHARS, '…'),
        ];
    }

    /** @param  array<string, mixed>  $data */
    public static function solved(string $kind, array $data): string
    {
        return __("alerts.{$kind}.solved", self::values($data));
    }

    /** The settings page that shows it: /settings/<page>. */
    public static function page(string $kind): string
    {
        return str_starts_with($kind, 'space_') ? 'storage' : 'backups';
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    private static function values(array $data): array
    {
        return [
            'name' => (string) ($data['name'] ?? ''),
            'date' => MailDate::format($data['at'] ?? null),
            'last_ok' => MailDate::format($data['last_ok_at'] ?? null),
            'count' => (string) ($data['count'] ?? 0),
            'free' => self::bytes((int) ($data['free'] ?? 0)),
            'total' => self::bytes((int) ($data['total'] ?? 0)),
        ];
    }

    private static function bytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
        $value = (float) max(0, $bytes);
        $unit = 0;

        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }

        $decimals = $unit > 1 && $value < 100 ? 1 : 0;
        $text = number_format($value, $decimals, app()->getLocale() === 'it' ? ',' : '.', '');

        return (string) preg_replace('/[.,]0$/', '', $text).' '.$units[$unit];
    }
}
