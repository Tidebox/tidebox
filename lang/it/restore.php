<?php

// tidebox:restore ("./tidebox restore"): restoring a whole server from a
// backup Tidebox made. Shown in a terminal: no markup, no angle brackets.
return [

    'usage' => 'Indica dove sono i backup: tidebox:restore disk, tidebox:restore sftp o tidebox:restore s3.',
    'no_restic' => 'restic non è installato. Nell\'immagine Docker c\'è; su un altro sistema installalo (https://restic.net) o imposta TIDEBOX_BACKUP_RESTIC.',
    'has_accounts' => 'Questo Tidebox ha già degli account: un ripristino li sostituirebbe, quindi non ho fatto niente. Per ripristinare, installa un secondo Tidebox in un\'altra cartella: curl -fsSL https://tidebox.dev/install.sh | TIDEBOX_DIR=~/tidebox-2 sh -s -- restore',
    'needs_terminal' => 'Il ripristino chiede la chiave di recupero: lancialo da un terminale (./tidebox restore).',
    'needs_yes' => 'Senza un terminale il ripristino va avanti solo con --yes.',

    'key_intro' => 'La chiave di recupero apre i backup: 10 gruppi di 4 lettere e cifre, dal file tidebox-recovery-key.txt o da dove l\'hai scritta.',
    'ask_key' => 'Chiave di recupero',
    'key_invalid' => 'Questa non è una chiave di recupero: ha 10 gruppi di 4 lettere e cifre (per esempio ABCD-EFGH-…).',
    'opening' => 'Apro i backup…',
    'no_backups' => 'Lì non ci sono backup di un server Tidebox.',
    'backups_found' => 'Ho trovato :count backup.',
    'which' => 'Quale vuoi riavere? (il primo è il più recente)',
    'no_such_backup' => 'Lì non c\'è il backup :id.',
    'date_format' => 'd/m/Y H:i',

    'reading' => 'Leggo il backup…',
    'summary' => 'Backup del :date, da :url (Tidebox :version).',
    'summary_counts' => ':accounts account, :files file, :folders cartelle.',
    'replaces_empty' => 'Il database di questo Tidebox è vuoto: lo sostituisce quello del backup.',
    'yes_no_default_yes' => '[S/n]',
    'yes_no_default_no' => '[s/N]',
    'confirm' => 'Lo ripristino adesso?',
    'nothing_done' => 'Non ho ripristinato niente.',

    'files' => 'Riporto i file (se si interrompe, rilanciandolo riparte da dove si era fermato)…',
    'progress' => ':percent % · :files di :total file · :bytes di :total_bytes',
    'files_done' => 'File riportati: :files (:bytes scaricati).',
    'database' => 'Carico il database…',
    'done' => 'File e database sono tornati.',
    'no_env' => 'Non c\'è un server ripristinato da leggere: prima fai il ripristino.',

    'sftp' => [
        'ask_target' => 'Dove sono i backup? utente@host:/cartella (per esempio backup@nas.local:/volume1/tidebox)',
        'ask_port' => 'Porta SSH di quel server',
        'bad_port' => 'La porta SSH è un numero da 1 a 65535.',
        'looking_up' => 'Cerco :host…',
        'host_key' => 'L\'altro server risponde con questa chiave:',
        'compare' => 'Confrontala con quella che mostra quel server (lì: ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub).',
        'confirm_key' => 'È il server che intendi?',
        'fingerprint_mismatch' => 'La chiave del server non è l\'impronta data con --fingerprint. Non ho fatto niente.',
        'new_key' => 'Questo computer entra con una chiave nuova, tutta sua. Aggiungi questa riga a ~/.ssh/authorized_keys di :user su :host (la riga del vecchio server puoi toglierla):',
        'press_enter' => 'Premi Invio quando la riga c\'è',
        'other_servers' => 'I backup vanno anche su altri server via SFTP (:servers). Conoscono la chiave del vecchio computer: perché i backup continuino lì, aggiungi questa riga a ~/.ssh/authorized_keys di ognuno (la riga vecchia puoi toglierla):',
    ],

    's3' => [
        'ask_target' => 'Dove sono i backup? endpoint/bucket/prefisso (per esempio s3.example.org/il-mio-bucket/tidebox)',
        'ask_access_key' => 'Chiave di accesso',
        'ask_secret' => 'Chiave segreta',
        'ask_region' => 'Regione (Invio se lo storage non la chiede)',
        'no_access_key' => 'Serve la chiave di accesso.',
        'no_secret' => 'Serve la chiave segreta.',
    ],

    'errors' => [
        'wrong_key' => 'Questa chiave non apre questi backup. Controllala, lettera per lettera.',
        'repo_missing' => 'Lì non ci sono backup di Tidebox: controlla il disco, la cartella o il bucket.',
        'disk_missing' => 'Il disco dei backup non c\'è: deve contenere la cartella tidebox-backup.',
        'unreachable' => 'L\'altro server non ha risposto: :message',
        'auth_failed_sftp' => 'L\'altro server ha rifiutato la chiave di questo computer: controlla che la riga sia in ~/.ssh/authorized_keys, poi riprova.',
        'auth_failed_s3' => 'Lo storage ha rifiutato l\'accesso: controlla la chiave di accesso e la chiave segreta.',
        'host_key_changed' => 'L\'altro server ha cambiato chiave durante il collegamento. Controlla perché, poi riprova.',
        'busy' => 'Su questo server è in corso un backup o un altro ripristino: aspetta che finisca.',
        'no_space' => 'Durante il ripristino lo spazio su questo computer è finito: liberane un po\', poi rilancia il ripristino (riparte da dove si era fermato).',
        'failed' => 'Il ripristino non è riuscito: :message',
    ],

];
