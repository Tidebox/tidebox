<?php

return [

    'quota_exceeded' => 'Spazio di archiviazione esaurito. Libera spazio e riprova.',
    'allocation_full' => 'Lo spazio di Tidebox su questo server è pieno. Libera spazio o chiedi a un amministratore, poi riprova.',
    'incomplete' => 'Il caricamento è incompleto: sono arrivati :received byte su :expected. Non è stato salvato nulla.',
    'too_large' => 'Il file è più grande del massimo accettato da questo server.',
    'disk_full' => 'Il server non ha abbastanza spazio libero su disco per questo file.',
    'conflict' => 'Qui esiste già un file o una cartella con questo nome.',
    'type_conflict' => 'Qui esiste già una cartella con questo nome, quindi il file non può sostituirla.',
    'path_conflict' => 'Un file occupa il percorso delle cartelle di questo caricamento.',
    'parent_missing' => 'La cartella di destinazione non esiste più o è nel cestino. Ripristinala e riprova.',
    'offset_mismatch' => 'Il server ha una parte diversa di questo caricamento (:offset byte). Continua da lì.',
    'beyond_size' => 'Il blocco supera la dimensione dichiarata per questo file.',
    'chunk_too_large' => 'Il blocco è troppo grande (al massimo :max_chunk byte).',
    'length_required' => 'Il blocco non ha un Content-Length.',
    'offset_required' => 'Il blocco non ha un header Upload-Offset valido.',
    'unsupported_media_type' => 'I blocchi devono essere inviati come application/octet-stream.',
    'locked' => 'Questo caricamento è in scrittura da parte di un\'altra richiesta. Attendi un momento e riprova.',
    'upload_lost' => 'I dati di questo caricamento non ci sono più. Ricomincia il caricamento.',
    'not_found' => 'Questo caricamento non esiste o è scaduto.',
    'too_many_uploads' => 'Ci sono troppi caricamenti aperti contemporaneamente (al massimo :max). Attendi che alcuni finiscano e riprova.',
    'shared_reserve_full' => 'Le persone con cui è condiviso questo spazio hanno riservato troppo dello spazio del proprietario con caricamenti ancora aperti. Attendi che alcuni finiscano e riprova.',
    'daily_limit' => 'Questo link di caricamento ha già ricevuto tutto quello che accetta in un giorno. Riprova domani.',
    'checksum_mismatch' => 'I dati ricevuti non hanno lo SHA-256 annunciato. Il caricamento è stato scartato; ricomincialo.',
    'precondition_failed' => 'Il file è stato modificato o rimosso sul server dall\'ultima volta che l\'hai visto. Non è stato sovrascritto nulla.',
    'not_fully_received' => 'Mancano ancora dati di questo caricamento. Continua dall\'offset :offset.',

];
