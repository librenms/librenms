<?php

declare(strict_types=1);

use App\Models\Customoid;

$customoid_found = true;
if (isset($vars['id']) && ($vars['type'] ?? null) === 'customoid_generic') { // links by name keep ignoring the id
    $customoid = is_numeric($vars['id']) ? Customoid::find($vars['id']) : null;
    $customoid_found = $customoid instanceof Customoid && $customoid->device_id == $device['device_id'];
}

if (! $customoid_found) {
    $auth = false;
} elseif ($auth || device_permitted($device['device_id'])) {
    $title = ' :: Custom OID ';
    $auth = true;
}
