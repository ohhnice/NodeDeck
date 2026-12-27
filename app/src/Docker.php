<?php
declare(strict_types=1);

final class DockerError extends RuntimeException
{
}

/** Spricht über den lokalen Socket mit der Docker Engine API. */
final class Docker
{
    private const SOCKET = '/var/run/docker.sock';

    /** @return array{0: int, 1: mixed} Statuscode und Antwort */
    public static function call(string $method, string $path, ?array $body = null, int $timeout = 15): array
    {
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_UNIX_SOCKET_PATH => self::SOCKET,
            CURLOPT_URL => 'http://docker' . $path,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR),
        ]);
        $response = curl_exec($curl);
        if ($response === false) {
            throw new DockerError('Docker antwortet nicht: ' . curl_error($curl));
        }
        return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), json_decode($response, true) ?? $response];
    }

    /** Wie call(), aber jeder nicht erwartete Statuscode ist ein Fehler. */
    public static function need(string $method, string $path, ?array $body = null, int $timeout = 15, array $also = []): mixed
    {
        [$status, $data] = self::call($method, $path, $body, $timeout);
        if ($status >= 300 && !in_array($status, $also, true)) {
            throw new DockerError(self::explain(is_array($data) ? (string) ($data['message'] ?? '') : (string) $data, $status));
        }
        return $data;
    }

    public static function inspect(string $name): ?array
    {
        [$status, $data] = self::call('GET', "/containers/$name/json");
        if ($status === 404) {
            return null;
        }
        if ($status !== 200) {
            throw new DockerError("Docker meldet Fehler $status.");
        }
        return $data;
    }

    public static function ensureImage(string $image): void
    {
        if (self::call('GET', '/images/' . self::encode($image) . '/json')[0] === 200) {
            return;
        }
        // Ohne Tag würde Docker alle Versionen laden
        if (!preg_match('#(:[\w.-]+|@sha256:[a-f0-9]+)$#', $image)) {
            $image .= ':latest';
        }
        self::need('POST', '/images/create?fromImage=' . rawurlencode($image), null, 1800);
        // Fehler beim Laden stehen teils nur im Datenstrom, deshalb am Ende nachsehen
        if (self::call('GET', '/images/' . self::encode($image) . '/json')[0] !== 200) {
            throw new DockerError("Das Image $image konnte nicht geladen werden.");
        }
    }

    private static function encode(string $image): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $image)));
    }

    private static function explain(string $message, int $status): string
    {
        if (preg_match('/(\d+)(?:\/\w+)?[^\d]*(?:port is already allocated|address already in use)/', $message, $m)) {
            return "Port $m[1] ist schon belegt.";
        }
        return 'Docker: ' . mb_substr($message ?: "Fehler $status", 0, 400);
    }
}
