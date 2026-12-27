<?php

// E-mails to the admin about the server (App\Services\Alerts\AlertText):
// title, text and todo of each kind of problem, and "solved" once it is
// over.
return [

    'subject_problem' => '[Tidebox]',
    'subject_solved' => '[Tidebox] Solved:',
    'title_problems' => ':count problem to look at|:count problems to look at',
    'title_solved' => ':count problem is over|:count problems are over',

    'note_once' => 'You get one e-mail per problem, not one a day. Another one comes when it is over.',
    'note_settings' => 'Sent by the Tidebox at :address. Choose what you are told about in Settings > E-mail and alerts.',

    'open' => [
        'backups' => 'Open Backups',
        'storage' => 'Open Storage',
    ],

    'last_ok' => 'Last good backup: :last_ok.',
    'last_ok_never' => 'No good copy so far.',
    'files_unsaved' => 'There is no backup of your files either until you add a destination in Settings > Backups.',

    'backup_failed' => [
        'title' => 'The backup to ":name" failed',
        'text' => 'The backup of :date was not made.',
        'todo' => 'Your files on Tidebox are all there: only the new copy is missing. Tidebox tries again at the next nightly backup, or right away with "Back up now".',
        'solved' => 'The backup to ":name" works again',
    ],

    'backup_stale' => [
        'title' => 'No recent backup on ":name"',
        'text' => 'Tidebox makes a backup every night, but none has arrived there for a while.',
        'todo' => 'Check that the server is switched on at the time of the backup. In Docker, also check that the "backup" service is running.',
        'solved' => 'The backup to ":name" works again',
    ],

    'backup_damaged' => [
        'title' => 'The backups on ":name" are damaged',
        'text' => 'On :date Tidebox read part of the backups back and found damage.',
        'todo' => 'The disk they are on may be failing. Add another destination in Settings > Backups before you need this one.',
        'solved' => 'The backups on ":name" can be read again without damage',
    ],

    'dump_failed' => [
        'title' => 'The nightly copy of the database failed',
        'text' => 'The copy of :date was not made.',
        'todo' => 'The Backups page can make one right away.',
        'solved' => 'The nightly copy of the database works again',
    ],

    'dump_stale' => [
        'title' => 'No recent copy of the database',
        'text' => 'Tidebox copies its database every night, but it has not happened for a while.',
        'todo' => 'Check that the server is switched on at night.',
        'solved' => 'The nightly copy of the database works again',
    ],

    'external' => [
        'title' => 'The backup of this server is late',
        'text' => 'The backup job of the server has not reported a good run for a while.',
        'todo' => 'Look at its log on the server.',
        'solved' => 'The backup of this server works again',
    ],

    'integrity' => [
        'title' => 'Some stored files are missing or damaged',
        'text' => 'The check of :date found this many files missing from the disk or different from what was stored: :count.',
        'todo' => 'The disk may be failing. Do not delete old backups: the files can still be recovered from there.',
        'solved' => 'The check of the stored files finds no more problems',
    ],

    'space_disk' => [
        'title' => 'The disk of the server is almost full',
        'text' => ':free free out of :total.',
        'todo' => 'When it is full, uploads stop. Empty the trash, delete old versions or free space on the server.',
        'solved' => 'The disk of the server has enough space again',
    ],

    'space_allocation' => [
        'title' => 'The space given to Tidebox is almost used up',
        'text' => ':free left out of :total, for every account together.',
        'todo' => 'When it is used up, uploads stop. Give Tidebox more space, empty the trash or delete old versions.',
        'solved' => 'Tidebox has enough space again',
    ],

    'reasons' => [
        'not_installed' => 'restic, the program that makes the backups, is not installed on this server.',
        'repo_missing' => 'The backups made before are no longer there.',
        'repo_changed' => 'Another set of backups is there, not the one this server made. Nothing was written.',
        'locked' => 'The backups there are locked by another backup.',
        'wrong_key' => 'The backups there were made with another recovery key.',
        'disk_missing' => 'The backup disk is not connected.',
        'disk_unset' => 'No backup disk is chosen on this server.',
        'no_space' => 'There is no space left there.',
        'unreachable' => 'The other end did not answer. Check that it is switched on and connected.',
        'auth_failed' => 'The other end refused the sign-in.',
        'host_key_changed' => 'The other server answers with another key than the one you confirmed.',
        'stalled' => 'The backup stopped making progress and was stopped.',
        'cancelled' => 'The backup was stopped before the end.',
        'dump_failed' => 'The database could not be copied.',
    ],

];
