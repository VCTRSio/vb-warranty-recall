<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbWarrantyRecall\Services;

use App\Support\OutboundUrl;
use Illuminate\Support\Facades\Http;

/**
 * NHTSA API client — all calls are free and require no authentication.
 *
 * Ports packages/plugins/warranty-recall/client.ts:
 *   - vPIC VIN Decode: https://vpic.nhtsa.dot.gov/api/vehicles/DecodeVin/{VIN}?format=json
 *   - Recalls by Vehicle: https://api.nhtsa.gov/recalls/recallsByVehicle?make=&model=&modelYear=
 *   - Products lookups: https://api.nhtsa.gov/products/vehicle/{modelYears|makes|models}
 *
 * Every outbound URL is passed through App\Support\OutboundUrl::assertSafe()
 * before the request (SSRF guard; the NHTSA hosts are public and pass). Parsing
 * is defensive — vPIC returns null for missing fields and the recalls endpoint
 * varies the results key casing.
 */
final class NhtsaClient
{
    private const VPIC_BASE = 'https://vpic.nhtsa.dot.gov/api/vehicles';

    private const RECALLS_BASE = 'https://api.nhtsa.gov/recalls';

    private const PRODUCTS_BASE = 'https://api.nhtsa.gov/products/vehicle';

    private const TIMEOUT_SECONDS = 15;

    /**
     * Built-in high-severity keywords (client.ts HIGH_KEYWORDS). Per-tenant
     * custom keywords are appended to this list by classifySeverity().
     *
     * @var list<string>
     */
    private const HIGH_KEYWORDS = [
        'fire', 'crash', 'death', 'injury', 'airbag', 'fuel', 'brake', 'explosion',
        'fatal', 'rollover', 'steer', 'accelerat', 'burn', 'ignit',
    ];

    /**
     * Built-in medium-severity keywords (client.ts MEDIUM_KEYWORDS).
     *
     * @var list<string>
     */
    private const MEDIUM_KEYWORDS = [
        'fail', 'loss of power', 'engine', 'transmission', 'electrical', 'overheat',
        'leak', 'corrosion', 'fracture', 'detach', 'separate',
    ];

    /**
     * Decode a VIN via vPIC and normalise Results[0] fields.
     *
     * @return array{
     *     vin: string, make: string, model: string, modelYear: string,
     *     vehicleType: string, bodyClass: string, engineCylinders: string,
     *     displacementL: string, fuelTypePrimary: string, driveType: string,
     *     plantCountry: string, errorCode: string, errorText: string
     * }
     */
    public function decodeVin(string $vin): array
    {
        $cleanVin = strtoupper(trim($vin));
        $url = self::VPIC_BASE.'/DecodeVin/'.rawurlencode($cleanVin).'?format=json';

        $data = $this->getJson($url);

        /** @var list<array<string, mixed>> $results */
        $results = is_array($data['Results'] ?? null) ? $data['Results'] : [];

        return [
            'vin' => $cleanVin,
            'make' => $this->extractVpicValue($results, 'Make'),
            'model' => $this->extractVpicValue($results, 'Model'),
            'modelYear' => $this->extractVpicValue($results, 'Model Year'),
            'vehicleType' => $this->extractVpicValue($results, 'Vehicle Type'),
            'bodyClass' => $this->extractVpicValue($results, 'Body Class'),
            'engineCylinders' => $this->extractVpicValue($results, 'Engine Number of Cylinders'),
            'displacementL' => $this->extractVpicValue($results, 'Displacement (L)'),
            'fuelTypePrimary' => $this->extractVpicValue($results, 'Fuel Type - Primary'),
            'driveType' => $this->extractVpicValue($results, 'Drive Type'),
            'plantCountry' => $this->extractVpicValue($results, 'Plant Country'),
            'errorCode' => $this->extractVpicValue($results, 'Error Code'),
            'errorText' => $this->extractVpicValue($results, 'Error Text'),
        ];
    }

    /**
     * Fetch recalls for a make/model/year. Tries a set of model-name candidates
     * (Ford heavy-duty alias fallback); a 400/404 for one candidate means "try
     * the next alias" rather than a hard error. Returns the first non-empty
     * result set, or [].
     *
     * @return list<array<string, mixed>>
     */
    public function getRecallsByVehicle(string $make, string $model, int $year): array
    {
        $cleanMake = trim($make);
        $cleanModel = trim($model);

        if ($cleanMake === '' || $cleanModel === '' || $year <= 0) {
            return [];
        }

        foreach ($this->buildRecallModelCandidates($cleanMake, $cleanModel) as $candidate) {
            $query = http_build_query([
                'make' => $cleanMake,
                'model' => $candidate,
                'modelYear' => (string) $year,
            ], '', '&', PHP_QUERY_RFC3986);
            $url = self::RECALLS_BASE.'/recallsByVehicle?'.$query;

            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->get(OutboundUrl::assertSafe($url));

            // 400/404 often means NHTSA doesn't recognise this exact model
            // label — try known aliases before treating it as "no recalls".
            if ($response->status() === 400 || $response->status() === 404) {
                continue;
            }

            $response->throw();

            /** @var array<string, mixed> $data */
            $data = (array) $response->json();
            $results = $this->extractRecallResults($data);

            if ($results !== []) {
                return $results;
            }
        }

        return [];
    }

