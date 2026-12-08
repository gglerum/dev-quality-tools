<?php

declare(strict_types=1);

namespace Gglerum\QualityTools\Ci;

use Gglerum\QualityTools\Project;

/** The sonar-scanner command line that analyses the workspace and imports the tool reports. */
final class Sonar
{
    private const EXCLUSIONS = ['vendor', 'node_modules', 'storage', 'public/build'];

    public function __construct(private readonly Project $project) {}

    /**
     * @param  list<string>  $generated  files the run added to the workspace; they are not the project's code
     * @return list<string>
     */
    public function command(string $key, array $generated = []): array
    {
        $reports = $this->project->settings['reportsDir'];
        $tests = $this->project->settings['paths']['tests'];
        $excluded = [...self::EXCLUSIONS, $reports, ...($tests === null ? [] : [$tests])];

        $properties = [
            'sonar.projectKey' => $key,
            'sonar.projectName' => $key,
            'sonar.sources' => '.',
            'sonar.exclusions' => implode(',', [...array_map(fn (string $dir): string => $dir.'/**', $excluded), ...$generated]),
            'sonar.qualitygate.wait' => 'true',
        ];
        if ($tests !== null) {
            $properties['sonar.tests'] = $tests;
        }

        $external = (new ExternalIssues($this->project->root, $this->project->reportsDir()))->collect();
        if ($external['issues'] !== []) {
            file_put_contents($this->project->reportsDir().'/sonar-external.json', json_encode($external, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }

        $imports = [
            'sonar.php.phpstan.reportPaths' => ['phpstan.json'],
            'sonar.php.coverage.reportPaths' => ['coverage.xml'],
            'sonar.php.tests.reportPath' => ['junit.xml'],
            'sonar.eslint.reportPaths' => ['eslint.json'],
            'sonar.sarifReportPaths' => ['psalm.sarif', 'psalm-taint.sarif', 'semgrep.sarif', 'trivy.sarif', 'gitleaks.sarif'],
            'sonar.externalIssuesReportPaths' => ['sonar-external.json'],
        ];
        foreach ($imports as $property => $files) {
            // A tool that was skipped or crashed leaves no report, or an empty one that the scanner rejects
            $present = array_filter($files, fn (string $file): bool => is_file($path = $this->project->reportsDir().'/'.$file) && filesize($path) > 0);
            if ($present !== []) {
                $properties[$property] = implode(',', array_map(fn (string $file): string => $reports.'/'.$file, $present));
            }
        }

        $command = ['sonar-scanner'];
        foreach ($properties as $name => $value) {
            $command[] = "-D{$name}={$value}";
        }

        return $command;
    }
}
