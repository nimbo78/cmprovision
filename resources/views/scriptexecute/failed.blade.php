{{ '#!/bin/sh' }}
{{ $server === \App\Support\ModuleTransport::ENROLLED ? '# cmprovision-transport spki-v1' : '' }}
@php($endpoint = \App\Support\ModuleTransport::endpoint($server))
@php($requestCommand = \App\Support\ModuleTransport::command($endpoint))
# The provisioning server cannot provision this module (the reason is in its log and on the console):
# show the failed state on the LEDs and wait for the operator.
echo {!! escapeshellarg($message) !!}
@include('scriptexecute.diagnostics')
@include('scriptexecute.leds')
led_init
finish fail
