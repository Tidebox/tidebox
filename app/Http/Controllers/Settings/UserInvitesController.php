<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Mail\InviteMail;
use App\Models\AccountLink;
use App\Models\User;
use App\Services\Mail\MailFailed;
use App\Services\Mail\Outbox;
use App\Services\Users\AccountLinks;
use App\Services\Users\AccountManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Settings > Users > Invite: links that create a new account. The admin
 * copies the link and sends it themselves, or, when a mail server is set
 * up and the invite has an address, Tidebox e-mails it ("send"). The link
 * travels to the page once either way, as flash data; only its hash is
 * stored, so a lost link is replaced (renew), never shown again. Admins
 * only.
 */
class UserInvitesController extends Controller
{
    public function __construct(
        private readonly AccountLinks $links,
        private readonly Outbox $outbox,
    ) {}

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('admin');

        $data = $request->validate([
            'email' => ['nullable', 'string', 'email', 'max:255'],
            'name' => ['nullable', 'string', 'max:255'],
            'is_admin' => ['required', 'boolean'],
            'quota_gb' => ['nullable', 'numeric'],
            'send' => ['sometimes', 'boolean'],
        ]);

        $email = filled($data['email'] ?? null) ? Str::lower(trim((string) $data['email'])) : null;

        if ($email !== null && User::query()->whereRaw('lower(email) = ?', [$email])->exists()) {
            throw ValidationException::withMessages(['email' => __('users.validation.email_taken')]);
        }

        $quota = AccountManager::quotaFromGb($data['quota_gb'] ?? null);

        if ($quota === false) {
            throw ValidationException::withMessages([
                'quota_gb' => __('users.validation.quota', ['max' => AccountManager::MAX_QUOTA_GB]),
            ]);
        }

        [$invite, $token] = $this->links->invite($request->user(), [
            'email' => $email,
            'name' => $data['name'] ?? null,
            'is_admin' => (bool) $data['is_admin'],
            'storage_quota' => $quota,
        ]);

        $this->flashLink($request, $invite, $token);

        return to_route('settings.users');
    }

    /** A new link for an unused invite; the old one stops working. */
    public function renew(Request $request, AccountLink $invite): RedirectResponse
    {
        Gate::authorize('admin');
        abort_unless($invite->kind === AccountLink::INVITE, 404);

        $token = $this->links->renew($invite);

        if ($token === null) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('users.errors.invite_used')]);
        } else {
            $this->flashLink($request, $invite, $token);
        }

        return to_route('settings.users');
    }

    public function destroy(AccountLink $invite): RedirectResponse
    {
        Gate::authorize('admin');
        abort_unless($invite->kind === AccountLink::INVITE, 404);

        $this->links->revoke($invite);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('users.toast.invite_revoked')]);

        return to_route('settings.users');
    }

    private function flashLink(Request $request, AccountLink $invite, string $token): void
    {
        $url = $this->links->url($invite, $token);
        $mail = null;

        // The link works whether or not the e-mail goes out: the page says
        // which, and shows the link to copy.
        if ($request->boolean('send') && $invite->email !== null) {
            try {
                $this->outbox->send($invite->email, new InviteMail($url, (string) $request->user()->name, $invite->expires_at));
                $mail = 'sent';
            } catch (MailFailed $e) {
                Log::warning('An invite could not be sent by e-mail.', ['invite' => $invite->id, 'reason' => $e->reason, 'error' => $e->getMessage()]);
                $mail = 'failed';
            }
        }

        Inertia::flash('accountLink', [
            'kind' => $invite->kind,
            'url' => $url,
            'mail' => $mail,
            'expires_at' => $invite->expires_at->toIso8601String(),
            'name' => $invite->name,
            'email' => $invite->email,
        ]);
    }
}
