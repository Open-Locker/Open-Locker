<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;

$backend = dirname(__DIR__, 2).'/locker-backend';

require $backend.'/vendor/autoload.php';

/** @var Application $app */
$app = require $backend.'/bootstrap/app.php';

$app->make(Kernel::class)->bootstrap();

return $app;
