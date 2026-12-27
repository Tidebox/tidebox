<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Mail\TestMail;
use App\Models\ServerAlert;
use App\Services\Alerts\AlertCenter;
use App\Services\Alerts\AlertText;
use App\Services\Mail\MailFailed;
use App\Services\Mail\MailServer;
use App\Services\Mail\Outbox;
use App\Services\ServerSettings;
use App\Services\StorageUsage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Settings > E-mail and alerts (docs/email.md): the mail server Tidebox
 * sends through, what the admin is told about and at which addresses, and
 * whether the sign-in page offers "Forgot password?". Admins only, behind
 * a recent password confirmation: whoever chooses the mail server reads
 * the one-time links it carries.
 */
class EmailController extends Controller
{
    /** Addresses the alerts can go to. */
    private const MAX_RECIPIENTS = 5;

    public function index(Request $request, Outbox $outbox, StorageUsage $usage): Response
    {
        Gate::authorize('admin');

        $configured = MailServer::configured();

        return Inertia::render('settings/Email', [
            'server' => MailServer::describe(),
            'configured' => $configured,
            'failure' => $configured ? $outbox->lastFailure() : null,
            'alerts' => [
                'recipients' => MailServer::alertRecipients(),
                'backup' => (bool) config('tidebox.alerts.backup'),
                'space' => (bool) config('tidebox.alerts.space'),
                'low_space' => max((int) config('tidebox.alerts.low_space_bytes'), 2 * $usage->diskReserve()),
                'open' => $configured ? $this->open() : [],
            ],
            'passwordReset' => (bool) config('tidebox.password_reset'),
            'ownEmail' => (string) $request->user()->email,
            'maxRecipients' => self::MAX_RECIPIENTS,
        ]);
    }

    /**
     * PUT settings/email/server: keep a mail server, but only one that has
     * just taken a test message (JSON, the dialog stays open with the
     * reason otherwise).
     */
    public function updateServer(Request $request, Outbox $outbox): JsonResponse
    {
        Gate::authorize('admin');

        $data = $request->validate([
            'host' => ['required', 'string', 'max:253', 'regex:/\A[A-Za-z0-9]([A-Za-z0-9.\-]*[A-Za-z0-9])?\z/'],
            'port' => ['required', 'integer', 'between:1,65535'],
            'security' => ['required', Rule::in(MailServer::SECURITY)],
            'username' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:1024'],
            'from' => ['required', 'string', 'email', 'max:255'],
            'test_to' => ['required', 'string', 'email', 'max:255'],
        ], ['host.regex' => __('mail.validation.host')], [
            'host' => __('mail.fields.host'),
            'port' => __('mail.fields.port'),
            'username' => __('mail.fields.username'),
            'password' => __('mail.fields.password'),
            'from' => __('mail.fields.from'),
            'test_to' => __('mail.fields.test_to'),
        ]);

        $server = [
            'host' => strtolower($data['host']),
            'port' => (int) $data['port'],
            'security' => $data['security'],
            'username' => ($data['username'] ?? null) ?: null,
            'password' => null,
            'from' => $data['from'],
        ];
        $server['password'] = $this->passwordFor($server, $data['password'] ?? null);

        @set_time_limit(120);

        try {
            $outbox->test($server, $data['test_to']);
        } catch (MailFailed $e) {
            return $this->refused($e);
        }

        MailServer::save($server);
        ServerSettings::save(['alert_locale' => app()->getLocale()]);
        Log::info('Mail server saved.', ['by' => (int) $request->user()->id, 'host' => $server['host'], 'port' => $server['port']]);

        return response()->json(['sent_to' => $data['test_to']]);
    }

    /** DELETE settings/email/server: Tidebox stops sending (or goes back to MAIL_*). */
    public function destroyServer(Request $request, Outbox $outbox): RedirectResponse
    {
        Gate::authorize('admin');

        MailServer::forget();
        $outbox->forgetFailure();
        AlertCenter::forget();
        Log::info('Mail server removed.', ['by' => (int) $request->user()->id]);

        return to_route('settings.email');
    }

