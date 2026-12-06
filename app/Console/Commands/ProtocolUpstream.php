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

        $files = collect($compare->json('files', []))
            ->pluck('filename')
            ->filter(fn (string $file) => Str::startsWith($file, $upstream['paths']))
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

        if (! $this->option('mail') || ($files === [] && $releases === [])) {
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
        ));

        return self::SUCCESS;
    }
}
