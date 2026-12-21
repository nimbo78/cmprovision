<?php

namespace App\Http\Livewire;

use App\Services\UtilityOs;
use Livewire\Attributes\Isolate;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Only a cache miss needs a second request. Keep hashing independent of service and log actions. */
#[Isolate]
class UtilityOsStatus extends Component
{
    #[Locked] public ?string $label = null;

    public function mount(UtilityOs $os): void
    {
        $manifest = $os->forDisplay(cachedOnly: true)->currentManifest();
        if ($manifest !== null) $this->label = UtilityOs::label($manifest);
    }

    public function verify(UtilityOs $os): void
    {
        $this->label = UtilityOs::label($os->forDisplay()->currentManifest());
    }

    public function render()
    {
        return view('livewire.utility-os-status');
    }
}
