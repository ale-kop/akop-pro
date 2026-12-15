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

    /** A tree in which both watched paths name a file, unchanged. */
    private const WATCHED = ['src/Socket/messages-recv.ts' => 'r', 'src/Signal/keys.ts' => 'k'];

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
        $this->answer(before: self::WATCHED, after: self::WATCHED, releases: []);
        // One closure, reassigned per test: a second Http::fake() is never reached (AGENTS.md).
        Http::fake(fn (Request $request) => ($this->github)($request));
    }

    /**
     * @param  array<string, string>  $before  path => blob sha at the pin
     * @param  array<string, string>  $after  path => blob sha on the branch
     * @param  list<string>  $compareFiles  what the compare's own (capped) list says
     */
    private function answer(array $before, array $after, array $releases, int $status = 200, array $compareFiles = [], bool $truncated = false): void
    {
        $tree = fn (array $blobs) => Http::response([
            'truncated' => $truncated,
            'tree' => [
                ['path' => 'src', 'type' => 'tree', 'sha' => 'dir'],
                ...array_map(fn ($path, $sha) => ['path' => $path, 'type' => 'blob', 'sha' => $sha], array_keys($blobs), $blobs),
            ],
        ]);

        $this->github = fn (Request $request) => match (true) {
            str_contains($request->url(), '/compare/81345be...master') => Http::response([
                'ahead_by' => 12,
                'html_url' => 'https://github.com/WhiskeySockets/Baileys/compare/81345be...master',
                'base_commit' => ['commit' => ['committer' => ['date' => '2026-10-01T00:00:00Z']]],
                'files' => array_map(fn ($file) => ['filename' => $file], $compareFiles),
            ], $status),
            str_contains($request->url(), '/git/trees/81345be') => $tree($before),
            str_contains($request->url(), '/git/trees/master') => $tree($after),
            default => Http::response($releases),
        };
    }

    public function test_a_watched_file_that_changed_is_mailed(): void
    {
        $this->answer(
            before: ['src/Signal/libsignal.ts' => 'a', 'src/Signal/keys.ts' => 'b', 'README.md' => 'c', 'src/Socket/messages-recv.ts' => 'd'],
            after: ['src/Signal/libsignal.ts' => 'a2', 'src/Signal/keys.ts' => 'b', 'README.md' => 'c2', 'src/Socket/messages-recv.ts' => 'd2'],
            releases: [],
        );

        $this->artisan('akop:protocol-upstream', ['--mail' => true])->assertSuccessful();

        Mail::assertQueued(ProtocolUpstreamChanged::class, fn ($mail) => $mail->hasTo('ops@akop.pro')
            && $mail->files === ['src/Signal/libsignal.ts', 'src/Socket/messages-recv.ts']
            && $mail->commits === 12);
    }

    public function test_a_watched_file_that_moved_away_or_arrived_is_mailed(): void
    {
        $this->answer(
            before: ['src/Socket/messages-recv.ts' => 'd'],
            after: ['src/Signal/session.ts' => 'e'],
            releases: [],
        );

        $this->artisan('akop:protocol-upstream', ['--mail' => true])->assertSuccessful();

        Mail::assertQueued(ProtocolUpstreamChanged::class, fn ($mail) => $mail->files === ['src/Signal/session.ts', 'src/Socket/messages-recv.ts']);
    }

    public function test_the_files_come_from_the_trees_not_from_the_compares_capped_list(): void
    {
        // GitHub's compare names at most 300 files: across a large range the
        // watched ones can be missing from it while the trees say they changed.
        $this->answer(
            before: ['src/Socket/messages-recv.ts' => 'd'],
            after: ['src/Socket/messages-recv.ts' => 'd2'],
            releases: [],
            compareFiles: ['README.md'],
        );

        $this->artisan('akop:protocol-upstream', ['--mail' => true])->assertSuccessful();

        Mail::assertQueued(ProtocolUpstreamChanged::class, fn ($mail) => $mail->files === ['src/Socket/messages-recv.ts']);
    }

    public function test_a_watched_path_that_names_nothing_on_the_branch_is_mailed(): void
    {
        // The pin already sits past the move, so no file reads as changed.
        $this->answer(
            before: ['src/Signal/keys.ts' => 'a'],
            after: ['src/Signal/keys.ts' => 'a', 'packages/baileys/src/Socket/messages-recv.ts' => 'b'],
            releases: [],
        );

        $this->artisan('akop:protocol-upstream', ['--mail' => true])->assertSuccessful();

        Mail::assertQueued(ProtocolUpstreamChanged::class, fn ($mail) => $mail->files === []
            && $mail->stale === ['src/Socket/messages-recv.ts']);
    }

    public function test_a_truncated_tree_is_a_failed_run_not_a_quiet_week(): void
    {
        $this->answer(before: ['src/Signal/a.ts' => 'a'], after: ['src/Signal/a.ts' => 'a'], releases: [], truncated: true);

        $this->artisan('akop:protocol-upstream', ['--mail' => true])->assertFailed();

        Mail::assertNothingQueued();
    }

    public function test_a_release_after_the_pin_is_mailed_and_an_older_one_is_not(): void
    {
        $this->answer(before: self::WATCHED, after: self::WATCHED, releases: [
            ['tag_name' => 'v7.0.0', 'html_url' => 'https://github.com/x/1', 'published_at' => '2026-10-20T10:00:00Z'],
            ['tag_name' => 'v7.0.0-rc14', 'html_url' => 'https://github.com/x/2', 'published_at' => '2026-09-01T10:00:00Z'],
        ]);

        $this->artisan('akop:protocol-upstream', ['--mail' => true])->assertSuccessful();

        Mail::assertQueued(ProtocolUpstreamChanged::class, fn ($mail) => array_column($mail->releases, 'tag') === ['v7.0.0']);
    }

    public function test_a_quiet_week_sends_nothing(): void
    {
        $this->answer(
            before: ['README.md' => 'a', 'src/Types/Message.ts' => 'b', ...self::WATCHED],
            after: ['README.md' => 'a2', 'src/Types/Message.ts' => 'b2', ...self::WATCHED],
            releases: [],
        );

        $this->artisan('akop:protocol-upstream', ['--mail' => true])->assertSuccessful();

        Mail::assertNothingQueued();
    }

    public function test_github_failing_is_a_failed_run_not_a_quiet_week(): void
    {
        $this->answer(before: [], after: [], releases: [], status: 502);

        $this->artisan('akop:protocol-upstream', ['--mail' => true])->assertFailed();

        Mail::assertNothingQueued();
    }

    public function test_the_mail_renders(): void
    {
        $html = (new ProtocolUpstreamChanged('WhiskeySockets/Baileys', '81345be', 3, 'https://x', ['src/Signal/a.ts'], []))->render();

        $this->assertStringContainsString('src/Signal/a.ts', $html);
        $this->assertStringContainsString('akop.direct.upstream.pinned', $html);
        $this->assertStringNotContainsString('não existem mais', $html);

        $stale = (new ProtocolUpstreamChanged('WhiskeySockets/Baileys', '81345be', 3, 'https://x', [], [], ['src/Socket/gone.ts']))->render();
        $this->assertStringContainsString('src/Socket/gone.ts', $stale);
        $this->assertStringContainsString('akop.direct.upstream.paths', $stale);
    }
}
