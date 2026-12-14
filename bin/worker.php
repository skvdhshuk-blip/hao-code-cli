<?php

declare(strict_types=1);

// Keep stdout available to SDK tools. Only descriptor 3 carries CLI events.
require is_file(__DIR__.'/../vendor/autoload.php')
    ? __DIR__.'/../vendor/autoload.php'
    : dirname(__DIR__, 3).'/autoload.php';

(new HaoCodeCli\Runtime\Worker())->start();
