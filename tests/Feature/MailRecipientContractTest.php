<?php

namespace Tests\Feature;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Mail to a person goes only to an address that person proved.
 *
 * With the handset as identity, an address is something anybody holding the
 * phone can type, and a recovery link — or any credential — mailed to one
 * nobody verified would hand the account to whoever typed it.
 * `User::mailableAddress()` answers "where may this go" with the verified
 * address or nothing, and every `Mail::to()` under `app/` has to ask it.
 *
 * A send that skips it makes no noise: the mail goes out, to somebody, and the
 * test suite — whose factory marks every address verified — stays green. An
 * absence is not reviewable and a list with reasons is, so a send that must
 * reach an unproven inbox by design is named below with why.
 */
class MailRecipientContractTest extends TestCase
{
    /**
     * File (relative to the project root) => the recipient expression as
     * written => why it does not go through `mailableAddress()`.
     */
    private const EXCUSED = [
        'app/Actions/Auth/VerifyEmailAddress.php' => [
            '$address' => 'the verification code — it has to reach the address being proved, which nobody has proved yet',
            '$previous' => 'the change notice — it goes to the verified address the account is leaving',
        ],
        'app/Actions/Organizations/UpdateMember.php' => [
            '$previous' => 'the change notice, for a verified address an administrator replaced',
        ],
        'app/Support/Pulse.php' => [
            '$to' => 'a staff address from config, not a user',
        ],
        'app/Console/Commands/AuditPhoneDuplicates.php' => [
            '$to' => 'a staff address from config, not a user',
        ],
        'app/Console/Commands/ProtocolUpstream.php' => [
            '$to' => 'a staff address from config, not a user',
        ],
        'app/Console/Commands/SweepConversationReads.php' => [
            '$to' => 'a staff address from config, not a user',
        ],
        'app/Console/Commands/SendWeeklyDigest.php' => [
            '$to' => 'a staff address from config, not a user',
        ],
        'app/Support/LinkedDevice/FleetState.php' => [
            '$to' => 'a staff address from config, not a user',
        ],
    ];

    public function test_every_mail_goes_to_a_verified_address_or_is_excused(): void
    {
        $offenders = [];

        foreach ($this->recipients() as [$file, $recipient]) {
            if (str_contains($recipient, 'mailableAddress()')) {
                continue;
            }

            if (isset(self::EXCUSED[$file][$recipient])) {
                continue;
            }

            $offenders[] = "{$file}: Mail::to({$recipient})";
        }

        sort($offenders);

        $this->assertSame([], $offenders, implode("\n", [
            'These sends do not go through User::mailableAddress(), so they reach an address',
            'nobody verified. Use `Mail::to($user->mailableAddress())` and skip the send when it',
            'is null — or, if the mail must reach an unproven inbox by design, name it in',
            'EXCUSED with why.',
        ]));
    }

    /**
     * The list decays the moment an entry stops existing — and an entry nobody
     * notices is stale is how the next real exception hides behind it.
     */
    public function test_the_excused_sends_still_exist(): void
    {
        $found = [];

        foreach ($this->recipients() as [$file, $recipient]) {
            $found[$file][$recipient] = true;
        }

        foreach (self::EXCUSED as $file => $recipients) {
            foreach ($recipients as $recipient => $reason) {
                $this->assertArrayHasKey(
                    $recipient,
                    $found[$file] ?? [],
                    "{$file} no longer sends Mail::to({$recipient}) — drop it from EXCUSED.",
                );

                $this->assertNotEmpty($reason, "{$file}: Mail::to({$recipient}) is excused with no reason given.");
            }
        }
    }

    /**
     * Every `Mail::to(...)` under `app/`, with its argument read up to the
     * parenthesis that closes it — an argument like `$admin->mailableAddress()`
     * has parentheses of its own, which a regular expression would stop at.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function recipients(): array
    {
        $found = [];

        foreach (Finder::create()->files()->in(base_path('app'))->name('*.php') as $file) {
            $source = $file->getContents();
            $relative = 'app/'.str_replace('\\', '/', $file->getRelativePathname());
            $offset = 0;

            while (($start = strpos($source, 'Mail::to(', $offset)) !== false) {
                $position = $start + strlen('Mail::to(');
                $depth = 1;

                for ($end = $position; $end < strlen($source) && $depth > 0; $end++) {
                    $depth += match ($source[$end]) {
                        '(' => 1,
                        ')' => -1,
                        default => 0,
                    };
                }

                $found[] = [$relative, trim(substr($source, $position, $end - $position - 1))];
                $offset = $end;
            }
        }

        $this->assertNotEmpty($found, 'No Mail::to() found under app/ — the scan itself is broken.');

        return $found;
    }
}
