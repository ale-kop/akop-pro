<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The deploy's SSH session is root, and the app's user can write the folder it
 * deploys. Anything root runs, installs or writes there turns a break-in to the
 * app into root on the machine (README, "Root stays out of the app's folder").
 * Nothing about such a deploy looks wrong, which is why it is refused here.
 */
class DeployScriptTest extends TestCase
{
    /** The only things that may start a command inside the app's folder. */
    private const AS_THE_APP = '/^(if ! )?\{\{ \$(asApp|artisan|handOver) \}\}/';

    public function test_every_command_inside_the_apps_folder_runs_as_the_app(): void
    {
        $checked = 0;

        foreach ($this->tasks() as $name => $lines) {
            if (! in_array('cd {{ $appDir }}', $lines, true)) {
                continue;
            }

            foreach ($lines as $line) {
                if ($line === 'cd {{ $appDir }}' || preg_match('/^(echo "[^"`]*"|fi|@\w+.*)$/', $line)) {
                    continue;
                }

                foreach (preg_split('/\s*(?:&&|\|\||;(?! then$)|\|)\s*/', $line) as $command) {
                    $this->assertMatchesRegularExpression(self::AS_THE_APP, $command, "Task '{$name}' runs this as root inside the app's folder.");
                    $checked++;
                }
            }
        }

        $this->assertGreaterThan(20, $checked, 'Too few commands found: this test is reading the wrong thing.');
    }

    public function test_a_task_that_installs_as_root_takes_nothing_from_the_apps_folder(): void
    {
        $tasks = $this->tasks();

        foreach ($tasks as $name => $lines) {
            if (in_array('cd {{ $appDir }}', $lines, true)) {
                continue;
            }

            // Writing the path into the supervisor file is not reading from it.
            $script = str_replace('s#__APP_DIR__#{{ $appDir }}#g', '', implode("\n", $lines));

            $this->assertStringNotContainsString('$appDir', $script, "Task '{$name}' reads the app's folder as root.");
        }

        $this->assertContains('{{ $checkout }}', $tasks['direct']);
        $this->assertContains('{{ $checkout }}', $tasks['supervisor']);
    }

    public function test_the_shorthands_mean_what_the_tasks_rely_on(): void
    {
        $script = $this->script();

        $this->assertStringContainsString('$asApp = "sudo -H -u {$appUser}";', $script);
        $this->assertStringContainsString('$artisan = "sudo -u {$appUser} php artisan";', $script);
        $this->assertStringContainsString('$handOver = "chown -R --from=root:root {$appUser}:{$appUser} .";', $script);

        preg_match('/\$checkout = .*?;\n/s', $script, $checkout);
        $this->assertStringContainsString('mktemp -d', $checkout[0]);
        $this->assertStringNotContainsString('$appDir', $checkout[0]);
    }

    #[DataProvider('supervisorFiles')]
    public function test_supervisor_runs_no_program_as_root_and_logs_outside_the_app(string $file): void
    {
        $programs = preg_split('/^(?=\[)/m', file_get_contents(base_path("deploy/supervisor/{$file}")));
        $programs = array_filter($programs, fn (string $section) => str_starts_with($section, '[program:'));

        $this->assertNotEmpty($programs);

        foreach ($programs as $program) {
            $this->assertMatchesRegularExpression('/^user=__(APP|DIRECT)_USER__$/m', $program);
            $this->assertMatchesRegularExpression('#^stdout_logfile=/var/log/[\w-]+\.log$#m', $program);
            $this->assertStringContainsString("\nredirect_stderr=true\n", $program);
        }
    }

    public static function supervisorFiles(): array
    {
        return [['akop-pro-queue.conf'], ['akop-pro-direct.conf']];
    }

    private function script(): string
    {
        return file_get_contents(base_path('Envoy.blade.php'));
    }

    /** @return array<string, list<string>> each task's lines, without comments */
    private function tasks(): array
    {
        $script = preg_replace('/\{\{--.*?--\}\}/s', '', $this->script());

        preg_match_all("/^@task\('([^']+)'.*?\)\n(.*?)^@endtask/ms", $script, $tasks, PREG_SET_ORDER);

        return collect($tasks)->mapWithKeys(fn (array $task) => [
            $task[1] => array_values(array_filter(array_map('trim', explode("\n", $task[2])))),
        ])->all();
    }
}
