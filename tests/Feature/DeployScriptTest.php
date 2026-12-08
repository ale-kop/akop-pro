<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The deploy's SSH session is root, and the app's user can write the tree it
 * deploys. Git obeys what it finds in `.git` (hooks, `core.fsmonitor`), so git
 * run as root there turns a break-in to the app into root on the next deploy.
 * Nothing about such a deploy looks wrong, which is why it is refused here.
 */
class DeployScriptTest extends TestCase
{
    public function test_git_never_runs_as_root(): void
    {
        $script = file_get_contents(base_path('Envoy.blade.php'));

        // Only the tasks: the prose above them and between them names git too.
        preg_match_all('/^@task\(.*?^@endtask/ms', $script, $tasks);
        $commands = preg_replace('/\{\{--.*?--\}\}/s', '', implode("\n", $tasks[0]));

        $asTheApp = preg_match_all('/\{\{ \$asApp \}\} git\s/', $commands);

        $this->assertGreaterThan(0, $asTheApp, 'No git command found: this test is reading the wrong thing.');
        $this->assertSame($asTheApp, preg_match_all('/\bgit\s/', $commands), 'A git command in Envoy.blade.php runs as root.');
        $this->assertStringContainsString('$asApp = "sudo -H -u {$appUser}";', $script);
    }
}
