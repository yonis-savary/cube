<?php

use Cube\Core\Autoloader\Applications;
use Cube\Core\Autoloader\AutoloaderConfiguration;
use Cube\Data\Database\DatabaseConfiguration;
use Cube\Data\DateTimeConfiguration;
use Cube\Web\Helpers\StaticServer;
use Cube\Web\Router\RouterConfiguration;

use function Cube\env;

return [
    // The list of your applications to load
    new Applications('App'),

    // The timezone your application works in (php.ini's date.timezone when unset) ; dates are stored in UTC
    new DateTimeConfiguration(timezone: env('APP_TIMEZONE')),

    // Configure your sql connection here
    // new DatabaseConfiguration('sqlite', env('DB_FILE', 'database.sqlite')),

    // Class discovery is cached in production only : force it on or off here
    // new AutoloaderConfiguration(cached: true),

    // You can serve your frontend application with a static file server
    // new RouterConfiguration(
    //     apis: [
    //         new StaticServer('FrontEnd/Public')
    //     ]
    // )
];
