<?php

namespace App\Services\Mail;

use App\Models\User;
use App\Services\ServerSettings;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * The mail server Tidebox sends its e-mails through (docs/email.md).
 *
 * Settings > E-mail and alerts saves one (server_settings "mail_server",
 * the password encrypted with APP_KEY); it wins over the MAIL_* values of
 * the environment, which keep working for a host that is configured there.
 * Without either Tidebox sends nothing, and every feature that needs an
 * e-mail stays closed: configured() is the one question they ask.
 *
 * apply() lays the saved server over config/mail.php. ServerSettings calls
 * it at boot and before every job, so a long-running worker follows a
 * change made in the browser.
 */
final class MailServer
{
    /** Starts in the clear and switches to TLS, or refuses (port 587). */
    public const STARTTLS = 'starttls';

    /** TLS from the first byte (port 465). */
    public const SSL = 'ssl';

    /** No encryption: only for a relay on the same network. */
    public const NONE = 'none';

    public const SECURITY = [self::STARTTLS, self::SSL, self::NONE];

    /** Seconds to wait for the server, for the connection and for each answer. */
    public const TIMEOUT = 15;

    /** Mailers that deliver nothing. */
    private const SILENT = ['', 'log', 'array', 'null'];

    /** @var array{default: mixed, smtp: mixed, from: mixed}|null config/mail.php as the environment set it */
    private static ?array $environment = null;

    private static ?string $applied = null;

    /** The saved password cannot be decrypted (APP_KEY changed). */
    private static bool $unreadable = false;

    public static function apply(): void
    {
        // These two write the configuration to a file: never the password.
        if (app()->runningInConsole() && in_array($_SERVER['argv'][1] ?? null, ['config:cache', 'optimize'], true)) {
            return;
        }

        $server = self::saved();
        $signature = $server === null ? '' : hash('sha256', serialize($server));

        if ($signature === (self::$applied ?? '')) {
            return;
        }

        self::$environment ??= [
            'default' => config('mail.default'),
            'smtp' => config('mail.mailers.smtp'),
            'from' => config('mail.from'),
        ];
        self::$applied = $signature;
        self::$unreadable = false;

        if ($server === null) {
            config([
                'mail.default' => self::$environment['default'],
                'mail.mailers.smtp' => self::$environment['smtp'],
                'mail.from' => self::$environment['from'],
            ]);
        } else {
            try {
                config([
                    'mail.default' => 'smtp',
                    'mail.mailers.smtp' => self::transport($server, self::savedPassword()),
                    'mail.from' => self::sender($server),
                ]);
            } catch (Throwable) {
                // DecryptException, or no APP_KEY at all: never stop the boot.
                self::$unreadable = true;
            }
        }

        // A mailer built earlier in this process keeps the old server.
        if (app()->resolved('mail.manager')) {
            Mail::forgetMailers();
        }
    }

    /** Whether Tidebox can send e-mail at all. */
    public static function configured(): bool
    {
        if (self::saved() !== null) {
            return ! self::$unreadable;
        }

        return self::sends(config('mail.default'));
    }

    private static function sends(mixed $mailer): bool
    {
        return ! in_array((string) $mailer, self::SILENT, true);
    }

    /**
     * The mail server for the settings page, never with the password.
     * "security" is null where it is not known: MAIL_* uses STARTTLS only if
     * the server offers it. "fallback": MAIL_* takes over when the saved one
     * is removed.
     *
     * @return array{source: 'saved'|'env'|null, fallback: bool, unreadable: bool, mailer: string, host: ?string, port: ?int, security: ?string, username: ?string, has_password: bool, from: ?string}
     */
    public static function describe(): array
    {
        $server = self::saved();

        if ($server !== null) {
            return [
                'source' => 'saved',
                'fallback' => self::sends(self::$environment['default'] ?? null),
                'unreadable' => self::$unreadable,
                'mailer' => 'smtp',
                'host' => $server['host'],
                'port' => $server['port'],
                'security' => $server['security'],
                'username' => $server['username'],
                'has_password' => $server['password'] !== null && ! self::$unreadable,
                'from' => $server['from'],
            ];
        }

        $mailer = (string) config('mail.default');
        $configured = self::configured();
        $smtp = $configured && $mailer === 'smtp' ? (array) config('mail.mailers.smtp') : [];
        $port = isset($smtp['port']) ? (int) $smtp['port'] : null;

        return [
            'source' => $configured ? 'env' : null,
            'fallback' => false,
            'unreadable' => false,
            'mailer' => $mailer,
            'host' => isset($smtp['host']) ? (string) $smtp['host'] : null,
            'port' => $port,
            'security' => ($smtp['scheme'] ?? null) === 'smtps' || $port === 465 ? self::SSL : null,
            'username' => ($smtp['username'] ?? null) ?: null,
            'has_password' => false,
            'from' => $configured ? (string) config('mail.from.address') : null,
        ];
    }

