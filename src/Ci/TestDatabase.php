<?php

declare(strict_types=1);

namespace Gglerum\QualityTools\Ci;

use Gglerum\QualityTools\Project;

/**
 * Points a Laravel project at in-memory SQLite, as the scanner has no database server. Only for the workspace copy.
 */
final class TestDatabase
{
    private const VARIABLES = ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'DB_URL' => ''];

    public function __construct(private readonly Project $project) {}

    public function useSqlite(): void
    {
        // `artisan test` unsets every variable named in the env file, which would undo the ones set below
        foreach (['.env', '.env.testing'] as $file) {
            if ($this->project->has($file)) {
                $names = implode('|', array_keys(self::VARIABLES));
                $contents = (string) file_get_contents($this->project->path($file));
                file_put_contents($this->project->path($file), preg_replace("/^\s*(export\s+)?({$names})\s*=.*\R?/m", '', $contents));
            }
        }

        // Real variables also win over phpunit.xml entries without force="true"
        foreach (self::VARIABLES as $name => $value) {
            putenv("{$name}={$value}");
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
    }
}
