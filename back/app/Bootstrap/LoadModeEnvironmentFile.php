<?php

namespace App\Bootstrap;

use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;

/**
 * Loads the env file of the mode, and only that file.
 *
 * The framework switches the file of the environment on its own: it looks for
 * `<file of the mode>.<APP_ENV of the process>` and reads that file when it
 * exists. Under this model the local variants are reported and never read, so
 * the switch is disabled here: the project chooses the file of the mode before
 * Laravel loads any file (see `bootstrap/env-mode.php`), and the file that is
 * loaded is the one of the mode.
 */
class LoadModeEnvironmentFile extends LoadEnvironmentVariables
{
    /**
     * The switch of the framework is disabled: the file of the mode is the
     * file that the project chose.
     */
    protected function checkForSpecificEnvironmentFile($app)
    {
        //
    }
}
