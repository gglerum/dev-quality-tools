<?php

declare(strict_types=1);

namespace Gglerum\QualityTools\Console;

use Gglerum\QualityTools\Ci\Sonar;
use Gglerum\QualityTools\Ci\TestDatabase;
use Gglerum\QualityTools\Ci\Workspace;
use Gglerum\QualityTools\Config\ConfigGenerator;
use Gglerum\QualityTools\Project;
use Gglerum\QualityTools\Tools\Runner;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** The container's entry point: copy the mounted project, set it up, run the tools and send the results to SonarQube. */
final class CiCommand extends Command
{
    public function __construct()
    {
        parent::__construct('ci');
        $this->setDescription('Analyse a directory without changing it and send the reports to SonarQube (used by the Docker image)');
        $this->addArgument('targets', InputArgument::IS_ARRAY, 'Categories and/or tool names; nothing runs everything');
        $this->addOption('source', null, InputOption::VALUE_REQUIRED, 'Directory to analyse (only read)', '/src');
        $this->addOption('workspace', null, InputOption::VALUE_REQUIRED, 'Where the working copy goes', '/workspace');
        $this->addOption('output', null, InputOption::VALUE_REQUIRED, 'Where the reports are copied to', '/reports');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // The tools run the project's own code (tests, artisan), which must not see the SonarQube token
        $token = (string) getenv('SONAR_TOKEN');
        putenv('SONAR_TOKEN');
        unset($_ENV['SONAR_TOKEN'], $_SERVER['SONAR_TOKEN']);

        $source = rtrim((string) $input->getOption('source'), '/');
        $path = rtrim((string) $input->getOption('workspace'), '/');
        if (! is_dir($source)) {
            $output->writeln("<error>{$source} is not a directory</error>");

            return Command::INVALID;
        }
        (new Workspace($source, $path))->copy();

        $project = Project::load($path);
        $runner = new Runner($project, $output);
        $setUp = $this->installDependencies($project, $runner, $output);
        $generated = $this->writeConfigs($project, $output);
        if ($project->isLaravel() && getenv('QUALITY_TOOLS_TEST_DB') !== 'project') {
            (new TestDatabase($project))->useSqlite();
        }
        // After the environment is complete: a build may call artisan (Wayfinder) or read VITE_ variables
        $setUp = $this->buildAssets($project, $runner, $output) && $setUp;

        chdir($path);
        $analyse = new AnalyseCommand;
        $analyse->setApplication($this->getApplication());
        $status = $analyse->run(new ArrayInput(['targets' => $input->getArgument('targets')]), $output);
        if ($status === Command::INVALID) {
            return $status;
        }

        $sonar = $this->sendToSonar($project, $runner, $output, $token, $generated);

        if (! $setUp) {
            $output->writeln('<error>Installing the dependencies or building the assets failed (see the top of the output); results are incomplete.</error>');
        }

        // The scratch database of the migrations and DAST runs is not a report
        @unlink($project->reportsDir().'/tools.sqlite');

        $target = rtrim((string) $input->getOption('output'), '/');
        if (is_dir($target) && is_dir($project->reportsDir())) {
            $runner->run(['cp', '-R', $project->reportsDir().'/.', $target]);
        }

        return $setUp && $status === Command::SUCCESS && $sonar ? Command::SUCCESS : Command::FAILURE;
    }

    private function installDependencies(Project $project, Runner $runner, OutputInterface $output): bool
    {
        $ok = true;
        if ($project->has('composer.json')) {
            $output->writeln('<info>=== composer install</info>');
            $ok = $runner->run(['composer', 'install', '--no-interaction', '--no-progress', '--no-scripts', '--no-plugins']) === 0;
        }
        if ($project->has('package.json')) {
            $install = $project->has('package-lock.json') ? 'ci' : 'install';
            $output->writeln("<info>=== npm {$install}</info>");
            $ok = $runner->run(['npm', $install, '--ignore-scripts', '--no-fund', '--no-audit']) === 0 && $ok;
        }
        if ($project->isLaravel() && $project->has('artisan') && $project->has('.env.example') && ! $project->has('.env')) {
            copy($project->path('.env.example'), $project->path('.env'));
            $runner->run(['php', 'artisan', 'key:generate', '--force']);
        }

        return $ok;
    }

    private function buildAssets(Project $project, Runner $runner, OutputInterface $output): bool
    {
        if (! $project->has('package.json')) {
            return true;
        }
        $output->writeln('<info>=== npm run build</info>');

        return $runner->run(['npm', 'run', 'build', '--if-present']) === 0;
    }

    /**
     * Configs the project does not have are generated in the workspace; its own ones win.
     *
     * @return list<string> the generated files
     */
    private function writeConfigs(Project $project, OutputInterface $output): array
    {
        $generated = [];
        foreach ((new ConfigGenerator($project))->files() as $file => $contents) {
            if (! $project->has($file)) {
                file_put_contents($project->path($file), $contents);
                $output->writeln("generated {$file}", OutputInterface::VERBOSITY_VERBOSE);
                $generated[] = $file;
            }
        }

        return $generated;
    }

    /** @param list<string> $generated */
    private function sendToSonar(Project $project, Runner $runner, OutputInterface $output, string $token, array $generated): bool
    {
        $host = (string) getenv('SONAR_HOST_URL');
        if ($host === '' || $token === '') {
            $output->writeln('<comment>SonarQube: not sent (set SONAR_TOKEN to send the reports)</comment>');

            return true;
        }
        $key = (string) preg_replace('/[^A-Za-z0-9_.:-]+/', '-', (string) getenv('SONAR_PROJECT_KEY') ?: 'project');

        $output->writeln("<info>=== sonarqube ({$key})</info>");

        return $runner->run((new Sonar($project))->command($key, $generated), ['SONAR_TOKEN' => $token, 'SONAR_HOST_URL' => $host]) === 0;
    }
}
