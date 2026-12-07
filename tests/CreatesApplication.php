<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;

trait CreatesApplication
{
    /**
     * Creates the application.
     *
     * @return \Illuminate\Foundation\Application
     */
    public function createApplication()
    {
        $app = require __DIR__.'/../bootstrap/app.php';

        // A developer's installed station may advertise a different TLS hostname.
        $app->instance(\App\Support\ManagementOrigin::class, new \App\Support\ManagementOrigin('/dev/null'));
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }
}
