<?php

declare(strict_types=1);

namespace App\Domains\Destinations\Data;

/**
 * Sourced, country-level practical facts for City essentials.
 *
 * These are stable public facts (emergency numbers, sockets, driving side,
 * currency, languages), each carrying a named source. They fill destinations
 * that have no editorial essentials yet. City-specific tips stay editorial.
 *
 * @phpstan-type EssentialRow array{
 *     category: string,
 *     title: string,
 *     body: string,
 *     source_name: string,
 *     source_url: ?string
 * }
 */
final class CountryEssentialsCatalog
{
    private const EU_EMERGENCY = [
        'body' => 'Dial 112 for police, fire or ambulance. It works across the EU free of charge from any phone.',
        'source_name' => 'European Commission',
        'source_url' => 'https://commission.europa.eu/112_en',
    ];

    /**
     * @return list<EssentialRow>
     */
    public function forCountry(string $countryCode, string $currency, array $languages = []): array
    {
        $code = mb_strtoupper($countryCode);
        $profile = $this->profiles()[$code] ?? null;

        if ($profile === null) {
            return [];
        }

        $rows = [];
        $sortCategories = ['currency', 'emergency', 'transport', 'power', 'driving', 'language'];

        /* The pack owns both name and code so the card can never read
           "Euro (USD)" when the destination row fell back to a default. */
        $currencyCode = $profile['currency_code'] ?? $currency;
        $currencyName = $profile['currency_name'] ?? $currencyCode;
        $rows[] = [
            'category' => 'currency',
            'title' => 'Currency',
            'body' => sprintf(
                '%s (%s). Card and contactless payment are common in cities; keep a little cash for small stalls and markets where cards are refused.',
                $currencyName,
                $currencyCode,
            ),
            'source_name' => $profile['currency_source_name'],
            'source_url' => $profile['currency_source_url'],
        ];

        $rows[] = [
            'category' => 'emergency',
            'title' => 'Emergency numbers',
            'body' => $profile['emergency']['body'],
            'source_name' => $profile['emergency']['source_name'],
            'source_url' => $profile['emergency']['source_url'],
        ];

        $rows[] = [
            'category' => 'power',
            'title' => 'Power sockets',
            'body' => $profile['power']['body'],
            'source_name' => $profile['power']['source_name'],
            'source_url' => $profile['power']['source_url'],
        ];

        $rows[] = [
            'category' => 'driving',
            'title' => 'Driving side',
            'body' => $profile['driving']['body'],
            'source_name' => $profile['driving']['source_name'],
            'source_url' => $profile['driving']['source_url'],
        ];

        $languageBody = $this->languageBody($profile['languages'] ?? [], $languages);
        if ($languageBody !== null) {
            $rows[] = [
                'category' => 'language',
                'title' => 'Languages',
                'body' => $languageBody,
                'source_name' => $profile['language_source_name'] ?? 'CIA World Factbook',
                'source_url' => $profile['language_source_url'] ?? 'https://www.cia.gov/the-world-factbook/',
            ];
        }

        /* Keep a stable display order even if we add categories later. */
        usort($rows, function (array $a, array $b) use ($sortCategories): int {
            return array_search($a['category'], $sortCategories, true)
                <=> array_search($b['category'], $sortCategories, true);
        });

        return $rows;
    }

    public function supports(string $countryCode): bool
    {
        return isset($this->profiles()[mb_strtoupper($countryCode)]);
    }

