<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Deterministic offline geocoder for Belarusian addresses.
 *
 * The platform does not send users' home addresses to third-party geocoding
 * services. This resolver recognises the country's main cities, region names
 * and the demo street addresses used by the project, and falls back to the
 * settlement centre for other streets. Coordinates are always tied to the
 * address the user actually entered instead of the device's current GPS
 * position or a stored profile address.
 */
final class AddressGeocodingService
{
    /**
     * @var array<string, array{pattern:string, region:string, lat:float, lon:float}>
     */
    private const CITIES = [
        'минск' => ['pattern' => '/\bминск(?:е|а|у)?\b/u', 'region' => 'MINSK_CITY', 'lat' => 53.9023, 'lon' => 27.5619],
        'брест' => ['pattern' => '/\bбрест(?:е|а|у)?\b/u', 'region' => 'BREST', 'lat' => 52.0976, 'lon' => 23.7341],
        'витебск' => ['pattern' => '/\bвитебск(?:е|а|у)?\b/u', 'region' => 'VITEBSK', 'lat' => 55.1904, 'lon' => 30.2049],
        'гомель' => ['pattern' => '/\bгомел[ьеяю]\b/u', 'region' => 'GOMEL', 'lat' => 52.4345, 'lon' => 30.9754],
        'гродно' => ['pattern' => '/\bгродно\b/u', 'region' => 'GRODNO', 'lat' => 53.6667, 'lon' => 23.8167],
        'могилев' => ['pattern' => '/\bмогилев(?:е|а|у)?\b/u', 'region' => 'MOGILEV', 'lat' => 53.9006, 'lon' => 30.3319],
        'борисов' => ['pattern' => '/\bборисов(?:е|а|у)?\b/u', 'region' => 'MINSK_OBLAST', 'lat' => 54.2279, 'lon' => 28.5050],
        'солигорск' => ['pattern' => '/\bсолигорск(?:е|а|у)?\b/u', 'region' => 'MINSK_OBLAST', 'lat' => 52.7900, 'lon' => 27.5400],
        'барановичи' => ['pattern' => '/\bбаранович(?:и|ах|ей)\b/u', 'region' => 'BREST', 'lat' => 53.1327, 'lon' => 26.0139],
        'бобруйск' => ['pattern' => '/\bбобруйск(?:е|а|у)?\b/u', 'region' => 'MOGILEV', 'lat' => 53.1384, 'lon' => 29.2214],
        'пинск' => ['pattern' => '/\bпинск(?:е|а|у)?\b/u', 'region' => 'BREST', 'lat' => 52.1145, 'lon' => 26.0956],
        'орша' => ['pattern' => '/\bорш(?:а|е|у)\b/u', 'region' => 'VITEBSK', 'lat' => 54.5081, 'lon' => 30.4266],
        'полоцк' => ['pattern' => '/\bполоцк(?:е|а|у)?\b/u', 'region' => 'VITEBSK', 'lat' => 55.4857, 'lon' => 28.7856],
        'новополоцк' => ['pattern' => '/\bновополоцк(?:е|а|у)?\b/u', 'region' => 'VITEBSK', 'lat' => 55.5318, 'lon' => 28.6479],
        'молодечно' => ['pattern' => '/\bмолодечно\b/u', 'region' => 'MINSK_OBLAST', 'lat' => 54.3167, 'lon' => 26.8500],
        'лида' => ['pattern' => '/\bлид(?:а|е|у)\b/u', 'region' => 'GRODNO', 'lat' => 53.8833, 'lon' => 25.3000],
        'мозырь' => ['pattern' => '/\bмозыр[ьея]\b/u', 'region' => 'GOMEL', 'lat' => 52.0495, 'lon' => 29.2456],
        'жлобин' => ['pattern' => '/\bжлобин(?:е|а|у)?\b/u', 'region' => 'GOMEL', 'lat' => 52.8926, 'lon' => 30.0240],
        'речица' => ['pattern' => '/\bречиц(?:а|е|у)\b/u', 'region' => 'GOMEL', 'lat' => 52.3639, 'lon' => 30.3945],
        'светлогорск' => ['pattern' => '/\bсветлогорск(?:е|а|у)?\b/u', 'region' => 'GOMEL', 'lat' => 52.6329, 'lon' => 29.7389],
        'кобрин' => ['pattern' => '/\bкобрин(?:е|а|у)?\b/u', 'region' => 'BREST', 'lat' => 52.2138, 'lon' => 24.3564],
        'слуцк' => ['pattern' => '/\bслуцк(?:е|а|у)?\b/u', 'region' => 'MINSK_OBLAST', 'lat' => 53.0274, 'lon' => 27.5536],
        'жодино' => ['pattern' => '/\bжодино\b/u', 'region' => 'MINSK_OBLAST', 'lat' => 54.0994, 'lon' => 28.3400],
    ];

