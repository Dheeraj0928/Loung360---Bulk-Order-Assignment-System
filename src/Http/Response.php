<?php

declare(strict_types=1);

namespace Loung360\Http;

final class Response
{
    /**
     * @param array<string,mixed> $payload
     */
    public static function json(array $payload, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param array<string,mixed> $payload
     */
    public static function error(string $code, string $message, int $status = 400, array $payload = []): void
    {
        self::json(array_merge([
            'error' => $code,
            'message' => $message,
        ], $payload), $status);
    }
}

