<?php
declare(strict_types=1);

namespace CatalogSuite\Services;

/** Shapes the existing series aggregates for the detail page specification grid. */
final class SeriesSpecificationSummary
{
    private const EMC = [
        'acf.impedance', 'acf.inductance', 'acf.dcr', 'acf.dcr_typ', 'acf.irms', 'acf.isat',
    ];
    private const MAGNETIC = [
        'acf.inductance', 'acf.impedance', 'acf.dcr', 'acf.dcr_typ', 'acf.irms', 'acf.isat', 'acf.insertion_loss',
    ];
    private const TRANSFORMER = [
        'acf.inductance', 'acf.insertion_loss', 'acf.power', 'acf.terminal_pins',
    ];
    private const WIRELESS = [
        'acf.power', 'acf.inductance', 'acf.dcr', 'acf.dcr_typ', 'acf.irms', 'acf.isat', 'acf.qi_standard',
        'acf.module_length', 'acf.module_width',
    ];

    /** @return list<array{key: string, label: string, display: string, unit: ?string, status: string}> */
    public static function items(array $summary, array $metadata): array
    {
        $metadata = array_column($metadata, null, 'key');
        $items = [];
        $productType = self::metadataText($metadata['series_product_type'] ?? []);
        if ($productType !== null) {
            $items[] = self::item('series_product_type', 'Product Type', $productType);
        }

        $frequency = SeriesTestFrequency::format(self::metadataText($metadata['series_test_frequency'] ?? []));
        if ($frequency !== null) {
            $items[] = self::item('series_test_frequency', 'Test Frequency', $frequency['display'], $frequency['unit']);
        }
        $items[] = self::item('partCount', 'Number of Parts', number_format($summary['partCount']));

        $dimensions = $summary['dimensions'];
        if ($dimensions['status'] === 'available') {
            $items[] = self::item('dimensions', 'Dimensions', $dimensions['display'], $dimensions['unit']);
        }

        $path = explode('/', $summary['series']['path'], 4);
        $priorities = match ($path[1] ?? '') {
            'emc-components', 'automotive-emc-components' => self::EMC,
            'transformer' => self::TRANSFORMER,
            'wireless-power-transfer', 'automotive-wireless-power-transfer' => self::WIRELESS,
            default => self::MAGNETIC,
        };
        $specifications = (array) $summary['specifications'];
        foreach ($priorities as $key) {
            $spec = $specifications[$key] ?? null;
            if ($spec === null || $spec['status'] !== 'available' || $spec['display'] === '') {
                continue;
            }
            $label = $spec['label'];
            if (isset($spec['min'], $spec['max']) && $spec['min'] !== $spec['max']) {
                $label .= ' Range';
            }
            $items[] = self::item($key, $label, $spec['display'], $spec['unit'] ?? null);
        }
        return $items;
    }

    private static function metadataText(array $field): ?string
    {
        $text = trim((string) ($field['value'] ?? ''));
        $missing = ['', '-', '—', 'n/a', 'na', 'not applicable', 'not available', 'none', 'unknown', 'tbd'];
        return ($field['type'] ?? null) === 'text' && !in_array(strtolower($text), $missing, true) ? $text : null;
    }

    private static function item(string $key, string $label, string $display, ?string $unit = null): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'display' => $display,
            'unit' => $unit,
            'status' => 'available',
        ];
    }
}
