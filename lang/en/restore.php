<?php

// tidebox:restore ("./tidebox restore"): restoring a whole server from a
// backup Tidebox made. Shown in a terminal: no markup, no angle brackets.
return [

    'usage' => 'Say where the backups are: tidebox:restore disk, tidebox:restore sftp or tidebox:restore s3.',
    'no_restic' => 'restic is not installed. In the Docker image it is; on another system install it (https://restic.net) or set TIDEBOX_BACKUP_RESTIC.',
    'has_accounts' => 'This Tidebox already has accounts: a restore would replace them, so nothing was done. To restore, install a second Tidebox in another folder: curl -fsSL https://tidebox.dev/install.sh | TIDEBOX_DIR=~/tidebox-2 sh -s -- restore',
    'needs_terminal' => 'The restore asks for the recovery key: run it in a terminal (./tidebox restore).',
    'needs_yes' => 'Without a terminal the restore needs --yes to go on.',

    'key_intro' => 'The recovery key opens the backups: 10 groups of 4 letters and digits, from the tidebox-recovery-key.txt file or where you wrote it down.',
    'ask_key' => 'Recovery key',
    'key_invalid' => 'That is not a recovery key: it has 10 groups of 4 letters and digits (for example ABCD-EFGH-…).',
    'opening' => 'Opening the backups…',
    'no_backups' => 'There are no backups of a Tidebox server there.',
    'backups_found' => ':count backups found.',
    'which' => 'Which one do you want back? (the first is the newest)',
    'no_such_backup' => 'There is no backup :id there.',
    'date_format' => 'Y-m-d H:i',

    'reading' => 'Reading the backup…',
    'summary' => 'Backup of :date, from :url (Tidebox :version).',
    'summary_counts' => ':accounts accounts, :files files, :folders folders.',
    'replaces_empty' => 'The database of this Tidebox is empty: it is replaced by the one in the backup.',
    'yes_no_default_yes' => '[Y/n]',
    'yes_no_default_no' => '[y/N]',
    'confirm' => 'Restore it now?',
    'nothing_done' => 'Nothing was restored.',

    'files' => 'Bringing the files back (an interrupted restore starts again where it stopped)…',
    'progress' => ':percent % · :files of :total files · :bytes of :total_bytes',
    'files_done' => 'Files back: :files (:bytes downloaded).',
    'database' => 'Loading the database…',
    'done' => 'Files and database are back.',
    'no_env' => 'There is no restored server to read: run the restore first.',

    'sftp' => [
        'ask_target' => 'Where are the backups? user@host:/folder (for example backup@nas.local:/volume1/tidebox)',
        'ask_port' => 'SSH port of that server',
        'bad_port' => 'The SSH port is a number from 1 to 65535.',
        'looking_up' => 'Looking up :host…',
        'host_key' => 'The other server answers with this key:',
        'compare' => 'Compare it with the one that server shows (on it: ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub).',
        'confirm_key' => 'Is this the server you mean?',
        'fingerprint_mismatch' => 'The server\'s key is not the fingerprint given with --fingerprint. Nothing was done.',
        'new_key' => 'This computer signs in with a new key of its own. Add this line to ~/.ssh/authorized_keys of :user on :host (the line of the old server can go):',
        'press_enter' => 'Press Enter when the line is there',
        'other_servers' => 'The backups also go to other servers over SFTP (:servers). They know the key of the old computer: to keep backing up there, add this line to ~/.ssh/authorized_keys on each (the old line can go):',
    ],

    's3' => [
        'ask_target' => 'Where are the backups? endpoint/bucket/prefix (for example s3.example.org/my-bucket/tidebox)',
        'ask_access_key' => 'Access key',
        'ask_secret' => 'Secret key',
        'ask_region' => 'Region (Enter when the storage needs none)',
        'no_access_key' => 'The access key is needed.',
        'no_secret' => 'The secret key is needed.',
    ],

    'errors' => [
        'wrong_key' => 'This key does not open these backups. Check it, letter by letter.',
        'repo_missing' => 'There are no Tidebox backups there: check the disk, the folder or the bucket.',
        'disk_missing' => 'The backup disk is not there: it must hold the tidebox-backup folder.',
        'unreachable' => 'The other server did not answer: :message',
        'auth_failed_sftp' => 'The other server refused this computer\'s key: check that the line is in ~/.ssh/authorized_keys, then try again.',
        'auth_failed_s3' => 'The storage refused the sign-in: check the access key and the secret key.',
        'host_key_changed' => 'The other server changed its key while connecting. Check why, then try again.',
        'busy' => 'A backup or another restore is running on this server: wait for it to end.',
        'no_space' => 'This computer ran out of space while restoring: free some, then run the restore again (it starts where it stopped).',
        'failed' => 'The restore did not work: :message',
    ],

];
