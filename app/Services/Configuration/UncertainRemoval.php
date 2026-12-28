<?php

namespace App\Services\Configuration;

/** The server might finish the DELETE after the client disconnects. */
final class UncertainRemoval extends \RuntimeException {}
