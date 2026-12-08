<?php

declare(strict_types=1);

namespace Gglerum\QualityTools\Ci;

/**
 * Converts the reports SonarQube cannot read itself into its generic issue format.
 * PHPStan, ESLint, coverage, test and SARIF reports are imported natively and are not handled here.
 */
final class ExternalIssues
{
    /** @var array<string, array<string, mixed>> */
    private array $rules = [];

    /** @var list<array<string, mixed>> */
    private array $issues = [];

    public function __construct(
        private readonly string $root,
        private readonly string $reports,
    ) {}

    /** @return array{rules: list<array<string, mixed>>, issues: list<array<string, mixed>>} */
    public function collect(): array
    {
        $this->rules = [];
        $this->issues = [];
        $this->pint();
        $this->rector();
        $this->deptrac();
        $this->cspell();
        $this->composerAudit();
        $this->npmAudit();

        return ['rules' => array_values($this->rules), 'issues' => $this->issues];
    }

    private function pint(): void
    {
        $file = $this->reports.'/pint.xml';
        $xml = is_file($file) ? @simplexml_load_string((string) file_get_contents($file)) : false;
        if ($xml === false) {
            return;
        }
        foreach ($xml->file as $entry) {
            foreach ($entry->error as $error) {
                $this->add('pint', 'style', (string) $entry['name'], (string) $error['message'] ?: 'Code style differs from Pint', (int) $error['line']);
            }
        }
    }

    private function rector(): void
    {
        foreach ($this->json('rector.json')['file_diffs'] ?? [] as $diff) {
            $rectors = array_map(fn (string $class): string => basename(str_replace('\\', '/', $class)), $diff['applied_rectors'] ?? []);
            $this->add('rector', 'refactoring', $diff['file'] ?? '', 'Rector would change this file: '.implode(', ', $rectors));
        }
    }

    private function deptrac(): void
    {
        foreach ($this->json('deptrac.json')['files'] ?? [] as $path => $file) {
            foreach ($file['messages'] ?? [] as $message) {
                if (($message['type'] ?? '') === 'error') {
                    $this->add('deptrac', 'layer', (string) $path, $message['message'], (int) ($message['line'] ?? 0));
                }
            }
        }
    }

    private function cspell(): void
    {
        foreach ($this->json('cspell.json')['issues'] ?? [] as $issue) {
            $path = rawurldecode((string) preg_replace('#^file://#', '', $issue['uri'] ?? ''));
            $this->add('cspell', 'spelling', $path, 'Unknown word: '.($issue['text'] ?? '?'), (int) ($issue['row'] ?? 0));
        }
    }

    private function composerAudit(): void
    {
        foreach ($this->json('composer-audit.json')['advisories'] ?? [] as $package => $advisories) {
            foreach ($advisories as $advisory) {
                $this->add('composer-audit', 'vulnerability', 'composer.lock', "{$package}: ".($advisory['title'] ?? 'security advisory').' '.($advisory['link'] ?? ''));
            }
        }
    }

    private function npmAudit(): void
    {
        foreach ($this->json('npm-audit.json')['vulnerabilities'] ?? [] as $package => $vulnerability) {
            $this->add('npm-audit', 'vulnerability', 'package-lock.json', "{$package}: ".($vulnerability['severity'] ?? 'unknown').' severity vulnerability');
        }
    }

    /** @return array<string, mixed> */
    private function json(string $report): array
    {
        $file = $this->reports.'/'.$report;
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($data) ? $data : [];
    }

    private function add(string $engine, string $rule, string $path, string $message, int $line = 0): void
    {
        $path = str_starts_with($path, $this->root.'/') ? substr($path, strlen($this->root) + 1) : $path;
        if ($path === '' || ! is_file($this->root.'/'.$path)) {
            return;
        }

        $security = $rule === 'vulnerability';
        $this->rules["{$engine}:{$rule}"] ??= [
            'id' => "{$engine}:{$rule}",
            'name' => "{$engine} {$rule}",
            'description' => "Reported by {$engine}",
            'engineId' => $engine,
            'cleanCodeAttribute' => $security ? 'TRUSTWORTHY' : 'CONVENTIONAL',
            'impacts' => [['softwareQuality' => $security ? 'SECURITY' : 'MAINTAINABILITY', 'severity' => $security ? 'HIGH' : 'LOW']],
        ];

        $location = ['message' => trim($message), 'filePath' => $path];
        if ($line > 0) {
            $location['textRange'] = ['startLine' => $line];
        }
        $this->issues[] = ['ruleId' => "{$engine}:{$rule}", 'primaryLocation' => $location];
    }
}