    /** POST settings/email/test: a test message to everybody the alerts go to. */
    public function test(Outbox $outbox): JsonResponse
    {
        Gate::authorize('admin');

        @set_time_limit(120);

        try {
            $sent = $outbox->send(MailServer::alertRecipients(), new TestMail(MailServer::describe()['host']));
        } catch (MailFailed $e) {
            return $this->refused($e);
        }

        return response()->json(['sent_to' => implode(', ', $sent)]);
    }

    /** PUT settings/email: the switches and the addresses, whichever are sent. */
    public function update(Request $request): RedirectResponse
    {
        Gate::authorize('admin');

        $data = $request->validate([
            'backup' => ['sometimes', 'boolean'],
            'space' => ['sometimes', 'boolean'],
            'password_reset' => ['sometimes', 'boolean'],
            'recipients' => ['sometimes', 'array', 'min:1', 'max:'.self::MAX_RECIPIENTS],
            'recipients.*' => ['required', 'string', 'email', 'max:255', 'distinct:ignore_case'],
        ], [
            'recipients.*.email' => __('mail.validation.recipient', ['address' => ':input']),
            'recipients.max' => __('mail.validation.recipients_max', ['max' => self::MAX_RECIPIENTS]),
            'recipients.min' => __('mail.validation.recipients_min'),
        ]);

        $settings = ['alert_locale' => app()->getLocale()];

        foreach (['backup' => 'alert_backup', 'space' => 'alert_space', 'password_reset' => 'password_reset'] as $field => $setting) {
            if (array_key_exists($field, $data)) {
                $settings[$setting] = (bool) $data[$field];
            }
        }

        if (isset($data['recipients'])) {
            $settings['alert_recipients'] = array_values($data['recipients']);
        }

        ServerSettings::save($settings);

        return to_route('settings.email');
    }

    /**
     * The password to use: the one typed, else the saved one, but only for
     * the same user on the same server. Without that rule whoever has the
     * page open could send the saved password to a server of their own. Nor
     * does it go out unencrypted because of one changed menu.
     *
     * @param  array{host: string, security: string, username: ?string}  $server
     */
    private function passwordFor(array $server, #[\SensitiveParameter] ?string $typed): ?string
    {
        if ($server['username'] === null) {
            return null;
        }

        if ($typed !== null && $typed !== '') {
            return $typed;
        }

        $current = MailServer::describe();

        if (! $current['has_password']) {
            throw ValidationException::withMessages(['password' => __('mail.validation.password')]);
        }

        if ($current['host'] !== $server['host'] || $current['username'] !== $server['username']) {
            throw ValidationException::withMessages(['password' => __('mail.validation.password_again')]);
        }

        if ($server['security'] === MailServer::NONE && $current['security'] !== MailServer::NONE) {
            throw ValidationException::withMessages(['password' => __('mail.validation.password_clear')]);
        }

        return MailServer::savedPassword();
    }

    private function refused(MailFailed $e): JsonResponse
    {
        return response()->json(['code' => $e->reason, 'message' => $e->getMessage()], 422);
    }

    /**
     * The problems the admin was told about and that last.
     *
     * @return list<array{key: string, title: string, page: string, at: string, sent: bool}>
     */
    private function open(): array
    {
        try {
            return ServerAlert::query()
                ->whereNull('closed_at')
                ->orderBy('opened_at')
                ->orderBy('id')
                ->get()
                ->map(static fn (ServerAlert $alert): array => [
                    'key' => $alert->key,
                    'title' => AlertText::title($alert->kind, $alert->data),
                    'page' => AlertText::page($alert->kind),
                    'at' => ($alert->notified_at ?? $alert->opened_at)->toIso8601String(),
                    'sent' => $alert->notified_at !== null,
                ])
                ->all();
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }
}
