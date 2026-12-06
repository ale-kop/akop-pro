<?php

namespace App\Support\LinkedDevice;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Laravel's side of the direct-connection control port (direct-connection/src/service/control.js).
 *
 * Laravel calls; the sidecar never calls Laravel. Every request is signed
 * with the key both sides hold, and so is every answer — checked here before
 * a byte of it is believed, so that a process squatting the port while the
 * sidecar is down cannot feed Laravel a status.
 *
 * Request:  hmac(key, "{timestamp}\n{nonce}\n{METHOD}\n{path?query}\n{sha256(body)}")
 * Response: hmac(key, "{nonce}\n{status}\n{sha256(body)}")
 */
class Sidecar
{
    public function fleet(): array
    {
        return $this->call('GET', '/fleet');
    }

    public function device(int $id): array
    {
        return $this->call('GET', "/sessions/{$id}");
    }

    /**
     * The 8-character code the seller types on the phone.
     *
     * `$history` is fixed here for the life of the session: false is the
     * organization's "não importar", and the sidecar writes no pairing history
     * for it whatever the triage later submits.
     */
    public function pair(int $id, string $phone, bool $history = true): string
    {
        return $this->call('POST', "/sessions/{$id}/pair", ['phone' => $phone, 'history' => $history])['code'];
    }

    public function pairQr(int $id, string $phone, bool $history = true): array
    {
        return $this->call('POST', "/sessions/{$id}/pair", ['phone' => $phone, 'method' => 'qr', 'history' => $history]);
    }

    public function pairBoth(int $id, string $phone, bool $history = true): array
    {
        return $this->call('POST', "/sessions/{$id}/pair", ['phone' => $phone, 'method' => 'both', 'history' => $history]);
    }

    /** The current QR reference, never part of the fleet or event trail. */
    public function pairingQr(int $id): array
    {
        return $this->call('GET', "/sessions/{$id}/pair");
    }

    /** result | stream_401 | unconfirmed | not_attempted | already_ended */
    public function unlink(int $id): string
    {
        return $this->call('POST', "/sessions/{$id}/unlink")['outcome'];
    }

    public function events(int $id, int $after): array
    {
        return $this->call('GET', "/sessions/{$id}/events?after={$after}")['events'];
    }

    /** What the device received and Laravel has not answered for yet, in order. */
    public function outbox(int $id, int $after = 0, int $limit = 100): array
    {
        return $this->call('GET', "/sessions/{$id}/outbox?after={$after}&limit={$limit}")['rows'];
    }

    /** @param  list<array{seq: int, state: string, media?: bool}>  $results  `media`: keep the file's keys, a job will fetch it */
    public function ack(int $id, array $results): void
    {
        $this->call('POST', "/sessions/{$id}/outbox/ack", ['results' => $results]);
    }

    /** The pairing triage: push names, numbers, recency and counts — never content. */
    public function triage(int $id): array
    {
        return $this->call('GET', "/sessions/{$id}/triage");
    }

    /** @param  list<string>  $personal  the numbers the seller unticked */
    public function submitTriage(int $id, array $personal): array
    {
        return $this->call('POST', "/sessions/{$id}/triage", ['exclude' => array_values($personal)]);
    }

    public function exclude(int $id, string $number): void
    {
        $this->call('POST', "/sessions/{$id}/exclude", ['number' => $number]);
    }

    /**
     * A written row's file, downloaded and decrypted by the sidecar:
     * `['mime' => ..., 'data' => base64]`. Null when there is nothing to
     * fetch — no keys for that ref (404), or the host no longer has the file
     * (410). Anything else raises, and the job retries.
     */
    public function media(int $id, int $ref): ?array
    {
        try {
            return $this->call('GET', "/sessions/{$id}/media/{$ref}");
        } catch (SidecarException $e) {
            if (in_array($e->getCode(), [404, 410], true)) {
                return null;
            }
            throw $e;
        }
    }

    public function forgetMedia(int $id, int $ref): void
    {
        $this->call('POST', "/sessions/{$id}/media/{$ref}/forget");
    }

    /** A paused or degraded session reconnects — after a person read why it stopped. */
    public function resume(int $id): array
    {
        return $this->call('POST', "/sessions/{$id}/resume");
    }

    public function stopFleet(string $reason): array
    {
        return $this->call('POST', '/fleet/stop', ['reason' => $reason]);
    }

    public function resumeFleet(): array
    {
        return $this->call('POST', '/fleet/resume');
    }

    private function call(string $method, string $path, ?array $input = null): array
    {
        $key = (string) config('akop.direct.control_key');
        if (strlen($key) < 32) {
            throw new SidecarException('The direct-connection control key is not configured.');
        }

        $body = $input === null ? '' : json_encode($input);
        $timestamp = (string) now()->getTimestamp();
        $nonce = Str::random(32);
        $signature = hash_hmac('sha256', implode("\n", [$timestamp, $nonce, $method, $path, hash('sha256', $body)]), $key);

        try {
            $request = Http::linkedDevice()->withHeaders([
                'x-akop-timestamp' => $timestamp,
                'x-akop-nonce' => $nonce,
                'x-akop-signature' => $signature,
            ]);
            $response = $method === 'GET'
                ? $request->send('GET', $path)
                : $request->withBody($body, 'application/json')->send($method, $path);
        } catch (ConnectionException $e) {
            throw new SidecarException('The direct-connection sidecar is not answering.', previous: $e);
        }

        $this->verify($response, $nonce, $key);

        if (! $response->successful()) {
            throw new SidecarException(
                "The direct-connection sidecar refused {$method} {$path}: ".($response->json('error') ?? $response->status()),
                $response->status(),
            );
        }

        return $response->json() ?? [];
    }

    private function verify(Response $response, string $nonce, string $key): void
    {
        $expected = hash_hmac('sha256', implode("\n", [$nonce, $response->status(), hash('sha256', $response->body())]), $key);

        if (! hash_equals($expected, (string) $response->header('x-akop-signature'))) {
            throw new SidecarException('An answer on the direct-connection port was not signed by the sidecar.');
        }
    }
}
