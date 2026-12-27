<?php

namespace App\Mail;

use App\Services\Backup\BackupSchedule;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Throwable;

/** A date in an e-mail: the language of the message, the server's time zone. */
final class MailDate
{
    public static function format(CarbonInterface|string|null $date): string
    {
        if ($date === null || $date === '') {
            return '';
        }

        try {
            return CarbonImmutable::parse($date)
                ->setTimezone(BackupSchedule::timezone())
                ->locale(app()->getLocale())
                ->isoFormat('LLL');
        } catch (Throwable) {
            return '';
        }
    }
}
