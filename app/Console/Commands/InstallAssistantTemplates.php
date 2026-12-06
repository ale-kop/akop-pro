<?php

namespace App\Console\Commands;

use App\Actions\WhatsApp\CreateMessageTemplate;
use App\Actions\WhatsApp\ListMessageTemplates;
use App\Actions\WhatsApp\UpdateMessageTemplate;
use App\Enums\AssistantNotice;
use App\Exceptions\WhatsAppApiException;
use App\Support\Notices\NoticeTemplate;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Submits the notice templates to Meta for approval, on AKOP Pro's own WABA.
 *
 * A one-off per environment, not a schedule: approval takes hours to days and
 * an approved template is permanent. It exists as a command rather than a
 * click-through because the WABA matters and is easy to get wrong — the demo
 * screen creates templates on `services.whatsapp.waba_id`, and a template is
 * only usable by numbers in the WABA that owns it, so one created on the test
 * account can never be sent from the assistant number. Nothing errors; the send
 * just fails later with a "template not found" nobody connects back to here.
 */
class InstallAssistantTemplates extends Command
{
    protected $signature = 'assistant:install-templates
                            {--status : Only report what Meta currently has, creating nothing}
                            {--update : Submit an edit for every template whose body has drifted}';

    protected $description = "Submits AKOP Pro's WhatsApp notice templates for approval";

    private bool $failed = false;

