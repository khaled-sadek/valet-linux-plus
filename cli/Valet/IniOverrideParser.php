<?php

namespace Valet;

/**
 * Parse and format Valet-managed PHP INI override drop-in files.
 */
class IniOverrideParser
{
    /**
     * Parse key=value directives from a Valet-managed INI override file.
     *
     * @return array<string, string>
     */
    public function parse(string $contents): array
    {
        $overrides = [];

        foreach (preg_split('/\r?\n/', $contents) ?: [] as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, ';') || str_starts_with($trimmed, '#')) {
                continue;
            }

            if (!str_contains($trimmed, '=')) {
                continue;
            }

            [$key, $rawValue] = explode('=', $trimmed, 2);
            $key = trim($key);
            if ($key === '') {
                continue;
            }

            $overrides[$key] = $this->unquoteValue(trim($rawValue));
        }

        return $overrides;
    }

    /**
     * Render sorted INI override directives with the managed header.
     *
     * @param array<string, string> $overrides
     */
    public function render(array $overrides, string $header): string
    {
        ksort($overrides, SORT_STRING);

        $lines = [$header];
        foreach ($overrides as $key => $value) {
            $lines[] = $key . '=' . $this->formatValue($value);
        }

        return implode("\n", $lines) . "\n";
    }

    private function unquoteValue(string $value): string
    {
        if (strlen($value) >= 2 && $value[0] === '"' && str_ends_with($value, '"')) {
            return str_replace(['\"', '\\\\'], ['"', '\\'], substr($value, 1, -1));
        }

        if (strlen($value) >= 2 && $value[0] === "'" && str_ends_with($value, "'")) {
            return substr($value, 1, -1);
        }

        return $value;
    }

    private function formatValue(string $value): string
    {
        // Quote empty strings or values containing whitespace, comment markers, or quotes for safe INI parsing.
        if ($value === '' || preg_match('/[\s;#"\'\\\\]/', $value) === 1) {
            return '"' . str_replace(['\\', '"'], ['\\\\', '\"'], $value) . '"';
        }

        return $value;
    }
}
