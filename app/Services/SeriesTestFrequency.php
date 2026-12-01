<?php
declare(strict_types=1);

namespace CatalogSuite\Services;

/** Formats explicit electrical test frequencies while retaining the source metadata. */
final class SeriesTestFrequency
{
    private const DECIMAL = '(?:\d+(?:\.\d+)?|\.\d+)';
    private const UNITS = [
        'mHz' => ['mHz', 0.001],
        'hz' => ['Hz', 1],
        'khz' => ['kHz', 1_000],
        'mhz' => ['MHz', 1_000_000],
        'ghz' => ['GHz', 1_000_000_000],
    ];

    /** @return array{display: string, unit: ?string}|null */
    public static function format(?string $value): ?array
    {
        $text = self::measurementText(trim(preg_replace('/\s+/u', ' ', $value ?? '') ?? ''));
        if ($text === null || $text === '' || preg_match('/\d,\d/', $text)) {
            return null;
        }

        // Test voltages can accompany frequencies. Only the frequency belongs in the overview.
        $text = preg_replace('~(?<![\w.])' . self::DECIMAL . ' *(?:[muµμ]?V) */ *(?=' . self::DECIMAL . ')~iu', '', $text);
        $endpoints = preg_split('/ *(?:[–−-]| to ) */iu', $text ?? '');
        if (count($endpoints) === 2) {
            $readings = self::readings($endpoints);
            if ($readings === null || $readings[0]['hertz'] >= $readings[1]['hertz']) {
                return null;
            }
            return self::display($readings, '–');
        }
        $readings = self::readings(preg_split('~ *[,/] *~', $text ?? ''));
        if ($readings === null) {
            return null;
        }

        $unique = [];
        foreach ($readings as $reading) {
            $unique[(string) $reading['hertz']] ??= $reading;
        }
        usort($unique, static fn (array $left, array $right): int => $left['hertz'] <=> $right['hertz']);
        return self::display($unique, ' / ');
    }

    private static function measurementText(string $text): ?string
    {
        // Each explicit reading can carry its own description of what was tested.
        if (str_contains($text, ' | ')) {
            $readings = [];
            foreach (explode(';', $text) as $entry) {
                [$reading, $condition] = array_pad(explode(' | ', trim($entry), 2), 2, '');
                if ($condition === '' || str_contains($condition, '|')) {
                    return null;
                }
                $readings[] = $reading;
            }
            return implode(', ', $readings);
        }

        // Match catalog formats that explicitly identify these values as electrical test conditions.
        if (preg_match('/^The electrical characteristics list (.+) for electrical testing\. See the table for the applicable parts\.$/iu', $text, $match)) {
            return $match[1];
        }
        if (stripos($text, ' for ') === false) {
            return $text;
        }

        $conditions = [];
        $listed = '(?:all [\p{L}0-9 -]+ listed parts|the listed (?:[^.!?;]+ parts|[a-z][a-z0-9-]*\d[a-z0-9-]*))';
        foreach (preg_split('/\. +/u', $text) as $sentence) {
            if (!preg_match('/^(.+?) for ' . $listed . '\.?$/iuD', $sentence, $match)) {
                return null;
            }
            $conditions[] = $match[1];
        }
        return implode(', ', $conditions);
    }

    /** @return list<array{number: string, unit: string, hertz: float}>|null */
    private static function readings(array $tokens): ?array
    {
        $values = [];
        foreach ($tokens as $token) {
            if (!preg_match('/^(' . self::DECIMAL . ') *([kmg]?hz)?$/iD', $token, $match)) {
                return null;
            }
            $symbol = $match[2] ?? '';
            $values[] = [$match[1], $symbol === 'mHz' ? $symbol : strtolower($symbol)];
        }
        $trailingUnit = $values[array_key_last($values)][1];
        $explicitUnits = array_unique(array_filter(array_column($values, 1)));
        $readings = [];
        foreach ($values as [$number, $unit]) {
            // An unqualified number can inherit the final unit when all explicit units agree.
            if ($unit === '' && ($trailingUnit === '' || count($explicitUnits) !== 1)) {
                return null;
            }
            [$label, $factor] = self::UNITS[$unit === '' ? $trailingUnit : $unit];
            $hertz = (float) $number * $factor;
            if ($hertz <= 0 || !is_finite($hertz)) {
                return null;
            }
            [$integer, $fraction] = array_pad(explode('.', $number, 2), 2, '');
            $integer = ltrim($integer, '0') ?: '0';
            $fraction = rtrim($fraction, '0');
            $readings[] = [
                'number' => $integer . ($fraction === '' ? '' : '.' . $fraction),
                'unit' => $label,
                'hertz' => $hertz,
            ];
        }
        return $readings;
    }

    /** @return array{display: string, unit: ?string} */
    private static function display(array $readings, string $separator): array
    {
        $units = array_unique(array_column($readings, 'unit'));
        if (count($units) === 1) {
            $unit = $units[0];
            return ['display' => implode($separator, array_column($readings, 'number')) . ' ' . $unit, 'unit' => $unit];
        }
        $values = array_map(static fn (array $reading): string => $reading['number'] . ' ' . $reading['unit'], $readings);
        return ['display' => implode($separator, $values), 'unit' => null];
    }
}
