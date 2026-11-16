<?php

/**
 * WGAD Flow: first install only (deploy.sh). The seeded accounts' passwords are public in the source code, so on the
 * server they are replaced with random ones that must be changed at the first sign-in. Prints "email password" lines.
 *
 *   php initial-accounts.php /var/www/wgad/backend
 */

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Str;

$backend = $argv[1] ?? '/var/www/wgad/backend';
require $backend.'/vendor/autoload.php';
$app = require $backend.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

foreach (['admin@wgad.gov.ph', 'scorer@wgad.gov.ph', 'sender@wgad.gov.ph'] as $email) {
    $user = User::where('email', $email)->first();
    if ($user === null) {
        continue;
    }

    // Upper- and lower-case letters, a number and a symbol: the production password rule.
    do {
        $password = Str::password(16);
    } while (! preg_match('/[a-z]/', $password) || ! preg_match('/[A-Z]/', $password)
        || ! preg_match('/\d/', $password) || ! preg_match('/[^A-Za-z0-9]/', $password));

    $user->forceFill(['password' => $password, 'must_change_password' => true])->save();
    echo "{$email}  {$password}\n";
}
