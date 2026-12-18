<?php

return [

    /*
    | Delivery services (Onway.ge and any courier added later). Switched off for now: nothing is deleted, set
    | DELIVERY_SERVICES_ENABLED=true in .env to bring the settings page, the order form's courier choice and
    | sending orders to a courier back.
    */
    'delivery_services' => (bool) env('DELIVERY_SERVICES_ENABLED', false),

];
