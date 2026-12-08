<?php

declare(strict_types=1);

namespace Gglerum\QualityTools\Tests;

use Gglerum\QualityTools\Ci\ExternalIssues;
use Gglerum\QualityTools\Ci\Sonar;
use Gglerum\QualityTools\Ci\TestDatabase;
use Gglerum\QualityTools\Ci\Workspace;
use Gglerum\QualityTools\Project;

final class CiTest extends TestCase
{
    public function test_the_workspace_leaves_out_ignored_files(): void
    {
        $source = $this->project(['.gitignore' => "/secret.txt\n", 'secret.txt' => 'x', 'src/A.php' => '<?php', 'gone.php' => '<?php']);
        exec('cd '.escapeshellarg($source).' && git init -q && git add -A && rm gone.php');
        $target = $this->project([]).'/copy';

        (new Workspace($source, $target))->copy();

        $this->assertFileExists($target.'/src/A.php');
        $this->assertDirectoryExists($target.'/.git');
        $this->assertFileDoesNotExist($target.'/secret.txt');
        $this->assertFileDoesNotExist($target.'/gone.php');
    }

    public function test_the_workspace_of_a_plain_directory_leaves_out_dependencies_and_env(): void
    {
        $source = $this->project(['.env' => 'x', 'vendor/autoload.php' => '<?php', 'src/A.php' => '<?php']);
        $target = $this->project([]).'/copy';

        (new Workspace($source, $target))->copy();

        $this->assertFileExists($target.'/src/A.php');
        $this->assertFileDoesNotExist($target.'/.env');
        $this->assertDirectoryDoesNotExist($target.'/vendor');
    }

    public function test_sqlite_replaces_the_database_settings(): void
    {
        $root = $this->project(['.env' => "APP_KEY=x\nDB_CONNECTION=mysql\nDB_DATABASE=app\nDB_HOST=db\n"]);

        try {
            (new TestDatabase(Project::load($root)))->useSqlite();

            $this->assertSame("APP_KEY=x\nDB_HOST=db\n", file_get_contents($root.'/.env'));
            $this->assertSame('sqlite', getenv('DB_CONNECTION'));
            $this->assertSame(':memory:', getenv('DB_DATABASE'));
        } finally {
            foreach (['DB_CONNECTION', 'DB_DATABASE', 'DB_URL'] as $name) {
                putenv($name);
                unset($_ENV[$name], $_SERVER[$name]);
            }
        }
    }

    public function test_reports_are_converted_to_external_issues(): void
    {
        $root = $this->project(['src/A.php' => '<?php']);
        mkdir($root.'/reports');
        file_put_contents($root.'/reports/pint.xml', '<checkstyle><file name="'.$root.'/src/A.php"><error line="1" message="braces"/></file></checkstyle>');
        file_put_contents($root.'/reports/rector.json', json_encode(['file_diffs' => [['file' => 'src/A.php', 'applied_rectors' => ['Rector\\Foo\\BarRector']]]]));
        file_put_contents($root.'/reports/cspell.json', json_encode(['issues' => [['uri' => 'file://'.$root.'/src/A.php', 'row' => 1, 'text' => 'teh']]]));
        // A finding on a file that is not there would make SonarQube reject it
        file_put_contents($root.'/reports/deptrac.json', json_encode(['files' => ['src/Missing.php' => ['messages' => [['type' => 'error', 'message' => 'x']]]]]));

        $result = (new ExternalIssues($root, $root.'/reports'))->collect();

        $this->assertSame(['pint:style', 'rector:refactoring', 'cspell:spelling'], array_column($result['issues'], 'ruleId'));
        $this->assertSame('src/A.php', $result['issues'][0]['primaryLocation']['filePath']);
        $this->assertCount(3, $result['rules']);
    }

    public function test_the_scanner_only_imports_reports_that_exist(): void
    {
        $root = $this->project(['composer.json' => '{}', 'src/A.php' => '<?php', 'tests/' => '']);
        mkdir($root.'/reports');
        file_put_contents($root.'/reports/phpstan.json', '{}');
        file_put_contents($root.'/reports/psalm.sarif', '{}');
        file_put_contents($root.'/reports/semgrep.sarif', '');

        $command = (new Sonar(Project::load($root)))->command('demo');

        $this->assertContains('-Dsonar.projectKey=demo', $command);
        $this->assertContains('-Dsonar.tests=tests', $command);
        $this->assertContains('-Dsonar.php.phpstan.reportPaths=reports/phpstan.json', $command);
        $this->assertContains('-Dsonar.sarifReportPaths=reports/psalm.sarif', $command);
        $this->assertStringNotContainsString('coverage', implode(' ', $command));
    }
}
