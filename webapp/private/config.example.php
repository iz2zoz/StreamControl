<?php
declare(strict_types=1);
// Copiare come config.php (NON caricare nel document root pubblico).
return [
    'db_host' => 'localhost',
    'db_port' => 3306,
    'db_name' => 'DATABASE_NAME',
    'db_user' => 'DATABASE_USER',
    'db_password' => 'DATABASE_PASSWORD',
    'app_key' => 'GENERATE_64_HEX_CHARS',
    'setup_key' => 'GENERATE_OTHER_64_HEX_CHARS',
    'setup_enabled' => true,
    // Percorso URL pubblico, senza slash finale. Solo HTTPS.
    'base_url' => 'https://streamcontrol.donluca.it',
    'timezone' => 'Europe/Rome',
];
