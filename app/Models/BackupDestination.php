<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * A place where Tidebox keeps restic snapshots of this server
 * (App\Services\Backup\Destinations builds the restic repository and its
 * environment from it).
 *
 * settings, by kind:
 *  - disk: {} (the disk mounted at tidebox.backup.disk_mount);
 *  - sftp: {user, host, port, path};
 *  - s3:   {endpoint, bucket, prefix, region, access_key, secret_key}.
 *
 * @property int $id
 * @property string $kind disk | sftp | s3
 * @property string $name
 * @property array<string, mixed> $settings
 * @property string|null $repository_id
 * @property string|null $host_key
 * @property bool $enabled
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class BackupDestination extends Model
{
    public const DISK = 'disk';

    public const SFTP = 'sftp';

    public const S3 = 's3';

    public const KINDS = [self::DISK, self::SFTP, self::S3];

    protected $fillable = ['kind', 'name', 'settings', 'repository_id', 'host_key', 'enabled'];

    protected $hidden = ['settings', 'host_key'];

    protected $casts = [
        'settings' => 'encrypted:array',
        'enabled' => 'boolean',
    ];

    public function runs(): HasMany
    {
        return $this->hasMany(BackupRun::class, 'destination_id');
    }

    /** The newest backup run of this destination, whatever its result. */
    public function lastBackup(): HasOne
    {
        // The kind goes inside ofMany: a where() outside it would filter the
        // newest run of any kind, and give nothing when that was a check.
        return $this->hasOne(BackupRun::class, 'destination_id')
            ->ofMany(['started_at' => 'max', 'id' => 'max'], static function ($query): void {
                $query->where('kind', BackupRun::BACKUP);
            });
    }

    /** Where the snapshots are, for people (never with a secret). */
    public function location(): string
    {
        $s = $this->settings;

        return match ($this->kind) {
            self::DISK => rtrim((string) (config('tidebox.backup.disk_host') ?: config('tidebox.backup.disk_mount')), '/').'/tidebox-backup',
            self::SFTP => sprintf('%s@%s%s:%s', $s['user'] ?? '', $s['host'] ?? '', ((int) ($s['port'] ?? 22)) !== 22 ? ':'.(int) $s['port'] : '', $s['path'] ?? ''),
            self::S3 => rtrim((string) ($s['endpoint'] ?? ''), '/').'/'.($s['bucket'] ?? '').(($s['prefix'] ?? '') !== '' ? '/'.$s['prefix'] : ''),
            default => '',
        };
    }
}
