<?php

namespace App\Console;

use Illuminate\Console\Command;
use Symfony\Component\Console\Input\StringInput;

/**
 * The name an artisan command had before the project was renamed from
 * CloudSpace to Tidebox ("cloudspace:fsck" for "tidebox:fsck"), kept so cron
 * jobs, systemd units and scripts that still use it keep working.
 *
 * Hidden from "artisan list". It accepts any arguments and options and runs
 * the renamed command with exactly the same ones (the command line is passed
 * through unchanged, only the command name is swapped).
 */
class LegacyCommandAlias extends Command
{
    /** Every command renamed from cloudspace:<name> to tidebox:<name>. */
    public const NAMES = [
        'app-release', 'auto-albums', 'backup', 'checksum', 'doctor',
        'file-changes', 'fsck', 'import', 'manifest', 'media-scan',
        'prune-dav', 'prune-uploads', 'purge-login-requests', 'purge-trash',
        'thumbs', 'user',
    ];

    protected $hidden = true;

    public function __construct(string $name, private readonly string $target)
    {
        $this->name = $name;
        $this->description = "Old name of {$target}";

        parent::__construct();

        // The target command validates the arguments; this one takes any.
        $this->ignoreValidationErrors();
    }

    public function handle(): int
    {
        $line = (string) $this->input;
        $position = strpos($line, (string) $this->getName());

        $line = $position === false
            ? $this->target.' '.$line
            : substr_replace($line, $this->target, $position, strlen((string) $this->getName()));

        $command = $this->getApplication()?->find($this->target);

        if ($command === null) {
            $this->error("{$this->target} is not available.");

            return self::FAILURE;
        }

        $input = new StringInput($line);
        $input->setInteractive($this->input->isInteractive());

        return $command->run($input, $this->output);
    }
}
