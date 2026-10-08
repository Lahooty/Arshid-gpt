<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Authentication;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;
use RuntimeException;

final class PhoneNumberNormalizer
{
    public function normalize(string $phone, ?string $defaultRegion = null): PhoneNumberResult
    {
        $value = trim($phone);
        if ($value === '') {
            throw new RuntimeException('Phone number cannot be empty.');
        }

        $region = $defaultRegion !== null ? strtoupper(trim($defaultRegion)) : null;
        if ($region !== null && ! preg_match('/^[A-Z]{2}$/', $region)) {
            throw new RuntimeException('Phone region must be an ISO 3166-1 alpha-2 code.');
        }

        try {
            $util = PhoneNumberUtil::getInstance();
            $number = $util->parse($value, $region);
        } catch (NumberParseException $exception) {
            throw new RuntimeException('Invalid phone number.', 0, $exception);
        }

        if (! $util->isValidNumber($number)) {
            throw new RuntimeException('Invalid phone number for the supplied region.');
        }

        $countryCode = (string) $number->getCountryCode();
        $isoRegion = $util->getRegionCodeForNumber($number);
        if ($isoRegion === 'ZZ') {
            throw new RuntimeException('Phone number region could not be determined.');
        }

        return new PhoneNumberResult(
            e164: $util->format($number, PhoneNumberFormat::E164),
            countryCode: $countryCode,
            regionCode: $isoRegion,
        );
    }
}
