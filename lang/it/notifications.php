<?php

// E-mail dell'account (reimpostazione password, verifica indirizzo) e
// cornice di ogni e-mail inviata dall'applicazione.
return [

    'greeting' => 'Ciao!',
    'greeting_error' => 'Ops!',
    'salutation' => 'Cordiali saluti,',
    'subcopy' => 'Se il pulsante ":action" non funziona, copia e incolla questo indirizzo nel browser:',
    'rights' => 'Tutti i diritti riservati.',

    'reset_password' => [
        'subject' => 'Reimposta la password',
        'intro' => 'Ricevi questa e-mail perché è stata chiesta la reimpostazione della password del tuo account.',
        'action' => 'Reimposta password',
        'expires' => 'Il link scade tra :count minuti.',
        'ignore' => 'Se non hai chiesto una nuova password puoi ignorare questa e-mail: non cambia nulla.',
    ],

    'verify_email' => [
        'subject' => "Verifica l'indirizzo e-mail",
        'intro' => 'Clicca il pulsante qui sotto per verificare il tuo indirizzo e-mail.',
        'action' => 'Verifica indirizzo e-mail',
        'ignore' => 'Se non hai creato un account puoi ignorare questa e-mail.',
    ],

];