    /**
     * Known streets from the demo data set. Keys are city keys from CITIES.
     *
     * @var array<string, array<string, array{0:float, 1:float}>>
     */
    private const STREETS = [
        'минск' => [
            'независимост' => [53.9168, 27.5862],
            'немиг' => [53.9045, 27.5600],
            'калиновск' => [53.9333, 27.6167],
            'кабушкин' => [53.8667, 27.6333],
            'притыцк' => [53.9000, 27.4833],
            'дзержинск' => [53.8833, 27.5333],
            'чкалов' => [53.8667, 27.5667],
            'есенин' => [53.8667, 27.4500],
            'партизанск' => [53.8667, 27.6667],
            'богданович' => [53.9300, 27.5700],
            'кальварийск' => [53.9100, 27.5300],
            'якуба колас' => [53.9210, 27.5880],
            'сурганов' => [53.9250, 27.5920],
        ],
        'брест' => [
            'советск' => [52.0976, 23.7341],
            'гогол' => [52.0930, 23.7100],
            'московск' => [52.1020, 23.7500],
        ],
        'витебск' => [
            'фрунзе' => [55.1904, 30.2049],
            'ленина' => [55.1900, 30.2000],
        ],
        'гомель' => [
            'ленина' => [52.4345, 30.9754],
            'советск' => [52.4350, 30.9800],
            'барыкин' => [52.4210, 30.9600],
        ],
        'гродно' => [
            'кирова' => [53.6667, 23.8167],
            'ожешко' => [53.6800, 23.8300],
        ],
        'могилев' => [
            'первомайск' => [53.9006, 30.3319],
            'мира' => [53.9050, 30.3400],
        ],
        'борисов' => [
            'чапаева' => [54.2279, 28.5050],
            'гагарина' => [54.2280, 28.5050],
        ],
        'солигорск' => [
            'молодеж' => [52.7900, 27.5400],
        ],
    ];

    /**
     * @var array<string, string>
     */
    private const REGION_PATTERNS = [
        '/\bминская область\b/u' => 'MINSK_OBLAST',
        '/\bбрестская область\b/u' => 'BREST',
        '/\bвитебская область\b/u' => 'VITEBSK',
        '/\bгомельская область\b/u' => 'GOMEL',
        '/\bгродненская область\b/u' => 'GRODNO',
        '/\bмогилевская область\b/u' => 'MOGILEV',
    ];

    /**
     * Resolve a free-form address into coordinates and a region code.
     *
     * @return array{region_code:string, latitude:float, longitude:float, confidence:string}|null
     */
    public static function resolve(?string $address): ?array
    {
        $normalized = self::normalize((string)$address);
        if ($normalized === '') {
            return null;
        }

        $cityKey = null;
        foreach (self::CITIES as $key => $city) {
            if (preg_match($city['pattern'], $normalized) === 1) {
                $cityKey = $key;
                break;
            }
        }

        if ($cityKey !== null) {
            $city = self::CITIES[$cityKey];
            $street = self::matchStreet($cityKey, $normalized);
            if ($street !== null) {
                return [
                    'region_code' => $city['region'],
                    'latitude' => $street[0],
                    'longitude' => $street[1],
                    'confidence' => 'exact',
                ];
            }

            return [
                'region_code' => $city['region'],
                'latitude' => $city['lat'],
                'longitude' => $city['lon'],
                'confidence' => 'city',
            ];
        }

        // Addresses that omit the city but contain a unique known street.
        $streetMatches = [];
        foreach (self::STREETS as $key => $streets) {
            $street = self::matchStreet($key, $normalized);
            if ($street !== null) {
                $streetMatches[] = [
                    'region_code' => self::CITIES[$key]['region'],
                    'latitude' => $street[0],
                    'longitude' => $street[1],
                    'confidence' => 'exact',
                ];
            }
        }
        if (count($streetMatches) === 1) {
            return $streetMatches[0];
        }

        foreach (self::REGION_PATTERNS as $pattern => $regionCode) {
            if (preg_match($pattern, $normalized) === 1) {
                $center = RegionService::center($regionCode);
                return [
                    'region_code' => $regionCode,
                    'latitude' => $center['lat'],
                    'longitude' => $center['lon'],
                    'confidence' => 'region',
                ];
            }
        }

        return null;
    }

    private static function normalize(string $address): string
    {
        $text = mb_strtolower(trim($address), 'UTF-8');
        $text = str_replace('ё', 'е', $text);
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        return trim($text);
    }

    /**
     * @return array{0:float, 1:float}|null
     */
    private static function matchStreet(string $cityKey, string $normalizedAddress): ?array
    {
        if (!isset(self::STREETS[$cityKey])) {
            return null;
        }
        foreach (self::STREETS[$cityKey] as $street => $coords) {
            if (mb_strpos($normalizedAddress, $street) !== false) {
                return $coords;
            }
        }
        return null;
    }
}
