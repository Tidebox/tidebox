<?php

use Illuminate\Support\Facades\Schedule;

// Invite and password reset links (Settings > Users): delete the ones that
// expired or were used more than 30 days ago. Outside the backup window.
Schedule::command('tidebox:prune-account-links')->dailyAt('04:45')->withoutOverlapping();
