<?php

declare(strict_types=1);

if ($auth || device_permitted($device['device_id'])) {
    $title = ' :: Custom OID ';
    $auth = true;
}
