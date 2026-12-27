<?php

// E-mail all'amministratore sul server (App\Services\Alerts\AlertText):
// titolo, testo e cosa fare per ogni tipo di problema, e "solved" quando
// è finito.
return [

    'subject_problem' => '[Tidebox]',
    'subject_solved' => '[Tidebox] Risolto:',
    'title_problems' => ':count problema da guardare|:count problemi da guardare',
    'title_solved' => ':count problema risolto|:count problemi risolti',

    'note_once' => 'Ricevi una sola e-mail per problema, non una al giorno. Ne arriva un\'altra quando è risolto.',
    'note_settings' => 'Inviata dal Tidebox su :address. Scegli cosa farti segnalare in Impostazioni > E-mail e avvisi.',

    'open' => [
        'backups' => 'Apri Backup',
        'storage' => 'Apri Spazio',
    ],

    'last_ok' => 'Ultimo backup riuscito: :last_ok.',
    'last_ok_never' => 'Nessuna copia riuscita finora.',
    'files_unsaved' => 'Anche i tuoi file non hanno un backup finché non aggiungi una destinazione in Impostazioni > Backup.',

    'backup_failed' => [
        'title' => 'Il backup su «:name» non è riuscito',
        'text' => 'Il backup del :date non è stato fatto.',
        'todo' => 'I tuoi file su Tidebox ci sono tutti: manca solo la copia nuova. Tidebox riprova al prossimo backup notturno, o subito con «Fai il backup ora».',
        'solved' => 'Il backup su «:name» funziona di nuovo',
    ],

    'backup_stale' => [
        'title' => 'Nessun backup recente su «:name»',
        'text' => 'Tidebox fa un backup ogni notte, ma lì non ne arriva uno da un po\'.',
        'todo' => 'Controlla che il server sia acceso all\'ora del backup. Con Docker, controlla anche che il servizio «backup» sia attivo.',
        'solved' => 'Il backup su «:name» funziona di nuovo',
    ],

    'backup_damaged' => [
        'title' => 'I backup su «:name» sono danneggiati',
        'text' => 'Il :date Tidebox ha riletto una parte dei backup e ha trovato dei danni.',
        'todo' => 'Il disco su cui si trovano potrebbe essere alla fine. Aggiungi un\'altra destinazione in Impostazioni > Backup prima di averne bisogno.',
        'solved' => 'I backup su «:name» si rileggono di nuovo senza danni',
    ],

    'dump_failed' => [
        'title' => 'La copia notturna del database non è riuscita',
        'text' => 'La copia del :date non è stata fatta.',
        'todo' => 'Dalla pagina Backup puoi farne una subito.',
        'solved' => 'La copia notturna del database funziona di nuovo',
    ],

    'dump_stale' => [
        'title' => 'Nessuna copia recente del database',
        'text' => 'Tidebox copia il suo database ogni notte, ma non succede da un po\'.',
        'todo' => 'Controlla che il server sia acceso di notte.',
        'solved' => 'La copia notturna del database funziona di nuovo',
    ],

    'external' => [
        'title' => 'Il backup di questo server è in ritardo',
        'text' => 'Il programma che fa il backup del server non segnala un\'esecuzione riuscita da un po\'.',
        'todo' => 'Guarda il suo registro sul server.',
        'solved' => 'Il backup di questo server funziona di nuovo',
    ],

    'integrity' => [
        'title' => 'Alcuni file archiviati mancano o sono danneggiati',
        'text' => 'File che al controllo del :date mancavano dal disco o erano diversi da come erano stati salvati: :count.',
        'todo' => 'Il disco potrebbe essere alla fine. Non eliminare i vecchi backup: da lì i file si possono ancora recuperare.',
        'solved' => 'Il controllo dei file archiviati non trova più problemi',
    ],

    'space_disk' => [
        'title' => 'Il disco del server è quasi pieno',
        'text' => ':free liberi su :total.',
        'todo' => 'Quando è pieno i caricamenti si fermano. Svuota il cestino, elimina le vecchie versioni o libera spazio sul server.',
        'solved' => 'Il disco del server ha di nuovo abbastanza spazio',
    ],

    'space_allocation' => [
        'title' => 'Lo spazio dato a Tidebox è quasi finito',
        'text' => ':free ancora liberi su :total, per tutti gli account insieme.',
        'todo' => 'Quando finisce i caricamenti si fermano. Dai più spazio a Tidebox, svuota il cestino o elimina le vecchie versioni.',
        'solved' => 'Tidebox ha di nuovo abbastanza spazio',
    ],

    'reasons' => [
        'not_installed' => 'restic, il programma che fa i backup, non è installato su questo server.',
        'repo_missing' => 'I backup fatti prima non ci sono più.',
        'repo_changed' => 'Lì c\'è un altro insieme di backup, non quello fatto da questo server. Non è stato scritto niente.',
        'locked' => 'I backup lì sono bloccati da un altro backup.',
        'wrong_key' => 'I backup lì sono stati fatti con un\'altra chiave di recupero.',
        'disk_missing' => 'Il disco dei backup non è collegato.',
        'disk_unset' => 'Su questo server non è stato scelto un disco dei backup.',
        'no_space' => 'Lì non c\'è più spazio.',
        'unreachable' => 'Dall\'altra parte non risponde nessuno. Controlla che sia acceso e collegato.',
        'auth_failed' => 'Dall\'altra parte l\'accesso è stato rifiutato.',
        'host_key_changed' => 'L\'altro server risponde con una chiave diversa da quella che hai confermato.',
        'stalled' => 'Il backup non andava più avanti ed è stato fermato.',
        'cancelled' => 'Il backup è stato fermato prima della fine.',
        'dump_failed' => 'Non è stato possibile copiare il database.',
    ],

];
