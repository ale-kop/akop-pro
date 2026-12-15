<?php

namespace App\Console\Commands;

use App\Mail\ProtocolUpstreamChanged;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * What changed in the reference project since our client was read from it.
 *
 * the direct connection's client is our own, written by reading Baileys at one commit; the
 * reference's maintainers notice a WhatsApp protocol change before we do, and
 * the diff of the files we read says what in our client to re-check. Nothing
 * is updated automatically: somebody reads the change, adjusts our code,
 * re-runs the live checklist and moves `akop.direct.upstream.pinned`
 * (direct-connection/README.md, "Watching upstream, and the canary").
 *
 * Weekly and by exception, like `akop:phone-duplicates`: with `--mail` it
 * writes only when a watched file changed or a release came out, and keeps
 * writing every week until the pin moves — the report is a to-do list, not
 * news.
 *
 * Which files changed is read from the two git trees, blob by blob, never from
 * the compare's `files`: GitHub cuts that list at 300 files, so across a large
 * range it names a few watched files and silently leaves out the rest — and a
 * watched file that was moved or deleted is exactly what a list of changes
 * loses first. A tree GitHub truncates fails the run instead.
 */
class ProtocolUpstream extends Command
{
    protected $signature = 'akop:protocol-upstream {--mail : E-mail the ops inbox when something changed}';

    protected $description = 'Lists what changed in the direct-connection reference project since the pinned commit';

    public function handle(): int
    {
        $upstream = config('akop.direct.upstream');

        $compare = Http::github()->get("/repos/{$upstream['repo']}/compare/{$upstream['pinned']}...{$upstream['branch']}");
        if (! $compare->successful()) {
            $this->components->error("GitHub answered {$compare->status()} — nothing was checked.");

            return self::FAILURE;
        }

        $before = $this->blobs($upstream['repo'], $upstream['pinned'], $upstream['paths']);
        $after = $this->blobs($upstream['repo'], $upstream['branch'], $upstream['paths']);
        if ($before === null || $after === null) {
            $this->components->error('GitHub did not answer a whole tree — nothing was checked.');

            return self::FAILURE;
        }

        // Changed, added or gone: a watched file that moved away is one to re-read.
        $files = collect(array_keys($before + $after))
            ->filter(fn (string $file) => ($before[$file] ?? null) !== ($after[$file] ?? null))
            ->sort()
            ->values()
            ->all();

        // A watched path that names nothing on the branch watches nothing: after
        // a move, every later week would read as quiet.
        $stale = collect($upstream['paths'])
            ->reject(fn (string $path) => collect(array_keys($after))->contains(fn (string $file) => Str::startsWith($file, $path)))
            ->values()
            ->all();

        $since = $compare->json('base_commit.commit.committer.date');
        $releases = collect(Http::github()->get("/repos/{$upstream['repo']}/releases", ['per_page' => 10])->json() ?? [])
            ->filter(fn ($release) => is_array($release) && $since && ($release['published_at'] ?? '') > $since)
            ->map(fn ($release) => ['tag' => $release['tag_name'], 'url' => $release['html_url'], 'at' => substr($release['published_at'], 0, 10)])
            ->values()
            ->all();

        $this->line("  {$upstream['repo']}: ".(int) $compare->json('ahead_by').' commits since '.$upstream['pinned'].', '.count($files).' watched files changed, '.count($releases).' releases.');
        foreach ($files as $file) {
            $this->line("    {$file}");
        }
        foreach ($stale as $path) {
            $this->components->warn("Watched path no longer exists on {$upstream['branch']}: {$path}");
        }

        if (! $this->option('mail') || ($files === [] && $releases === [] && $stale === [])) {
            return self::SUCCESS;
        }

        $to = config('akop.ops_email');
        if (blank($to)) {
            // Found something with nowhere to say it: indistinguishable from a
            // quiet week unless the command fails.
            $this->components->error('Changes found and akop.ops_email is empty — nobody was told. Set AKOP_OPS_EMAIL.');

            return self::FAILURE;
        }

        Mail::to($to)->send(new ProtocolUpstreamChanged(
            repo: $upstream['repo'],
            pinned: $upstream['pinned'],
            commits: (int) $compare->json('ahead_by'),
            compareUrl: (string) $compare->json('html_url'),
            files: $files,
            releases: $releases,
            stale: $stale,
        ));

        return self::SUCCESS;
    }

    /**
     * Every file under the watched paths at a commit or branch, by blob sha.
     *
     * @param  list<string>  $paths
     * @return array<string, string>|null null when GitHub failed or truncated the tree
     */
    private function blobs(string $repo, string $ref, array $paths): ?array
    {
        $tree = Http::github()->get("/repos/{$repo}/git/trees/{$ref}", ['recursive' => 1]);
        if (! $tree->successful() || $tree->json('truncated') !== false) {
            return null;
        }

        return collect($tree->json('tree', []))
            ->filter(fn (array $entry) => ($entry['type'] ?? null) === 'blob' && Str::startsWith($entry['path'], $paths))
            ->mapWithKeys(fn (array $entry) => [$entry['path'] => $entry['sha']])
            ->all();
    }
}