    /**
     * Keep a mail server that was tried (Outbox::test()).
     *
     * @param  array{host: string, port: int, security: string, username: ?string, password: ?string, from: string}  $server
     */
    public static function save(array $server): void
    {
        ServerSettings::save(['mail_server' => [
            'host' => $server['host'],
            'port' => $server['port'],
            'security' => $server['security'],
            'username' => $server['username'],
            'password' => $server['password'] === null ? null : Crypt::encryptString($server['password']),
            'from' => $server['from'],
        ]]);
    }

    /** Forget the saved server: back to the environment's, or to none. */
    public static function forget(): void
    {
        ServerSettings::save(['mail_server' => null]);
    }

    /**
     * The password of the saved server, or null when there is none.
     *
     * @throws DecryptException
     */
    public static function savedPassword(): ?string
    {
        $password = self::saved()['password'] ?? null;

        return $password === null ? null : Crypt::decryptString($password);
    }

    /**
     * A mailer configuration (config/mail.php "mailers") for a server.
     *
     * @param  array{host: string, port: int, security: string, username: ?string}  $server
     * @return array<string, mixed>
     */
    public static function transport(array $server, #[\SensitiveParameter] ?string $password): array
    {
        return [
            'transport' => 'smtp',
            'scheme' => $server['security'] === self::SSL ? 'smtps' : 'smtp',
            'host' => $server['host'],
            'port' => $server['port'],
            'username' => $server['username'],
            'password' => $password,
            'timeout' => self::TIMEOUT,
            'local_domain' => config('mail.mailers.smtp.local_domain'),
            // STARTTLS is required, not tried: a server (or somebody in
            // between) that does not offer it never sees the password.
            'auto_tls' => $server['security'] !== self::NONE,
            'require_tls' => $server['security'] === self::STARTTLS,
        ];
    }

    /**
     * @param  array{from: string}  $server
     * @return array{address: string, name: string}
     */
    public static function sender(array $server): array
    {
        return ['address' => $server['from'], 'name' => (string) config('app.name', 'Tidebox')];
    }

    /**
     * Who gets the alerts: the addresses chosen on the page, else the
     * first active admin.
     *
     * @return list<string>
     */
    public static function alertRecipients(): array
    {
        $chosen = array_values(array_filter((array) config('tidebox.alerts.recipients'), is_string(...)));

        if ($chosen !== []) {
            return $chosen;
        }

        $owner = User::query()
            ->where('is_admin', true)
            ->whereNull('disabled_at')
            ->whereNull('deleting_at')
            ->orderBy('id')
            ->value('email');

        return $owner === null ? [] : [(string) $owner];
    }

    /** @return array{host: string, port: int, security: string, username: ?string, password: ?string, from: string}|null */
    private static function saved(): ?array
    {
        $server = config('tidebox.mail_server');

        if (! is_array($server) || ! is_string($server['host'] ?? null) || ! is_string($server['from'] ?? null)) {
            return null;
        }

        return [
            'host' => $server['host'],
            'port' => (int) ($server['port'] ?? 587),
            'security' => in_array($server['security'] ?? null, self::SECURITY, true) ? $server['security'] : self::STARTTLS,
            'username' => is_string($server['username'] ?? null) ? $server['username'] : null,
            'password' => is_string($server['password'] ?? null) ? $server['password'] : null,
            'from' => $server['from'],
        ];
    }
}
