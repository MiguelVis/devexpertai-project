<?php

declare(strict_types=1);

namespace App\Db;

/**
 * Splits the project's db/*.sql scripts into statements.
 */
final class SqlScript
{
    /**
     * Splits a db/*.sql script into statements (without the trailing semicolon).
     * Format rule: full-line "--" comments only, each statement ends with ";" at the end of a line,
     * no ";" inside comments or string literals, no DELIMITER.
     *
     * @return list<string>
     */
    public static function split(string $sql): array
    {
        $statements = [];
        $current = [];
        foreach (preg_split('/\R/', $sql) ?: [] as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '--')) {
                continue;
            }
            $current[] = rtrim($line);
            if (str_ends_with($trimmed, ';')) {
                $statement = trim(substr(implode("\n", $current), 0, -1));
                if ($statement !== '') {
                    $statements[] = $statement;
                }
                $current = [];
            }
        }
        $rest = trim(implode("\n", $current));
        if ($rest !== '') {
            $statements[] = $rest;
        }
        return $statements;
    }
}
