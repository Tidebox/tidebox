<?php

namespace App\Dav;

use App\Dav\Exception\TooManyRequests;
use App\Models\AppPassword;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Sabre\DAV\Auth\Backend\AbstractBasic;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;

/**
 * HTTP Basic authentication for WebDAV with app passwords.
 *
 * The username is the e-mail address of the account (letter case does not
 * matter); the password is an app password created under Settings >
 * Connections. The account password is never accepted here: a value that
 * is not an app password matches nothing.
 *
 * Failed attempts are counted per client address. After MAX_FAILURES
 * failures within DECAY_SECONDS every further attempt from that address is
 * answered with 429 and a Retry-After header until the window has passed,
 * without looking at the credentials at all. Requests that carry no
 * credentials (the first, anonymous request every client sends) are not
 * failures.
 */
class AppPasswordBackend extends AbstractBasic
{
    public const MAX_FAILURES = 20;

    public const DECAY_SECONDS = 300;

    /** @var string */
    protected $realm = 'Tidebox';

    private ?User $user = null;

    private ?AppPassword $appPassword = null;

    /**
     * @param  string|null  $ip  client address; the address of the current
     *                           request (trusted proxies honoured) when null
     * @param  string|null  $userAgent  the User-Agent of the current request when null
     */
    public function __construct(
        private readonly ?string $ip = null,
        private readonly ?string $userAgent = null,
    ) {}

    /** The account that authenticated, once check() has succeeded. */
    public function user(): ?User
    {
        return $this->user;
    }

    /** The app password that was used, once check() has succeeded. */
    public function appPassword(): ?AppPassword
    {
        return $this->appPassword;
    }

    /**
     * Same contract as the parent, but the principal is built from the
     * stored e-mail address, so "Me@Example.com" and "me@example.com" are
     * one principal.
     *
     * @return array{0: bool, 1: string}
     */
    public function check(RequestInterface $request, ResponseInterface $response)
    {
        $result = parent::check($request, $response);

        if ($result[0] === true && $this->user !== null) {
            return [true, $this->principalPrefix.$this->user->email];
        }

        return $result;
    }

    /**
     * @param  string  $username
     * @param  string  $password
     * @return bool
     *
     * @throws TooManyRequests
     */
    protected function validateUserPass($username, $password)
    {
        $this->user = null;
        $this->appPassword = null;

        $ip = $this->clientIp();
        $key = self::limiterKey($ip);

        if (RateLimiter::tooManyAttempts($key, self::MAX_FAILURES)) {
            throw new TooManyRequests(RateLimiter::availableIn($key));
        }

        $appPassword = AppPassword::findByPlain(is_string($password) ? $password : null);
        $user = $appPassword?->user;

        if ($appPassword === null || $user === null || ! self::sameEmail($username, $user->email)) {
            $failures = RateLimiter::hit($key, self::DECAY_SECONDS);

            if ($failures === self::MAX_FAILURES) {
                Log::warning('WebDAV sign-in blocked after repeated failures.', [
                    'ip' => $ip,
                    'failures' => $failures,
                    'seconds' => self::DECAY_SECONDS,
                ]);
            }

            return false;
        }

        // An admin disabled the account: refused while it stays disabled.
        // Not counted as a failure, so a client that keeps syncing does not
        // lock out the other accounts behind the same address.
        if ($user->isDisabled()) {
            return false;
        }

        $this->user = $user;
        $this->appPassword = $appPassword;

        Auth::setUser($user);
        $appPassword->markUsed($ip, $this->clientAgent());

        return true;
    }

    /** The rate limiter key that counts failures of one client address. */
    public static function limiterKey(?string $ip): string
    {
        return 'dav-auth|'.($ip === null || $ip === '' ? 'unknown' : $ip);
    }

    private static function sameEmail(mixed $username, ?string $email): bool
    {
        if (! is_string($username) || $email === null || $email === '') {
            return false;
        }

        return hash_equals(mb_strtolower(trim($email)), mb_strtolower(trim($username)));
    }

    private function clientIp(): ?string
    {
        return $this->ip ?? (app()->bound('request') ? request()->ip() : null);
    }

    private function clientAgent(): ?string
    {
        return $this->userAgent ?? (app()->bound('request') ? request()->userAgent() : null);
    }
}
