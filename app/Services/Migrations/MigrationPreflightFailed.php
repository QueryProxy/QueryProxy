<?php

namespace App\Services\Migrations;

use RuntimeException;

/**
 * A check that runs before the first statement of a step failed: the content
 * changed since it was published, the guard refuses it now, the engine is not
 * supported. Nothing was sent to the target, so the step is provably not applied.
 */
class MigrationPreflightFailed extends RuntimeException {}
