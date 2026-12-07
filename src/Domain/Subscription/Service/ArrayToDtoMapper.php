<?php

declare(strict_types=1);

namespace PhpList\Core\Domain\Subscription\Service;

use PhpList\Core\Domain\Subscription\Model\Dto\ImportSubscriberDto;

class ArrayToDtoMapper
{
    private const FK_HEADER = 'foreignkey';
    private const HTML_EMAIL_HEADER = 'htmlemail';
    private const EXTRA_DATA_HEADER = 'extradata';
    // 'blacklisted' stays a known header so the column is ignored instead of becoming an attribute
    private const KNOWN_HEADERS = [
        'email', 'confirmed', 'blacklisted', 'disabled',
        self::HTML_EMAIL_HEADER,
        self::EXTRA_DATA_HEADER,
        self::FK_HEADER,
    ];

    private const LEGACY_HEADERS = [
        'html_email' => self::HTML_EMAIL_HEADER,
        'extra_data' => self::EXTRA_DATA_HEADER,
    ];

    public function map(array $row): ImportSubscriberDto
    {
        // Normalize keys to lower-case for header matching safety (CSV library keeps original headers)
        $normalizedRow = $this->normalizeData($row);

        $email = strtolower(trim((string)($normalizedRow['email'] ?? '')));

        if (array_key_exists(self::FK_HEADER, $normalizedRow) && $normalizedRow[self::FK_HEADER] !== '') {
            $foreignKey = (string)$normalizedRow[self::FK_HEADER];
        }

        $extraAttributes = array_filter($normalizedRow, function ($key) {
            return !in_array($key, self::KNOWN_HEADERS, true);
        }, ARRAY_FILTER_USE_KEY);

        return new ImportSubscriberDto(
            email: $email,
            confirmed: filter_var($normalizedRow['confirmed'] ?? false, FILTER_VALIDATE_BOOLEAN),
            htmlEmail: filter_var($normalizedRow[self::HTML_EMAIL_HEADER] ?? false, FILTER_VALIDATE_BOOLEAN),
            disabled: filter_var($normalizedRow['disabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
            extraData: $normalizedRow[self::EXTRA_DATA_HEADER] ?? null,
            extraAttributes: $extraAttributes,
            foreignKey: $foreignKey ?? null,
        );
    }

    private function normalizeData(array $row): array
    {
        $normalizedRow = [];
        foreach ($row as $key => $value) {
            $name = strtolower((string)$key);
            $name = self::LEGACY_HEADERS[$name] ?? $name;
            if (isset($normalizedRow[$name]) && $name !== strtolower((string)$key)) {
                // the project name was given as well and wins over the legacy one
                continue;
            }
            $normalizedRow[$name] = is_string($value) ? trim($value) : $value;
        }

        return $normalizedRow;
    }
}
