<?php

declare(strict_types=1);

namespace Keepnew\Brevo;

/**
 * Client minimal de l'API Brevo v3 (JSON, clé dans l'en-tête `api-key`).
 *
 * `$transport` permet aux tests de remplacer l'appel HTTP réel :
 * fn(string $method, string $url, ?string $body): array{0:int, 1:string}.
 */
class BrevoClient
{
    public const BASE = 'https://api.brevo.com/v3';

    /** @var (callable(string, string, ?string): array{0:int, 1:string})|null */
    private $transport;

    public function __construct(
        private readonly string $apiKey,
        ?callable $transport = null,
        private readonly string $baseUrl = self::BASE,
    ) {
        $this->transport = $transport;
    }

    public function configured(): bool
    {
        return $this->apiKey !== '';
    }

    /** @return array<string, mixed> */
    public function get(string $path): array
    {
        return $this->request('GET', $path);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function post(string $path, array $body): array
    {
        return $this->request('POST', $path, $body);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function put(string $path, array $body): array
    {
        return $this->request('PUT', $path, $body);
    }

    /** @return array<string, mixed> */
    public function delete(string $path): array
    {
        return $this->request('DELETE', $path);
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $body = null): array
    {
        if (!$this->configured()) {
            throw new BrevoException('BREVO_API_KEY est vide dans .env.', 401);
        }
        $url = str_starts_with($path, 'http') ? $path : rtrim($this->baseUrl !== '' ? $this->baseUrl : self::BASE, '/') . $path;
        $json = $body !== null ? json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : null;

        [$status, $response] = $this->transport !== null
            ? ($this->transport)($method, $url, $json)
            : $this->curl($method, $url, $json);

        $data = $response !== '' ? json_decode($response, true) : [];
        if (!is_array($data)) {
            $data = [];
        }
        if ($status < 200 || $status >= 300) {
            $message = (string) ($data['message'] ?? ('HTTP ' . $status));
            throw new BrevoException('Brevo : ' . $message, $status, (string) ($data['code'] ?? ''));
        }

        return $data;
    }

    /** @return array{0:int, 1:string} */
    private function curl(string $method, string $url, ?string $json): array
    {
        $ch = curl_init($url);
        $headers = ['api-key: ' . $this->apiKey, 'accept: application/json'];
        if ($json !== null) {
            $headers[] = 'content-type: application/json';
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($json !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
        }
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($response === false) {
            throw new BrevoException('Brevo injoignable : ' . $error, 0);
        }

        return [$status, (string) $response];
    }
}
