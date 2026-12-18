<?php

return [

    'disabled_sign_in' => 'Questo account è disattivato. Chiedi all\'amministratore di questo server.',

    'device_disabled' => 'Questo account è disattivato per ora. Chiedi all\'amministratore del server: questo dispositivo torna a funzionare quando l\'account viene riattivato.',

    'password_link' => [
        'done' => 'La nuova password è impostata. Accedi con quella.',
    ],

    'errors' => [
        'last_admin' => 'Il server ha bisogno di almeno un amministratore attivo: prima rendi amministratore un altro account.',
        'self' => 'Non puoi farlo sul tuo account.',
        'not_disabled' => 'Si può eliminare solo un account disattivato: prima disattivalo.',
        'being_deleted' => 'Questo account è in fase di eliminazione.',
        'disabled' => 'Questo account è disattivato: prima riattivalo.',
        'invite_used' => 'Questo invito è già stato usato.',
    ],

    'validation' => [
        'quota' => 'Inserisci una dimensione in GB maggiore di 0 e fino a :max, oppure scegli nessun limite.',
        'email_taken' => 'Esiste già un account con questo indirizzo e-mail.',
        'confirm_email' => 'Per confermare, scrivi esattamente l\'indirizzo e-mail dell\'account.',
    ],

    'toast' => [
        'made_admin' => ':name ora è amministratore.',
        'made_member' => ':name ora è un utente.',
        'quota_saved' => 'Limite di spazio di :name salvato.',
        'disabled' => ':name è disattivato ed è stato disconnesso ovunque.',
        'enabled' => ':name può accedere di nuovo.',
        'deleting' => 'Eliminazione di :name in corso. Può richiedere un po\' di tempo.',
        'invite_revoked' => 'Invito revocato: il link non funziona più.',
    ],

];
