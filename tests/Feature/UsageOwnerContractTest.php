<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Every metered call names whose work it is, or says why it does not need to.
 *
 * A call with no `owner:` is attributed to whoever asked, and in a worker
 * nobody did: the row is written with no user, silently, and that history
 * cannot be backfilled (docs-and-specs/billing.md, "Per-seller attribution").
 * Nothing about such a row looks wrong, which is the kind of mistake this
 * class of test exists for.
 */
class UsageOwnerContractTest extends TestCase
{
    /** File => why its metered calls need no owner. */
    private const WITHOUT_OWNER = [
        'app/Services/Assistant/IntentClassifier.php' => 'runs only inside HandleAssistantCommand, which names the seller who wrote with Measured::by()',
    ];

    public function test_every_metered_call_names_its_owner_or_says_why_not(): void
    {
        $missing = [];

        foreach (File::allFiles(app_path()) as $file) {
            $path = 'app/'.str_replace('\\', '/', $file->getRelativePathname());

            foreach ($this->calls($file->getContents()) as $call) {
                if (! str_contains($call, 'owner:') && ! isset(self::WITHOUT_OWNER[$path])) {
                    $missing[] = $path;
                }
            }
        }

        $this->assertSame([], array_values(array_unique($missing)),
            'A Measured::as() call has no owner: and its file is not in WITHOUT_OWNER. Pass whose work it is (the customer\'s seller, the seller being sent to, the line\'s owner), or list the file with the reason nobody needs naming.');
    }

    public function test_every_excused_file_still_has_a_call_to_excuse(): void
    {
        foreach (array_keys(self::WITHOUT_OWNER) as $path) {
            $this->assertNotSame([], $this->calls(File::get(base_path($path))), "{$path} no longer meters anything; take it off WITHOUT_OWNER.");
        }
    }

    /**
     * The text of each `Measured::as(` call, comments left out, up to the
     * parenthesis that closes it.
     *
     * @return array<int, string>
     */
    private function calls(string $source): array
    {
        $code = '';

        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $code .= is_array($token) ? $token[1] : $token;
        }

        $calls = [];
        $offset = 0;

        while (($start = strpos($code, 'Measured::as(', $offset)) !== false) {
            $depth = 0;

            for ($i = $start + strlen('Measured::as'); $i < strlen($code); $i++) {
                $depth += $code[$i] === '(' ? 1 : ($code[$i] === ')' ? -1 : 0);

                if ($depth === 0) {
                    break;
                }
            }

            $calls[] = substr($code, $start, $i - $start + 1);
            $offset = $i;
        }

        return $calls;
    }
}
