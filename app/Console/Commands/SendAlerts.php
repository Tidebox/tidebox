<?php

namespace App\Console\Commands;

use App\Services\Alerts\AlertCenter;
use App\Services\Alerts\AlertText;
use App\Services\Alerts\Reading;
use App\Services\Mail\MailServer;
use Illuminate\Console\Command;

/**
 * E-mail the admin what is newly wrong with the server, or over
 * (App\Services\Alerts\AlertCenter). Scheduled every 15 minutes. An e-mail
 * that does not go out is not a failure of the command: the next run tries
 * again, and Settings > E-mail and alerts shows it.
 */
class SendAlerts extends Command
{
    protected $signature = 'tidebox:alerts
        {--list : Show what the checks say now and send nothing}';

    protected $description = 'E-mail the admin about failed backups and low disk space, once per problem';

    public function handle(AlertCenter $alerts): int
    {
        if ($this->option('list')) {
            return $this->list($alerts);
        }

        $result = $alerts->run();

        match ($result['state']) {
            'off' => $this->line('No mail server is set up (Settings > E-mail and alerts): nothing to do.'),
            'busy' => $this->line('Another check is running.'),
            'quiet' => $this->line('Nothing new.'),
            'sent' => $this->info("Sent: {$result['problems']} new, {$result['solved']} solved."),
            'failed' => $this->warn("Not sent, tried again at the next run: {$result['error']}"),
        };

        return self::SUCCESS;
    }

    private function list(AlertCenter $alerts): int
    {
        $rows = [];

        foreach ($alerts->readings() as $group => $readings) {
            if ($readings === null) {
                $rows[] = [$group, 'could not be read (see the log)', ''];
            } elseif ($readings === []) {
                $rows[] = [$group, 'switched off, or nothing to watch', ''];
            }

            foreach ($readings ?? [] as $reading) {
                $rows[] = [$reading->key, $reading->state, $reading->state === Reading::PROBLEM ? AlertText::title($reading->kind, $reading->data) : ''];
            }
        }

        $this->table(['Check', 'State', 'Problem'], $rows);
        $this->line('Mail server: '.(MailServer::configured() ? 'set up' : 'none').'. Alerts go to: '.(implode(', ', MailServer::alertRecipients()) ?: 'nobody').'.');

        return self::SUCCESS;
    }
}
