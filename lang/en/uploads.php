<?php

return [

    'quota_exceeded' => 'Storage quota exceeded. Free up space and try again.',
    'allocation_full' => "Tidebox's space on this server is full. Free up space or ask an administrator, then try again.",
    'incomplete' => 'The upload is incomplete: :received of :expected bytes arrived. Nothing was saved.',
    'too_large' => 'The file is larger than the largest file this server accepts.',
    'disk_full' => 'The server does not have enough free disk space for this file.',
    'conflict' => 'A file or folder with this name already exists here.',
    'type_conflict' => 'A folder with this name already exists here, so the file cannot replace it.',
    'path_conflict' => 'A file is in the way of the folder path of this upload.',
    'parent_missing' => 'The destination folder no longer exists or is in the trash. Restore it and try again.',
    'offset_mismatch' => 'The server has a different part of this upload (:offset bytes). Continue from there.',
    'beyond_size' => 'The chunk goes past the size that was announced for this file.',
    'chunk_too_large' => 'The chunk is too large (at most :max_chunk bytes).',
    'length_required' => 'The chunk has no Content-Length.',
    'offset_required' => 'The chunk has no valid Upload-Offset header.',
    'unsupported_media_type' => 'Chunks must be sent as application/octet-stream.',
    'locked' => 'This upload is being written by another request. Wait a moment and try again.',
    'upload_lost' => 'The bytes of this upload are gone. Start the upload again.',
    'not_found' => 'This upload does not exist or has expired.',
    'too_many_uploads' => 'Too many uploads are open at once (at most :max). Wait for some to finish and try again.',
    'shared_reserve_full' => "The people this space was shared with have reserved too much of the owner's storage with uploads still open. Wait for some to finish and try again.",
    'daily_limit' => 'This upload link has received all it accepts in one day. Try again tomorrow.',
    'checksum_mismatch' => 'The received bytes do not have the announced SHA-256. The upload was discarded; start it again.',
    'precondition_failed' => 'The file was changed or removed on the server since you last saw it. Nothing was overwritten.',
    'not_fully_received' => 'Bytes of this upload are still missing. Continue from offset :offset.',

];
