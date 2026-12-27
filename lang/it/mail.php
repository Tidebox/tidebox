<?php

// E-mail alle persone (inviti, nuova password, messaggio di prova) e i
// testi di Impostazioni > E-mail e avvisi che arrivano dal server. Gli
// avvisi all'amministratore sono in alerts.php.
return [

    'link_until' => 'Il link funziona una volta sola, fino al :date.',
    'button_hint' => 'Se il pulsante non funziona, copia questo indirizzo nel browser:',
    'from_server' => 'Inviata dal Tidebox su :address.',

    'test' => [
        'subject' => 'Tidebox può inviare e-mail',
        'title' => 'Funziona',
        'sent_through' => 'Questo messaggio è partito da :host.',
        'text' => 'Da ora Tidebox può scriverti: avvisi su backup e spazio, inviti, link per una nuova password.',
    ],

    'invite' => [
        'subject' => ':name ti invita su Tidebox',
        'title' => 'Hai un invito per Tidebox',
        'text' => ':name ti invita su :address, un posto per i tuoi file e le tue foto. Scegli una password e il tuo account è pronto.',
        'action' => 'Crea il tuo account',
        'ignore' => 'Se non aspettavi questo invito puoi ignorare questa e-mail.',
    ],

    'reset' => [
        'subject' => 'Imposta una nuova password di Tidebox',
        'title' => 'Imposta una nuova password',
        'requested' => 'Qualcuno ha chiesto una nuova password per :account su :address.',
        'by_admin' => ':name ha creato questo link per farti impostare una nuova password per :account su :address.',
        'effect' => 'Impostandola, tutti i browser vengono disconnessi dall\'account. I tuoi file restano come sono.',
        'action' => 'Imposta una nuova password',
        'ignore' => 'Se non l\'hai chiesta puoi ignorare questa e-mail: non cambia nulla finché il link non viene usato.',
        'asked' => 'Se esiste un account con questo indirizzo, il link è in arrivo. Può volerci un minuto; guarda anche nella posta indesiderata.',
    ],

    // Names of the fields in Laravel's own messages (":Attribute non è valido.").
    'fields' => [
        'host' => 'server',
        'port' => 'porta',
        'username' => 'nome utente',
        'password' => 'password',
        'from' => 'mittente',
        'test_to' => 'indirizzo della prova',
    ],

    'validation' => [
        'host' => 'Scrivi solo il nome del server, per esempio smtp.example.org.',
        'password' => 'Inserisci la password di questa casella.',
        'password_again' => 'Il server o il nome utente sono cambiati: inserisci di nuovo la password.',
        'password_clear' => 'Senza cifratura la password viaggia in chiaro: inseriscila di nuovo per confermare.',
        'recipient' => ':address non è un indirizzo e-mail.',
        'recipients_max' => 'Al massimo :max indirizzi.',
        'recipients_min' => 'Inserisci almeno un indirizzo.',
    ],

];
