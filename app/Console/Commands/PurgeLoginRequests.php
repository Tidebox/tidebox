<?php

namespace App\Console\Commands;

use App\Models\Device;
use App\Models\LoginRequest;
use Illuminate\Console\Command;

/**
 * Housekeeping for quick sign-in and devices:
 *
 *  - pending requests past their expiry are marked expired (and approved
 *    ones nobody picked up in time);
 *  - requests that expired more than LoginRequest::RETENTION_DAYS days ago
 *    are deleted, whatever their final state;
 *  - devices revoked more than that many days ago are deleted (until then
 *    the app is told "device_revoked" instead of a bare 401).
 */
class PurgeLoginRequests extends Command
{
    protected $signature = 'tidebox:purge-login-requests {--days= : Keep finished requests and revoked devices this many days}';

    protected $description = 'Expire stale quick sign-in requests and delete old requests and revoked devices';

    public function handle(): int
    {
        $days = max(0, (int) ($this->option('days') ?? LoginRequest::RETENTION_DAYS));
        $cutoff = now()->subDays($days);

        $expired = LoginRequest::query()
            ->where('status', LoginRequest::PENDING)
            ->where('expires_at', '<=', now())
            ->update(['status' => LoginRequest::EXPIRED, 'updated_at' => now()]);

        $expired += LoginRequest::query()
            ->where('status', LoginRequest::APPROVED)
            ->where('expires_at', '<=', now()->subSeconds(LoginRequest::CONSUME_GRACE))
            ->update(['status' => LoginRequest::EXPIRED, 'updated_at' => now()]);

        $deletedRequests = 0;

        do {
            $ids = LoginRequest::query()->where('expires_at', '<', $cutoff)->limit(1000)->pluck('id');

            if ($ids->isNotEmpty()) {
                $deletedRequests += LoginRequest::query()->whereIn('id', $ids)->delete();
            }
        } while ($ids->count() === 1000);

        $deletedDevices = Device::query()
            ->whereNotNull('revoked_at')
            ->where('revoked_at', '<', $cutoff)
            ->delete();

        $this->info("Expired {$expired} request(s); deleted {$deletedRequests} request(s) and {$deletedDevices} revoked device(s) older than {$days} day(s).");

        return self::SUCCESS;
    }
}
