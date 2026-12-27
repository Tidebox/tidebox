<?php

use Illuminate\Support\Facades\Schedule;

// E-mails to the admin about failed or late backups, damaged files and low
// disk space: once per problem and once when it is over. Does nothing
// until a mail server is set up (docs/email.md).
Schedule::command('tidebox:alerts')->everyFifteenMinutes()->withoutOverlapping(30);
