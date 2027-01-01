<?php

declare(strict_types=1);

namespace Evirma\Bundle\EssentialsBundle\Service\Db;

use Doctrine\DBAL\Types\ConversionException;
use Exception;
use ReflectionProperty;
use Throwable;

/**
 * Removes query values from everything that describes a database error.
 */
final class SqlErrorSanitizer
{
    private const string MASK = '…';

    /**
     * Keeps parameter names, replaces values with their type and length.
     *
     * @param array<array-key, mixed> $params
     * @return array<array-key, string>
     */
    public static function params(array $params): array
    {
        return array_map(static fn(mixed $value): string => match (true) {
            is_string($value) => 'string(' . mb_strlen($value) . ')',
            is_array($value) => 'array(' . count($value) . ')',
            default => get_debug_type($value),
        }, $params);
    }

    public static function sql(string $sql): string
    {
        return preg_replace(
            [
                // An unterminated literal is hidden up to the end of the query.
                "/'[^']*+(?:'|\z)/",
                '/(?<![\w:$"])\d[\w.]*+/',
            ],
            ["'" . self::MASK . "'", self::MASK],
            $sql
        ) ?? '[sql hidden]';
    }

    /**
     * Rewrites messages of the error and all its previous errors in place.
     */
    public static function cleanMessages(Throwable $error): void
    {
        do {
            $message = $error->getMessage();
            $clean = self::message($error, $message);

            if ($clean !== $message && $error instanceof Exception) {
                (new ReflectionProperty(Exception::class, 'message'))->setValue($error, $clean);
            }
        } while ($error = $error->getPrevious());
    }

    private static function message(Throwable $error, string $message): string
    {
        if ($error instanceof ConversionException) {
            // Greedy match: the value itself may look like the end of the message.
            return preg_replace(
                '/^(Could not convert (?:PHP|database) value )(?!of type ).*( to (?:type|Doctrine Type) )/s',
                '$1' . self::MASK . '$2',
                $message
            ) ?? self::MASK;
        }

        if (!str_contains($message, 'SQLSTATE[')) {
            return $message;
        }

        // In data and syntax errors quotes hold the value, which may contain line breaks and quotes of its own:
        // hide it before cutting the lines. In other errors quotes hold names of constraints and columns.
        if (preg_match('/SQLSTATE\[(?:22|42601)/', $message) && ($quote = strpos($message, '"')) !== false) {
            $message = substr($message, 0, $quote) . '"' . self::MASK . '"';
        }

        return explode("\n", $message, 2)[0];
    }
}
