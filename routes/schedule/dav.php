<?php

use Illuminate\Support\Facades\Schedule;

// Expired WebDAV lock rows and the metadata files WebDAV clients leave
// next to real ones (._*, .DS_Store, Office and LibreOffice lock files),
// once nobody wrote them for 24 hours. Cheap; after the trash purge (04:10).
Schedule::command('tidebox:prune-dav')->dailyAt('04:40')->withoutOverlapping();
