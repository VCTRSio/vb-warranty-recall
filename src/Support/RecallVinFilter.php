<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbWarrantyRecall\Support;

/**
 * Port of core buildInventoryScanVinList (inventory-scan.ts): the single,
 * scan/count-critical VIN-validity filter shared by the scan pipeline.
 *
 * Keep VINs 11..17 chars long (trimmed + upper-cased), de-duplicated, preserving
 * first-seen order. This is the one home for the rule so the controllers'
 * scan-candidate counts and the queued scan's VIN set can never drift apart.
 */
final class RecallVinFilter
{
    /**
     * @param  iterable<string>  $vins
     * @return list<string>
     */
    public static function build(iterable $vins): array
    {
        $seen = [];
        $out = [];

        foreach ($vins as $raw) {
            $vin = strtoupper(trim($raw));
            $len = strlen($vin);
            if ($len < 11 || $len > 17) {
                continue;
            }
            if (isset($seen[$vin])) {
                continue;
            }
            $seen[$vin] = true;
            $out[] = $vin;
        }

        return $out;
    }
}
