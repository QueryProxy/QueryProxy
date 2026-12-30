<?php

namespace App\Services\Migrations;

/**
 * The server a step is about to run on is not one migrations support. Unlike
 * the other checks before the first statement this says nothing about the
 * migration or the state of the target, so it does not lock the target.
 */
class UnsupportedMigrationTarget extends MigrationPreflightFailed {}
