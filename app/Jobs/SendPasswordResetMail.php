<?php

namespace App\Jobs;

use App\Http\Middleware\EnforceClosedFeatures;
use App\Mail\PasswordResetMail;
use App\Models\User;
use App\Services\Mail\MailFailed;
use App\Services\Mail\Outbox;
use App\Services\Users\AccountLinks;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * "Forgot password?": make a one-time link for the account of an address,
 * if there is one that can sign in, and send it there.
 *
 * The link is made here, so no token is ever written to the queue. It runs
 * right after the answer to the form (dispatchAfterResponse); an e-mail
 * the server does not take then is tried again from the queue, each time
 * with a new link. Links sent before stop working only once a newer one
 * was accepted by the mail server. The link of a failed e-mail is left to
 * expire: a server that answers too late may have delivered it.
 *
 * Anybody can type an address, and a mail server that does not answer
 * holds a process for many seconds. So for one account every request
 * counts towards the limit, sent or not, one e-mail is tried at a time and
 * one retry waits at most.
 */
class SendPasswordResetMail implements ShouldQueue
{
    use Queueable;

    /** Requests for one account that are followed in an hour, whoever asks. */
    private const PER_HOUR = 5;

    /** Longer than $timeout, so that two e-mails never go out together. */
    private const SENDING_SECONDS = 180;

    /** Longer than all the attempts of a retry. */
    private const RETRY_SECONDS = 1200;

    public int $tries = 3;

    /** Longer than a mail server can keep one attempt waiting (MailServer::TIMEOUT for each answer). */
    public int $timeout = 170;

    public bool $failOnTimeout = true;

    /** @var list<int> */
    public array $backoff = [60, 300];

    /** @param  string|null  $askedAt  set on a retry: when the link was asked for */
    public function __construct(
        private readonly string $email,
        private readonly string $locale,
        private readonly ?string $askedAt = null,
    ) {}

    public function handle(AccountLinks $links, Outbox $outbox): void
    {
        if (! EnforceClosedFeatures::passwordResetOpen()) {
            $this->retryIsOver();

            return;
        }

        $user = User::query()->whereRaw('lower(email) = ?', [Str::lower(trim($this->email))])->first();

        if ($user === null || $user->isDisabled() || $user->isBeingDeleted()) {
            Log::info('A password reset was asked for an address without an active account.');
            $this->retryIsOver();

            return;
        }

        $id = (int) $user->getKey();

        if ($this->askedAt === null) {
            if (RateLimiter::hit("password-reset-mail:{$id}", 3600) > self::PER_HOUR) {
                Log::warning('Too many password resets asked for one account: nothing sent.', ['user' => $id]);

                return;
            }
        } elseif ((int) Cache::get(self::sentKey($id)) > CarbonImmutable::parse($this->askedAt)->getTimestamp()) {
            // Asked again in the meantime, and that e-mail went out.
            $this->retryIsOver();

            return;
        }

        $sending = Cache::lock("cloudspace:password-reset-mail:{$id}", self::SENDING_SECONDS);

        if (! $sending->get()) {
            // That one may still fail: a retry looks again later.
            if ($this->askedAt !== null) {
                $this->release(30);
            }

            return;
        }

        try {
            $this->send($user, $links, $outbox);
        } finally {
            $sending->release();
        }

        $this->retryIsOver();
    }

    /** The last attempt of a retry failed too. */
    public function failed(): void
    {
        $this->retryIsOver();
    }

    /** Another e-mail that does not go out may be tried again. */
    private function retryIsOver(): void
    {
        if ($this->askedAt !== null) {
            Cache::forget($this->retryKey());
        }
    }

    /** When the last e-mail of an account went out. */
    private static function sentKey(int $id): string
    {
        return "cloudspace:password-reset-sent:{$id}";
    }

    private function retryKey(): string
    {
        return 'cloudspace:password-reset-retry:'.hash('sha256', Str::lower(trim($this->email)));
    }

    private function send(User $user, AccountLinks $links, Outbox $outbox): void
    {
        $askedAt = $this->askedAt ?? now()->toIso8601String();
        [$link, $token] = $links->passwordReset($user, null);

        try {
            $outbox->send((string) $user->email, new PasswordResetMail($links->mailUrl($link, $token), (string) $user->email, $link->expires_at), $this->locale);
        } catch (MailFailed $e) {
            // On the queue already: it knows how often and when to try again.
            if ($this->job !== null && ! $this->job instanceof SyncJob) {
                throw $e;
            }

            Log::warning('A password reset e-mail did not go out.', ['reason' => $e->reason, 'error' => $e->getMessage()]);

            // With the sync driver there is no later.
            if (config('queue.default') !== 'sync' && Cache::add($this->retryKey(), true, self::RETRY_SECONDS)) {
                self::dispatch($this->email, $this->locale, $askedAt)->delay(60);
            }

            return;
        }

        Cache::put(self::sentKey((int) $user->getKey()), now()->getTimestamp(), self::RETRY_SECONDS);
        $links->replaceRequested($link);
    }
}
