<?php

return [
    'gmail' => [
        'user' => 'tu-correo@gmail.com',
        'app_password' => 'PEGA_AQUI_LA_NUEVA_CONTRASENA_DE_APLICACION',
        'from_name' => 'CinePleX',
    ],
    'google_oauth' => [
        'client_id' => 'TU_CLIENT_ID.apps.googleusercontent.com',
        'client_secret' => 'TU_CLIENT_SECRET',
        'redirect_uri' => 'http://localhost/cineplex/views/google_callback.php',
    ],
    'paypal' => [
        'client_id' => 'PEGA_AQUI_EL_CLIENT_ID_DE_SANDBOX',
        'client_secret' => 'PEGA_AQUI_EL_SECRET_DE_SANDBOX',
        'mode' => 'sandbox',
    ],
];
