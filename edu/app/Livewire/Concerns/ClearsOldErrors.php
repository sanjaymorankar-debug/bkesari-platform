<?php

namespace App\Livewire\Concerns;

/**
 * Each action starts without the last one's errors.
 *
 * Livewire carries the error bag from request to request until something
 * validates. A page whose services do the checking would keep showing an
 * error the person has already put right.
 */
trait ClearsOldErrors
{
    public function bootedClearsOldErrors(): void
    {
        $this->resetErrorBag();
    }
}
