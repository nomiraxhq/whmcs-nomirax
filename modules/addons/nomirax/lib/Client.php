<?php

namespace NomiraX\Whmcs;

/**
 * Calls NomiraX. Every call carries the API key and a signature over "{timestamp}.{body}"
 * (for a GET, the request path takes the body's place).
 */
final class Client
{
    public const EVENTS_PATH = '/api/v1/panel-connector/events';

    /** @var Settings */
    private $settings;

    public function __construct(Settings $settings)
    {
        $this->settings = $settings;
    }

    public static function sign(string $key, int $timestamp, string $body): string
    {
        return 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $key);
    }

    /**
     * Sends events; returns the per-event results keyed by the event id, or throws.
     *
     * @param array<int,array> $events
     * @return array<string,array> id => result
     */
    public function sendEvents(array $events, int $timeout = 10): array
    {
        $body = json_encode(['events' => array_values($events)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            throw new \RuntimeException('Could not encode the events as JSON.');
        }
        $response = $this->request('POST', self::EVENTS_PATH, $body, $timeout);
        $json = json_decode($response['body'], true);
        if ($response['status'] < 200 || $response['status'] >= 300) {
            $message = is_array($json) ? ($json['errors'][0]['message'] ?? $json['message'] ?? '') : '';
            throw new \RuntimeException('NomiraX answered ' . $response['status'] . ($message !== '' ? ': ' . $message : '.'));
        }
        $results = [];
        foreach (($json['data']['results'] ?? []) as $r) {
            if (isset($r['id'])) {
                $results[(string) $r['id']] = $r;
            }
        }
        return $results;
    }

    /** Downloads a file NomiraX offered with a reply (path from the reply payload). */
    public function download(string $path, int $timeout = 20): string
    {
        if (strpos($path, '/api/v1/panel-connector/attachments/') !== 0) {
            throw new \RuntimeException('Unexpected attachment path.');
        }
        $response = $this->request('GET', $path, '', $timeout);
        if ($response['status'] !== 200) {
            throw new \RuntimeException('NomiraX answered ' . $response['status'] . ' for an attachment.');
        }
        return $response['body'];
    }

    /** @return array{status:int, body:string} */
    private function request(string $method, string $path, string $body, int $timeout): array
    {
        if (!$this->settings->isConfigured()) {
            throw new \RuntimeException('Enter the NomiraX address and API key in the module settings first.');
        }
        $key = $this->settings->apiKey();
        $ts = time();
        $signed = $method === 'GET' ? $path : $body;
        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
            'X-NomiraX-Key: ' . $key,
            'X-NomiraX-Timestamp: ' . $ts,
            'X-NomiraX-Signature: ' . self::sign($key, $ts, $signed),
            'User-Agent: NomiraX-WHMCS/' . Version::MODULE,
        ];
        $ch = curl_init($this->settings->nomiraxUrl() . $path);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if ($method !== 'GET') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $out = curl_exec($ch);
        if ($out === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new \RuntimeException('NomiraX could not be reached: ' . $error);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['status' => $status, 'body' => (string) $out];
    }
}
