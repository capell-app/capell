<?php

declare(strict_types=1);

return [
    'user_key' => [
        'not_a_number' => 'Die Spalte id Ihrer Tabelle users enthält keine ganzen Zahlen. Capell speichert diese Zahl zu allem, was eine Person anlegt oder ändert. Deshalb lässt es sich nicht installieren, wo Benutzer UUID- oder ULID-Schlüssel haben.',
        'new_project' => 'In einem Projekt ohne Daten verwenden Sie $table->id() in der Migration der Tabelle users und führen php artisan migrate:fresh aus. Führen Sie danach php artisan capell:install noch einmal aus.',
    ],
];
