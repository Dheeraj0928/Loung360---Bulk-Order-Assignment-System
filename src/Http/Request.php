<?php

declare(strict_types=1);

namespace Loung360\Http;

final class Request
{
    /**
     * @return array<string,string>
     */
    public static function query(): array
    {
        /** @var array<string,string> $q */
        $q = $_GET ?? [];
        return $q;
    }

    /**
     * @return array<string,mixed>
     */
    public static function jsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            return [];
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return [];
        }
        /** @var array<string,mixed> $data */
        return $data;
    }
}