    /**
     * @param  list<string>  $official
     * @param  list<string>  $destinationLanguages
     */
    private function languageBody(array $official, array $destinationLanguages): ?string
    {
        /* Prefer the country pack. Activation still seeds languages as ['en']
           for every new city, which would otherwise publish an English-only
           card for Reykjavík, Tokyo, and the rest. Destination languages are
           used only when the pack has nothing listed. */
        $codes = $official !== [] ? $official : $destinationLanguages;

        if ($codes === []) {
            return null;
        }

        $names = array_values(array_filter(array_map(
            fn (string $code): ?string => $this->languageName($code),
            $codes,
        )));

        if ($names === []) {
            return null;
        }

        $list = match (count($names)) {
            1 => $names[0],
            2 => $names[0].' and '.$names[1],
            default => implode(', ', array_slice($names, 0, -1)).' and '.$names[array_key_last($names)],
        };

        $sentence = "Widely used languages include {$list}.";

        /* The English caveat only makes sense where English is not already
           one of the listed languages. */
        if (in_array('English', $names, true)) {
            return $sentence;
        }

        return $sentence.' English is often understood in tourist areas, but it is not guaranteed outside them.';
    }

    private function languageName(string $code): ?string
    {
        return match (mb_strtolower($code)) {
            'en' => 'English',
            'fr' => 'French',
            'es' => 'Spanish',
            'de' => 'German',
            'it' => 'Italian',
            'pt' => 'Portuguese',
            'nl' => 'Dutch',
            'ja' => 'Japanese',
            'ko' => 'Korean',
            'zh' => 'Chinese',
            'ar' => 'Arabic',
            'tr' => 'Turkish',
            'th' => 'Thai',
            'cs' => 'Czech',
            'hu' => 'Hungarian',
            'el' => 'Greek',
            'pl' => 'Polish',
            'sv' => 'Swedish',
            'da' => 'Danish',
            'fi' => 'Finnish',
            'no' => 'Norwegian',
            'is' => 'Icelandic',
            'ga' => 'Irish',
            'af' => 'Afrikaans',
            'ms' => 'Malay',
            'ta' => 'Tamil',
            'ca' => 'Catalan',
            'he' => 'Hebrew',
            'hi' => 'Hindi',
            'id' => 'Indonesian',
            'vi' => 'Vietnamese',
            'uk' => 'Ukrainian',
            'ru' => 'Russian',
            'sw' => 'Swahili',
            'yo' => 'Yoruba',
            'ig' => 'Igbo',
            'ha' => 'Hausa',
            default => null,
        };
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function profiles(): array
    {
        $euPower = [
            'body' => 'Type C and F sockets, 230V. The same plug adapters work across most of mainland Europe.',
            'source_name' => 'IEC World Plugs',
            'source_url' => 'https://www.iec.ch/world-plugs',
        ];
        $rightDrive = [
            'body' => 'Traffic drives on the right. Look left first when crossing.',
            'source_name' => 'UNECE / national highway codes',
            'source_url' => 'https://unece.org/transport/road-traffic-safety',
        ];
        $leftDrive = [
            'body' => 'Traffic drives on the left. Look right first when crossing.',
            'source_name' => 'UNECE / national highway codes',
            'source_url' => 'https://unece.org/transport/road-traffic-safety',
        ];

        return [
            'GB' => [
                'currency_code' => 'GBP',
                'currency_name' => 'Pound sterling',
                'currency_source_name' => 'Bank of England',
                'currency_source_url' => 'https://www.bankofengland.co.uk/banknotes',
                'emergency' => [
                    'body' => 'Dial 999 for police, fire or ambulance. 112 also works. 111 is the non-emergency NHS health line.',
                    'source_name' => 'UK Government',
                    'source_url' => 'https://www.gov.uk/emergency-services',
                ],
                'power' => [
                    'body' => 'Type G three-pin sockets, 230V. Bring an adapter if you are coming from mainland Europe or North America.',
                    'source_name' => 'BSI standard BS 1363',
                    'source_url' => null,
                ],
                'driving' => $leftDrive,
                'languages' => ['en'],
            ],
            'IE' => [
                'currency_code' => 'EUR',
                'currency_name' => 'Euro',
                'currency_source_name' => 'European Central Bank',
                'currency_source_url' => 'https://www.ecb.europa.eu/euro',
                'emergency' => self::EU_EMERGENCY,
                'power' => [
                    'body' => 'Type G three-pin sockets, 230V. Same plugs as the United Kingdom.',
                    'source_name' => 'IEC World Plugs',
                    'source_url' => 'https://www.iec.ch/world-plugs',
                ],
                'driving' => $leftDrive,
                'languages' => ['en', 'ga'],
            ],
            'FR' => [
                'currency_code' => 'EUR',
                'currency_name' => 'Euro',
                'currency_source_name' => 'European Central Bank',
                'currency_source_url' => 'https://www.ecb.europa.eu/euro',
                'emergency' => self::EU_EMERGENCY,
                'power' => $euPower,
                'driving' => $rightDrive,
                'languages' => ['fr'],
            ],
            'ES' => [
                'currency_code' => 'EUR',
                'currency_name' => 'Euro',
                'currency_source_name' => 'European Central Bank',
                'currency_source_url' => 'https://www.ecb.europa.eu/euro',
                'emergency' => self::EU_EMERGENCY,
                'power' => $euPower,
                'driving' => $rightDrive,
                'languages' => ['es'],
            ],
            'PT' => [
                'currency_code' => 'EUR',
                'currency_name' => 'Euro',
                'currency_source_name' => 'Banco de Portugal',
                'currency_source_url' => 'https://www.bportugal.pt',
                'emergency' => self::EU_EMERGENCY,
                'power' => $euPower,
                'driving' => $rightDrive,
                'languages' => ['pt'],
            ],
            'IT' => [
                'currency_code' => 'EUR',
                'currency_name' => 'Euro',
                'currency_source_name' => 'European Central Bank',
                'currency_source_url' => 'https://www.ecb.europa.eu/euro',
                'emergency' => self::EU_EMERGENCY,
                'power' => [
                    'body' => 'Type F and Type L sockets, 230V. A universal EU adapter covers both.',
                    'source_name' => 'IEC World Plugs',
                    'source_url' => 'https://www.iec.ch/world-plugs',
                ],
                'driving' => $rightDrive,
                'languages' => ['it'],
            ],
            'DE' => [
                'currency_code' => 'EUR',
                'currency_name' => 'Euro',
                'currency_source_name' => 'European Central Bank',
                'currency_source_url' => 'https://www.ecb.europa.eu/euro',
                'emergency' => self::EU_EMERGENCY,
                'power' => $euPower,
                'driving' => $rightDrive,
                'languages' => ['de'],
            ],
            'NL' => [
                'currency_code' => 'EUR',
                'currency_name' => 'Euro',
                'currency_source_name' => 'European Central Bank',
                'currency_source_url' => 'https://www.ecb.europa.eu/euro',
                'emergency' => self::EU_EMERGENCY,
                'power' => $euPower,
                'driving' => $rightDrive,
                'languages' => ['nl'],
            ],
            'AT' => [
                'currency_code' => 'EUR',
                'currency_name' => 'Euro',
                'currency_source_name' => 'European Central Bank',
                'currency_source_url' => 'https://www.ecb.europa.eu/euro',
                'emergency' => self::EU_EMERGENCY,
                'power' => $euPower,
                'driving' => $rightDrive,
                'languages' => ['de'],
            ],
            'GR' => [
                'currency_code' => 'EUR',
                'currency_name' => 'Euro',
                'currency_source_name' => 'European Central Bank',
                'currency_source_url' => 'https://www.ecb.europa.eu/euro',
                'emergency' => self::EU_EMERGENCY,
                'power' => $euPower,
                'driving' => $rightDrive,
                'languages' => ['el'],
            ],
            'CZ' => [
                'currency_code' => 'CZK',
                'currency_name' => 'Czech koruna',
                'currency_source_name' => 'Czech National Bank',
                'currency_source_url' => 'https://www.cnb.cz/en/',
                'emergency' => self::EU_EMERGENCY,
                'power' => $euPower,
                'driving' => $rightDrive,
                'languages' => ['cs'],
            ],
            'HU' => [
                'currency_code' => 'HUF',
                'currency_name' => 'Hungarian forint',
                'currency_source_name' => 'Magyar Nemzeti Bank',
                'currency_source_url' => 'https://www.mnb.hu/en',
                'emergency' => self::EU_EMERGENCY,
                'power' => $euPower,
                'driving' => $rightDrive,
                'languages' => ['hu'],
            ],
            'IS' => [
                'currency_code' => 'ISK',
                'currency_name' => 'Icelandic króna',
                'currency_source_name' => 'Central Bank of Iceland',
                'currency_source_url' => 'https://www.cb.is/english/',
                'emergency' => [
                    'body' => 'Dial 112 for police, fire or ambulance.',
                    'source_name' => 'Icelandic police',
                    'source_url' => 'https://www.logreglan.is/english/',
                ],
                'power' => $euPower,
                'driving' => $rightDrive,
                'languages' => ['is'],
            ],
            'TR' => [
                'currency_code' => 'TRY',
                'currency_name' => 'Turkish lira',
                'currency_source_name' => 'Central Bank of the Republic of Türkiye',
                'currency_source_url' => 'https://www.tcmb.gov.tr',
                'emergency' => [
                    'body' => 'Dial 112 for ambulance, 110 for fire and 155 for police.',
                    'source_name' => 'Republic of Türkiye',
                    'source_url' => 'https://www.turkiye.gov.tr',
                ],
                'power' => $euPower,
                'driving' => $rightDrive,
                'languages' => ['tr'],
            ],
            'US' => [
                'currency_code' => 'USD',
                'currency_name' => 'US dollar',
                'currency_source_name' => 'US Federal Reserve',
                'currency_source_url' => 'https://www.federalreserve.gov',
                'emergency' => [
                    'body' => 'Dial 911 for police, fire or ambulance.',
                    'source_name' => 'US Government',
                    'source_url' => 'https://www.usa.gov/emergency',
                ],
                'power' => [
                    'body' => 'Type A and B sockets, 120V. European appliances usually need a voltage-compatible charger, not just a plug adapter.',
                    'source_name' => 'NEMA / IEC World Plugs',
                    'source_url' => 'https://www.iec.ch/world-plugs',
                ],
                'driving' => $rightDrive,
                'languages' => ['en'],
            ],
            'CA' => [
                'currency_code' => 'CAD',
                'currency_name' => 'Canadian dollar',
                'currency_source_name' => 'Bank of Canada',
                'currency_source_url' => 'https://www.bankofcanada.ca',
                'emergency' => [
                    'body' => 'Dial 911 for police, fire or ambulance.',
                    'source_name' => 'Government of Canada',
                    'source_url' => 'https://www.canada.ca/en/services/policing/emergencies.html',
                ],
                'power' => [
                    'body' => 'Type A and B sockets, 120V. Same plugs as the United States.',
                    'source_name' => 'IEC World Plugs',
                    'source_url' => 'https://www.iec.ch/world-plugs',
                ],
                'driving' => $rightDrive,
                'languages' => ['en', 'fr'],
            ],
            'MX' => [
                'currency_code' => 'MXN',
                'currency_name' => 'Mexican peso',
                'currency_source_name' => 'Banco de México',
                'currency_source_url' => 'https://www.banxico.org.mx',
                'emergency' => [
                    'body' => 'Dial 911 for police, fire or ambulance.',
                    'source_name' => 'Gobierno de México',
                    'source_url' => 'https://www.gob.mx',
                ],
                'power' => [
                    'body' => 'Type A and B sockets, 127V. Same plug shape as the United States; check charger voltage support.',
                    'source_name' => 'IEC World Plugs',
                    'source_url' => 'https://www.iec.ch/world-plugs',
                ],
                'driving' => $rightDrive,
                'languages' => ['es'],
            ],
            'BR' => [
                'currency_code' => 'BRL',
                'currency_name' => 'Brazilian real',
                'currency_source_name' => 'Banco Central do Brasil',
                'currency_source_url' => 'https://www.bcb.gov.br',
                'emergency' => [
                    'body' => 'Dial 190 for police, 193 for fire and 192 for ambulance.',
                    'source_name' => 'Governo do Brasil',
                    'source_url' => 'https://www.gov.br',
                ],
                'power' => [
                    'body' => 'Type N sockets are the national standard (Type C also appears), 127V or 220V depending on the region. Check the outlet rating before plugging in.',
                    'source_name' => 'IEC World Plugs',
                    'source_url' => 'https://www.iec.ch/world-plugs',
                ],
                'driving' => $rightDrive,
                'languages' => ['pt'],
            ],
            'AR' => [
                'currency_code' => 'ARS',
                'currency_name' => 'Argentine peso',
                'currency_source_name' => 'Banco Central de la República Argentina',
                'currency_source_url' => 'https://www.bcra.gob.ar',
                'emergency' => [
                    'body' => 'Dial 911 for police, fire or ambulance in most cities.',
                    'source_name' => 'Gobierno de Argentina',
                    'source_url' => 'https://www.argentina.gob.ar',
                ],
                'power' => [
                    'body' => 'Type C and I sockets, 220V.',
                    'source_name' => 'IEC World Plugs',
                    'source_url' => 'https://www.iec.ch/world-plugs',
                ],
                'driving' => $rightDrive,
                'languages' => ['es'],
            ],
            'JP' => [
                'currency_code' => 'JPY',
                'currency_name' => 'Japanese yen',
                'currency_source_name' => 'Bank of Japan',
                'currency_source_url' => 'https://www.boj.or.jp/en',
                'emergency' => [
                    'body' => 'Dial 110 for police and 119 for fire or ambulance.',
                    'source_name' => 'Japan National Police Agency',
                    'source_url' => 'https://www.npa.go.jp',
                ],
                'power' => [
                    'body' => 'Type A sockets, 100V. Most modern USB chargers handle this; older appliances may run slowly.',
                    'source_name' => 'IEC World Plugs',
                    'source_url' => 'https://www.iec.ch/world-plugs',
                ],
                'driving' => $leftDrive,
                'languages' => ['ja'],
            ],
            'KR' => [
                'currency_code' => 'KRW',
                'currency_name' => 'South Korean won',
                'currency_source_name' => 'Bank of Korea',
                'currency_source_url' => 'https://www.bok.or.kr/eng',
                'emergency' => [
                    'body' => 'Dial 112 for police and 119 for fire or ambulance.',
                    'source_name' => 'Korean National Police Agency',
                    'source_url' => 'https://www.police.go.kr',
                ],
                'power' => [
                    'body' => 'Type C and F sockets, 220V.',
                    'source_name' => 'IEC World Plugs',
                    'source_url' => 'https://www.iec.ch/world-plugs',
                ],
                'driving' => $rightDrive,
                'languages' => ['ko'],
            ],
            'CN' => [
                'currency_code' => 'CNY',
                'currency_name' => 'Chinese yuan',
                'currency_source_name' => 'People\'s Bank of China',
                'currency_source_url' => 'http://www.pbc.gov.cn',
                'emergency' => [
                    'body' => 'Dial 110 for police, 119 for fire and 120 for ambulance.',
                    'source_name' => 'China emergency services',
                    'source_url' => null,
                ],
                'power' => [
                    'body' => 'Type A, C and I sockets, 220V.',
                    'source_name' => 'IEC World Plugs',
                    'source_url' => 'https://www.iec.ch/world-plugs',
                ],
                'driving' => $rightDrive,
                'languages' => ['zh'],
            ],
            'HK' => [
                'currency_code' => 'HKD',
                'currency_name' => 'Hong Kong dollar',
                'currency_source_name' => 'Hong Kong Monetary Authority',
                'currency_source_url' => 'https://www.hkma.gov.hk',
                'emergency' => [
                    'body' => 'Dial 999 for police, fire or ambulance.',
                    'source_name' => 'Hong Kong Police Force',
                    'source_url' => 'https://www.police.gov.hk',
                ],
                'power' => [
                    'body' => 'Type G three-pin sockets, 220V. Same plug shape as the United Kingdom.',
                    'source_name' => 'IEC World Plugs',
                    'source_url' => 'https://www.iec.ch/world-plugs',
                ],
                'driving' => $leftDrive,
                'languages' => ['zh', 'en'],
            ],
            'SG' => [
                'currency_code' => 'SGD',
                'currency_name' => 'Singapore dollar',
                'currency_source_name' => 'Monetary Authority of Singapore',
                'currency_source_url' => 'https://www.mas.gov.sg',
                'emergency' => [
                    'body' => 'Dial 999 for police and 995 for fire or ambulance.',
                    'source_name' => 'Singapore Police Force',
                    'source_url' => 'https://www.police.gov.sg',
                ],
                'power' => [
                    'body' => 'Type G three-pin sockets, 230V. Same plug shape as the United Kingdom.',
                    'source_name' => 'IEC World Plugs',
                    'source_url' => 'https://www.iec.ch/world-plugs',
                ],
                'driving' => $leftDrive,
                'languages' => ['en', 'ms', 'zh', 'ta'],
            ],
            'TH' => [
                'currency_code' => 'THB',
                'currency_name' => 'Thai baht',
                'currency_source_name' => 'Bank of Thailand',
                'currency_source_url' => 'https://www.bot.or.th',
                'emergency' => [
                    'body' => 'Dial 191 for police, 199 for fire and 1669 for medical emergencies.',
                    'source_name' => 'Tourism Authority of Thailand',
                    'source_url' => 'https://www.tourismthailand.org',
                ],
                'power' => [
                    'body' => 'Type A, B and C sockets, 220V. A universal adapter is the practical choice.',
                    'source_name' => 'IEC World Plugs',
                    'source_url' => 'https://www.iec.ch/world-plugs',
                ],
                'driving' => $leftDrive,
                'languages' => ['th'],
            ],
            'AE' => [
                'currency_code' => 'AED',
                'currency_name' => 'UAE dirham',
                'currency_source_name' => 'Central Bank of the UAE',
                'currency_source_url' => 'https://www.centralbank.ae',
                'emergency' => [
                    'body' => 'Dial 999 for police, 997 for fire and 998 for ambulance.',
                    'source_name' => 'UAE Government',
                    'source_url' => 'https://u.ae/en/information-and-services/justice-safety-and-the-law/handling-emergencies',
                ],
                'power' => [
                    'body' => 'Type G three-pin sockets, 230V. Same plug shape as the United Kingdom.',
                    'source_name' => 'IEC World Plugs',
                    'source_url' => 'https://www.iec.ch/world-plugs',
                ],
                'driving' => $rightDrive,
                'languages' => ['ar', 'en'],
            ],
            'AU' => [
                'currency_code' => 'AUD',
                'currency_name' => 'Australian dollar',
                'currency_source_name' => 'Reserve Bank of Australia',
                'currency_source_url' => 'https://www.rba.gov.au',
                'emergency' => [
                    'body' => 'Dial 000 for police, fire or ambulance. 112 also works from mobile phones.',
                    'source_name' => 'Australian Government',
                    'source_url' => 'https://www.australia.gov.au/information-and-services/public-safety-and-law/emergency-services',
                ],
                'power' => [
                    'body' => 'Type I sockets, 230V. Bring an Australia/New Zealand adapter.',
                    'source_name' => 'IEC World Plugs',
                    'source_url' => 'https://www.iec.ch/world-plugs',
                ],
                'driving' => $leftDrive,
                'languages' => ['en'],
            ],
            'NZ' => [
                'currency_code' => 'NZD',
                'currency_name' => 'New Zealand dollar',
                'currency_source_name' => 'Reserve Bank of New Zealand',
                'currency_source_url' => 'https://www.rbnz.govt.nz',
                'emergency' => [
                    'body' => 'Dial 111 for police, fire or ambulance.',
                    'source_name' => 'New Zealand Police',
                    'source_url' => 'https://www.police.govt.nz',
                ],
                'power' => [
                    'body' => 'Type I sockets, 230V. Same plugs as Australia.',
                    'source_name' => 'IEC World Plugs',
                    'source_url' => 'https://www.iec.ch/world-plugs',
                ],
                'driving' => $leftDrive,
                'languages' => ['en'],
            ],
            'ZA' => [
                'currency_code' => 'ZAR',
                'currency_name' => 'South African rand',
                'currency_source_name' => 'South African Reserve Bank',
                'currency_source_url' => 'https://www.resbank.co.za',
                'emergency' => [
                    'body' => 'Dial 10111 for police and 10177 for ambulance. 112 works from mobile phones.',
                    'source_name' => 'South African Police Service',
                    'source_url' => 'https://www.saps.gov.za',
                ],
                'power' => [
                    'body' => 'Type M (and sometimes Type C/N) sockets, 230V. Bring a South Africa adapter.',
                    'source_name' => 'IEC World Plugs',
                    'source_url' => 'https://www.iec.ch/world-plugs',
                ],
                'driving' => $leftDrive,
                'languages' => ['en', 'af'],
            ],
            'EG' => [
                'currency_code' => 'EGP',
                'currency_name' => 'Egyptian pound',
                'currency_source_name' => 'Central Bank of Egypt',
                'currency_source_url' => 'https://www.cbe.org.eg',
                'emergency' => [
                    'body' => 'Dial 122 for police, 180 for fire and 123 for ambulance.',
                    'source_name' => 'Egyptian Ministry of Interior',
                    'source_url' => null,
                ],
                'power' => [
                    'body' => 'Type C and F sockets, 220V.',
                    'source_name' => 'IEC World Plugs',
                    'source_url' => 'https://www.iec.ch/world-plugs',
                ],
                'driving' => $rightDrive,
                'languages' => ['ar'],
            ],
            'MA' => [
                'currency_code' => 'MAD',
                'currency_name' => 'Moroccan dirham',
                'currency_source_name' => 'Bank Al-Maghrib',
                'currency_source_url' => 'https://www.bkam.ma',
                'emergency' => [
                    'body' => 'Dial 190 for police, 15 for fire and 150 for ambulance.',
                    'source_name' => 'Moroccan Government',
                    'source_url' => null,
                ],
                'power' => [
                    'body' => 'Type C and E sockets, 220V.',
                    'source_name' => 'IEC World Plugs',
                    'source_url' => 'https://www.iec.ch/world-plugs',
                ],
                'driving' => $rightDrive,
                'languages' => ['ar', 'fr'],
            ],
            'NG' => [
                'currency_code' => 'NGN',
                'currency_name' => 'Nigerian naira',
                'currency_source_name' => 'Central Bank of Nigeria',
                'currency_source_url' => 'https://www.cbn.gov.ng',
                'emergency' => [
                    'body' => 'Dial 112 or 199 for emergency services. Response quality varies by city; also store a local contact when you can.',
                    'source_name' => 'Nigeria National Emergency Number',
                    'source_url' => null,
                ],
                'power' => [
                    'body' => 'Type D and G sockets, 230V. Power cuts are common; a power bank is useful.',
                    'source_name' => 'IEC World Plugs',
                    'source_url' => 'https://www.iec.ch/world-plugs',
                ],
                'driving' => $rightDrive,
                'languages' => ['en'],
            ],
            'IN' => [
                'currency_code' => 'INR',
                'currency_name' => 'Indian rupee',
                'currency_source_name' => 'Reserve Bank of India',
                'currency_source_url' => 'https://www.rbi.org.in',
                'emergency' => [
                    'body' => 'Dial 112 for the national emergency number. 100 (police), 101 (fire) and 102 (ambulance) also work in many areas.',
                    'source_name' => 'Government of India',
                    'source_url' => 'https://www.india.gov.in',
                ],
                'power' => [
                    'body' => 'Type C, D and M sockets, 230V. A universal adapter is the practical choice.',
                    'source_name' => 'IEC World Plugs',
                    'source_url' => 'https://www.iec.ch/world-plugs',
                ],
                'driving' => $leftDrive,
                'languages' => ['hi', 'en'],
            ],
        ];
    }
}