    /**
     * List recall model years (deduped, numeric-descending).
     *
     * @return list<string>
     */
    public function listModelYears(): array
    {
        $url = self::PRODUCTS_BASE.'/modelYears?'.http_build_query(['issueType' => 'r']);
        $rows = $this->productRows($url);

        $years = [];
        $seen = [];
        foreach ($rows as $row) {
            $value = trim((string) ($row['modelYear'] ?? ''));
            if ($value !== '' && ! isset($seen[$value])) {
                $seen[$value] = true;
                $years[] = $value;
            }
        }

        usort($years, static fn (string $a, string $b): int => (int) $b <=> (int) $a);

        return $years;
    }

    /**
     * List makes for a model year (deduped, alphabetically sorted).
     *
     * @return list<string>
     */
    public function listMakes(int $year): array
    {
        $url = self::PRODUCTS_BASE.'/makes?'.http_build_query([
            'modelYear' => (string) $year,
            'issueType' => 'r',
        ]);

        return $this->uniqueSorted($this->productRows($url), 'make');
    }

    /**
     * List models for a make + model year (deduped, alphabetically sorted).
     *
     * @return list<string>
     */
    public function listModels(string $make, int $year): array
    {
        $url = self::PRODUCTS_BASE.'/models?'.http_build_query([
            'modelYear' => (string) $year,
            'make' => trim($make),
            'issueType' => 'r',
        ]);

        return $this->uniqueSorted($this->productRows($url), 'model');
    }

    /**
     * Classify recall text severity by keyword. The built-in HIGH_KEYWORDS are
     * always checked; $highSeverityKeywords are per-tenant custom high keywords
     * appended to that list (client.ts classifyRecallSeverity).
     *
     * @param  list<string>  $highSeverityKeywords
     * @return 'high'|'medium'|'low'
     */
    public function classifySeverity(string $text, array $highSeverityKeywords): string
    {
        $haystack = strtolower($text);

        $highKeywords = self::HIGH_KEYWORDS;
        foreach ($highSeverityKeywords as $keyword) {
            $keyword = strtolower(trim($keyword));
            if ($keyword !== '') {
                $highKeywords[] = $keyword;
            }
        }

        foreach ($highKeywords as $keyword) {
            if (str_contains($haystack, $keyword)) {
                return 'high';
            }
        }

        foreach (self::MEDIUM_KEYWORDS as $keyword) {
            if (str_contains($haystack, $keyword)) {
                return 'medium';
            }
        }

        return 'low';
    }

    /**
     * Build the ordered list of model-name candidates to query recalls with.
     * Ford heavy-duty pickups (F-250..F-600) are also known to NHTSA under
     * "… SD" / "… SUPER DUTY" labels (client.ts buildRecallModelCandidates).
     *
     * @return list<string>
     */
    private function buildRecallModelCandidates(string $make, string $model): array
    {
        $cleanMake = strtoupper(trim($make));
        $cleanModel = trim($model);

        $seen = [];
        $candidates = [];

        $push = static function (string $value) use (&$seen, &$candidates): void {
            $next = trim($value);
            if ($next === '') {
                return;
            }
            $key = strtoupper($next);
            if (isset($seen[$key])) {
                return;
            }
            $seen[$key] = true;
            $candidates[] = $next;
        };

        $push($cleanModel);

        if ($cleanMake === 'FORD' && preg_match('/^F-?(\d{3})$/i', $cleanModel, $m) === 1) {
            $digits = $m[1];
            if (in_array($digits, ['250', '350', '450', '550', '600'], true)) {
                $normalized = 'F-'.$digits;
                $push($normalized.' SD');
                $push($normalized.' SUPER DUTY');
            }
        }

        return $candidates;
    }

    /**
     * Pull the recall results array, tolerating both `Results` and `results`.
     *
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private function extractRecallResults(array $data): array
    {
        $results = $data['Results'] ?? $data['results'] ?? [];
        if (! is_array($results)) {
            return [];
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = array_values(array_filter($results, 'is_array'));

        return $rows;
    }

    /**
     * Find a vPIC Variable's Value, normalising null/missing to ''.
     *
     * @param  list<array<string, mixed>>  $results
     */
    private function extractVpicValue(array $results, string $variableName): string
    {
        foreach ($results as $row) {
            if (($row['Variable'] ?? null) === $variableName) {
                $value = $row['Value'] ?? null;

                return $value === null ? '' : trim((string) $value);
            }
        }

        return '';
    }

    /**
     * GET a products/vehicle URL and return its `results` rows defensively.
     *
     * @return list<array<string, mixed>>
     */
    private function productRows(string $url): array
    {
        $data = $this->getJson($url);
        $rows = $data['results'] ?? [];
        if (! is_array($rows)) {
            return [];
        }

        /** @var list<array<string, mixed>> $out */
        $out = array_values(array_filter($rows, 'is_array'));

        return $out;
    }

    /**
     * Deduplicate + alphabetically sort a single string column across rows,
     * dropping blanks (client.ts uniqueSorted).
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<string>
     */
    private function uniqueSorted(array $rows, string $column): array
    {
        $seen = [];
        $values = [];
        foreach ($rows as $row) {
            $value = trim((string) ($row[$column] ?? ''));
            if ($value !== '' && ! isset($seen[$value])) {
                $seen[$value] = true;
                $values[] = $value;
            }
        }

        usort($values, static fn (string $a, string $b): int => strcmp($a, $b));

        return $values;
    }

    /**
     * GET a URL (guarded, timed out) and decode its JSON body to an array.
     *
     * @return array<string, mixed>
     */
    private function getJson(string $url): array
    {
        $response = Http::timeout(self::TIMEOUT_SECONDS)
            ->get(OutboundUrl::assertSafe($url))
            ->throw();

        /** @var array<string, mixed> $data */
        $data = (array) $response->json();

        return $data;
    }
}