    public function handle(CreateMessageTemplate $create, ListMessageTemplates $list, UpdateMessageTemplate $update): int
    {
        // Reset rather than trusted from the property's default: the container
        // hands back the same command instance when it is invoked twice in one
        // process — `schedule:run`, or a test that runs it before and after a
        // change — and a flag left standing would report a healthy run as a
        // failure.
        $this->failed = false;

        $wabaId = config('services.whatsapp.assistant.waba_id');
        $token = config('services.whatsapp.assistant.token');

        if (blank($wabaId) || blank($token)) {
            $this->error('services.whatsapp.assistant is not configured (waba_id/token).');

            return self::FAILURE;
        }

        $existing = $list->handle($wabaId, $token)->keyBy('name');

        $this->line("WABA: {$wabaId}");

        foreach (AssistantNotice::cases() as $notice) {
            foreach ($notice->templates() as $template) {
                $this->reportOrCreate($create, $update, $template, $existing, $wabaId, $token);
            }
        }

        // A template still in review is not a failure to fix, so this does not
        // fail the command — only a rejection or a refused creation does.
        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Whether what Meta is actually sending still matches what the code says.
     *
     * This command only ever *creates*: a template that exists is reported and
     * left alone, because Meta does not accept a second one under the same
     * name. The consequence went unnoticed until the digest arrived as one
     * run-on paragraph — `AssistantNotice::body()` had been edited, everything
     * looked right in the repository, and the WABA was still sending the
     * wording approved weeks earlier.
     *
     * That is the worst shape a bug can take here: the source of truth reads
     * correctly, the command reports APPROVED, and the only place the
     * difference is visible is somebody's phone. So the two are compared, and a
     * mismatch fails the command the same way a rejection does.
     *
     * Reporting is the default and fixing is opt-in. An edit puts the template
     * back into review, and doing that to three approved templates because
     * somebody ran the status command is not a side effect anybody asked for —
     * `--update` is the moment they did.
     *
     * @param  array<string, mixed>  $current
     */
    private function reportDrift(
        UpdateMessageTemplate $update,
        NoticeTemplate $template,
        array $current,
        string $token,
    ): void {
        // Meta can move a template to another category with a day's notice, and
        // the price then differs from `usage.whatsapp_prices.utility` with
        // nothing else saying so.
        if (($current['category'] ?? 'UTILITY') !== 'UTILITY') {
            $this->error("  {$template->name}: category is {$current['category']}, priced as UTILITY");
            $this->failed = true;
        }

        $components = collect($current['components'] ?? []);
        $body = $components->firstWhere('type', 'BODY')['text'] ?? null;
        $button = $components->firstWhere('type', 'BUTTONS')['buttons'][0] ?? null;
        $expected = $template->button();

        $bodyDrifted = $body !== null && $this->normalize($body) !== $this->normalize($template->body);
        $buttonDrifted = $this->isSecureBase($template)
            && [$button['text'] ?? null, $button['url'] ?? null] !== [$expected['text'] ?? null, $expected['url'] ?? null];

        if (! $bodyDrifted && ! $buttonDrifted) {
            return;
        }

        if ($bodyDrifted) {
            $this->error("  {$template->name}: what Meta sends no longer matches AssistantNotice::body()");
            $this->line('    Meta:  '.$this->oneLine($body));
            $this->line('    Code:  '.$this->oneLine($template->body));
        }

        if ($buttonDrifted) {
            $this->error("  {$template->name}: what Meta sends no longer matches the button in AssistantNotice::templates()");
            $this->line('    Meta:  '.($button['url'] ?? 'no button'));
            $this->line('    Code:  '.($expected['url'] ?? 'no button'));
        }

        if (! $this->option('update') || blank($current['id'] ?? null)) {
            $this->failed = true;
            $this->warn('    Run with --update to submit the edit.');

            return;
        }

        try {
            $update->handle((string) $current['id'], [
                'body' => $template->body,
                'example' => implode('|', $template->examples),
                'button' => $template->button(),
            ], $token);

            // Not a failure: the old wording keeps going out until Meta
            // approves the new one, so nothing is broken in the meantime.
            $this->info('    edit submitted for approval');
        } catch (WhatsAppApiException $e) {
            $this->error("    edit refused: {$e->getMessage()}");
            $this->failed = true;
        }
    }

    /**
     * Compared with the line endings settled, because Meta returns what it
     * stored and PHP wrote what the source file held — a difference in CRLF is
     * not a difference in the message.
     */
    private function normalize(string $body): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $body));
    }

    private function oneLine(string $body): string
    {
        return str_replace("\n", '⏎', $this->normalize($body));
    }

    private function reportOrCreate(
        CreateMessageTemplate $create,
        UpdateMessageTemplate $update,
        NoticeTemplate $template,
        Collection $existing,
        string $wabaId,
        string $token,
    ): void {
        $name = $template->name;

        if ($current = $existing->get($name)) {
            $status = $current['status'] ?? 'DESCONHECIDO';

            // REJECTED is the one state worth shouting about: it looks like
            // "exists" from here but sends will fail forever until it is
            // resubmitted with different wording.
            $status === 'REJECTED'
                ? $this->error("  {$name}: REJECTED — resubmit with different wording")
                : $this->line("  {$name}: {$status}");

            $this->failed = $this->failed || $status === 'REJECTED';

            $this->reportDrift($update, $template, $current, $token);

            return;
        }

        if ($this->option('status')) {
            $this->warn("  {$name}: does not exist yet");

            return;
        }

        // Run from a laptop, this would ask Meta to approve a button pointing
        // at localhost, under a name that can never be used again.
        if (! $this->isSecureBase($template)) {
            $this->error("  {$name}: app.url is not https, so its button cannot be submitted");
            $this->failed = true;

            return;
        }

        try {
            $create->handle([
                'name' => $name,
                'language' => 'pt_BR',
                // UTILITY and never MARKETING: these follow up on something the
                // salesperson already set in motion. Miscategorising as
                // marketing costs more per message and lets a user opt out of
                // the category wholesale at the WhatsApp level.
                'category' => 'UTILITY',
                'body' => $template->body,
                'example' => implode('|', $template->examples),
                'button' => $template->button(),
            ], $wabaId, $token);

            $this->info("  {$name}: submitted for approval");
        } catch (WhatsAppApiException $e) {
            $this->error("  {$name}: {$e->getMessage()}");
            $this->failed = true;
        }
    }

    private function isSecureBase(NoticeTemplate $template): bool
    {
        return $template->buttonUrl === null || str_starts_with($template->buttonUrl, 'https://');
    }
}
