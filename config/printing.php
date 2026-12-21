<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Tiempo de espera de conexión a impresoras de red
    |--------------------------------------------------------------------------
    |
    | Segundos máximos para abrir el socket TCP de una impresora (puerto 9100
    | por defecto). Sin este límite, fsockopen usa default_socket_timeout
    | (60 s) y una impresora apagada o con IP incorrecta deja al worker de la
    | cola bloqueado en cada comanda/ticket.
    |
    */

    'network_timeout' => max(1, (int) env('PRINT_NETWORK_TIMEOUT', 5)),

];
