<?php

namespace Tests\Feature;

use App\Mail\ProtocolUpstreamChanged;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * `akop:protocol-upstream`: the files the direct connection's client was read from, watched
 * in the reference project, and reported only when one of them changed.
 */
class ProtocolUpstreamTest extends TestCase
{
    private Closure $github;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        config([
            'akop.ops_email' => 'ops@akop.pro',
            'akop.direct.upstream' => [
                'repo' => 'WhiskeySockets/Baileys',
                'branch' => 'master',
                'pinned' => '81345be',
                'paths' => ['src/Socket/messages-recv.ts', 'src/Signal/'],
            ],
        ]);
        $this->answer(files: [], releases: []);
        // One closure, reassigned per test: a second Http::fake() is never reached (AGENTS.md).
        Http::fake(fn (Request $request) => ($this->github)($request));
    }

    private function answer(array $files, array $releases, int $status = 200): void
    {
        $this->github = fn (Request $request) => str_contains($request->url(), '/compare/81345be...master')
            ? Http::response([
                'ahead_by' => 12,
                'html_url' => 'https://github.com/WhiskeySockets/Baileys/compare/81345be...master',
                'base_commit' => ['commit' => ['committer' => ['date' => '2026-10-01T00:00:00Z']]],
                'files' => array_map(fn ($file) => ['filename' => $file], $files),
            ], $status)
            : Http::response($releases);
    }

    public function test_a_watched_file_that_changed_is_mailed(): void
    {
        $this->answer(files: ['src/Signal/libsignal.ts', 'README.md', 'src/Socket/messages-recv.ts'], releases: []);

        $this->artisan('akop:protocol-upstream', ['--mail' => true])->assertSuccessful();

        Mail::assertQueued(ProtocolUpstreamChanged::class, fn ($mail) => $mail->hasTo('ops@akop.pro')
            && $mail->files === ['src/Signal/libsignal.ts', 'src/Socket/messages-recv.ts']
            && $mail->commits === 12);
    }

    public function test_a_release_after_the_pin_is_mailed_and_an_older_one_is_not(): void
    {
        $this->answer(files: [], releases: [
            ['tag_name' => 'v7.0.0', 'html_url' => 'https://github.com/x/1', 'published_at' => '2026-10-20T10:00:00Z'],
            ['tag_name' => 'v7.0.0-rc14', 'html_url' => 'https://github.com/x/2', 'published_at' => '2026-09-01T10:00:00Z'],
        ]);

        $this->artisan('akop:protocol-upstream', ['--mail' => true])->assertSuccessful();

        Mail::assertQueued(ProtocolUpstreamChanged::class, fn ($mail) => array_column($mail->releases, 'tag') === ['v7.0.0']);
    }

    public function test_a_quiet_week_sends_nothing(): void
    {
        $this->answer(files: ['README.md', 'src/Types/Message.ts'], releases: []);

        $this->artisan('akop:protocol-upstream', ['--mail' => true])->assertSuccessful();

        Mail::assertNothingQueued();
    }

    public function test_github_failing_is_a_failed_run_not_a_quiet_week(): void
    {
        $this->answer(files: [], releases: [], status: 502);

        $this->artisan('akop:protocol-upstream', ['--mail' => true])->assertFailed();

        Mail::assertNothingQueued();
    }

    public function test_the_mail_renders(): void
    {
        $html = (new ProtocolUpstreamChanged('WhiskeySockets/Baileys', '81345be', 3, 'https://x', ['src/Signal/a.ts'], []))->render();

        $this->assertStringContainsString('src/Signal/a.ts', $html);
        $this->assertStringContainsString('akop.direct.upstream.pinned', $html);
    }
}
