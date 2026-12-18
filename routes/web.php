<?php

/*
|--------------------------------------------------------------------------
| Web routes
|--------------------------------------------------------------------------
|
| Each area of the application keeps its routes in its own file under
| routes/web/, loaded here in alphabetical order. To add routes, add a file;
| do not grow this one. Every route gets a name, and every {file}, {folder}
| and {share} parameter is constrained with whereUuid() so a malformed id is
| a 404 before it reaches the database.
|
*/

foreach (glob(__DIR__.'/web/*.php') ?: [] as $routeFile) {
    require $routeFile;
}

require __DIR__.'/settings.php';
