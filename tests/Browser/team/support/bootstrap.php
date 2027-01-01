<?php

/**
 * Boots the app for the browser tests' support scripts, and refuses to go on unless it talks to the throwaway database.
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../../../vendor/autoload.php';
$app = require __DIR__.'/../../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (DB::connection()->getDatabaseName() !== 'businessos_e2e') {
    fwrite(STDERR, 'Refusing to run: the database is not businessos_e2e.'.PHP_EOL);
    exit(1);
}

if ((string) config('services.anthropic.api_key') !== '') {
    fwrite(STDERR, 'Refusing to run: an AI key is set, real calls could be made.'.PHP_EOL);
    exit(1);
}

return $app;
