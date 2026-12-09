<?php

namespace App\Observers;

use App\Models\Service;

class ServiceObserver
{
    /**
     * Handle the service "created" event.
     *
     * @param  Service  $service
     */
    public function created(Service $service): void
    {
        //
    }

    /**
     * Handle the service "updated" event.
     *
     * @param  Service  $service
     */
    public function updated(Service $service): void
    {
        //
    }

    /**
     * Handle the service "deleted" event.
     *
     * @param  Service  $service
     */
    public function deleted(Service $service): void
    {
        //
    }

    /**
     * Handle the service "restored" event.
     *
     * @param  Service  $service
     */
    public function restored(Service $service): void
    {
        //
    }

    /**
     * Handle the service "force deleted" event.
     *
     * @param  Service  $service
     */
    public function forceDeleted(Service $service): void
    {
        //
    }
}
