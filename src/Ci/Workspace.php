<?php

declare(strict_types=1);

namespace Gglerum\QualityTools\Ci;

use Symfony\Component\Process\Process;

/**
 * A private copy of the project to analyse, so the mounted directory is only ever read. Like a CI checkout it holds
 * no ignored files: dependencies are installed fresh and local secrets such as .env stay out.
 */
final class Workspace
{
    private const NEVER_COPIED = ['vendor', 'node_modules', 'reports', '.env'];

    public function __construct(
        public readonly string $source,
        public readonly string $path,
    ) {}

    public function copy(): void
    {
        $this->run(['mkdir', '-p', $this->path]);

        $git = new Process(['git', '-C', $this->source, 'ls-files', '-z', '--cached', '--others', '--exclude-standard']);
        if (is_dir($this->source.'/.git') && $git->run() === 0) {
            // Skip files that are in the index but deleted on disk: tar would fail on them
            $files = array_filter(
                explode("\0", $git->getOutput()),
                fn (string $file): bool => $file !== '' && (file_exists($this->source.'/'.$file) || is_link($this->source.'/'.$file)),
            );
            $this->pipe(['tar', '-C', $this->source, '--null', '-T', '-', '-cf', '-'], implode("\0", [...$files, '.git'])."\0");

            return;
        }

        $excludes = array_map(fn (string $name): string => '--exclude=./'.$name, self::NEVER_COPIED);
        $this->pipe(['tar', '-C', $this->source, ...$excludes, '-cf', '-', '.'], null);
    }

    /**
     * @param  list<string>  $create
     */
    private function pipe(array $create, ?string $input): void
    {
        $command = implode(' ', array_map('escapeshellarg', $create)).' | tar -C '.escapeshellarg($this->path).' -xf -';
        $this->run(['bash', '-o', 'pipefail', '-c', $command], $input);
    }

    /** @param list<string> $command */
    private function run(array $command, ?string $input = null): void
    {
        (new Process($command, null, null, $input, null))->mustRun();
    }
}
