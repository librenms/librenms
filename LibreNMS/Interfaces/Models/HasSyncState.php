<?php

namespace LibreNMS\Interfaces\Models;

use Illuminate\Database\Eloquent\Model;

interface HasSyncState
{
    /**
     * Take state that is not stored in a column from the model discovery returned.
     * Called on an existing model before syncing saves it.
     */
    public function setSyncState(Model $discovered): void;
}
