<?php

namespace App\Services\Configuration;

/** A manifest PUT might still replace the slot after a timeout. */
final class UncertainCommit extends \RuntimeException {}
