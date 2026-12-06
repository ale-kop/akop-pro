<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Support\Tenancy;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * The direct-connection sidecar's control port, as Laravel sees it.
 *
 * It checks every request's signature and signs every answer exactly as
 * direct-connection/src/service/control.js does, so a test through it exercises
 * both halves of the HMAC. Answers come from one reassignable closure,
 * `$this->routes`, for the reason AGENTS.md gives: a second `Http::fake()`
 * in a test is never reached, and the test passes against the first one.
 */
trait FakesLinkedDeviceSidecar
{
    private const KEY = 'test-control-key-0123456789abcdef0123456789abcdef';

    /** What the sidecar answers, by route; reassigned per test (see AGENTS.md on Http::fake). */
    private Closure $routes;

    /** Whether the fake signs its answers; one test turns it off. */
    private bool $signs = true;

    /** @var list<array{method: string, path: string, body: string}> */
    private array $calls = [];

    protected function setUpFakesLinkedDeviceSidecar(): void
    {

        config([
            'akop.direct.enabled' => true,
            'akop.direct.control_url' => 'http://127.0.0.1:18450',
            'akop.direct.control_key' => self::KEY,
        ]);

        $this->routes = fn (string $method, string $path) => [404, ['error' => 'not_found']];
        Http::fake(fn (Request $request) => $this->answer($request));
    }

    private function answer(Request $request)
    {
        $path = parse_url($request->url(), PHP_URL_PATH).(($q = parse_url($request->url(), PHP_URL_QUERY)) ? "?{$q}" : '');
        $this->calls[] = ['method' => $request->method(), 'path' => $path, 'body' => $request->body()];

        // The request must be signed the way control.js checks it.
        $expected = hash_hmac('sha256', implode("\n", [
            $request->header('x-akop-timestamp')[0], $request->header('x-akop-nonce')[0], $request->method(), $path, hash('sha256', $request->body()),
        ]), self::KEY);
        $this->assertSame($expected, $request->header('x-akop-signature')[0], 'request signature');

        [$status, $payload] = ($this->routes)($request->method(), $path, json_decode($request->body() ?: '{}', true));
        $body = json_encode($payload);
        $signature = $this->signs ? hash_hmac('sha256', implode("\n", [$request->header('x-akop-nonce')[0], $status, hash('sha256', $body)]), self::KEY) : 'unsigned';

        return Http::response($body, $status, ['x-akop-signature' => $signature]);
    }

    private function seller(array $attributes = []): User
    {
        $user = User::factory()->create([
            'whatsapp_number' => '5520987654321',
            'whatsapp_verified_at' => now(),
            ...$attributes,
        ]);
        Tenancy::useId($user->organization_id);

        return $user;
    }
}
