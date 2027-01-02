<?php

/**
 * This file is part of Galette Stripe plugin (https://galette-plugins.github.io/plugin-stripe).
 * SPDX-FileCopyrightText: Copyright © 2021-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteStripe;

use Analog\Analog;
use Galette\Core\AuthThrottle;
use Galette\Core\Db;
use Galette\Core\History;
use Galette\Core\Login;
use Galette\Core\Preferences;
use Galette\Entity\ContributionsTypes;
use Stripe\StripeClient;

/**
 * Preferences for stripe
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 * @author Mathieu PELLEGRIN <dev@pingveno.net>
 * @author manuelh78 <manuelh78dev@ik.me>
 * @author Guillaume AGNIERAY <dev@agnieray.net>
 */

class Stripe
{
    public const string TABLE = 'preferences';
    //Stripe does not charge more than 8 digits, in the smallest unit of the currency
    public const int MAX_UNIT_AMOUNT = 99999999;

    /** Core preferences holding secrets: Galette stores them encrypted */
    public const string PREF_PRIVKEY = 'pref_stripe_privkey';
    public const string PREF_WEBHOOK_SECRET = 'pref_stripe_webhook_secret';

    /** @var array<int, array<string,mixed>> */
    private array $prices;
    private ?string $pubkey;
    private ?string $privkey;
    private ?string $webhook_secret;
    private ?string $country;
    private ?string $currency;
    /** @var array<int, string> */
    private array $inactives;

    private bool $loaded;
    private bool $amounts_loaded = false;

    /**
     * Default constructor
     *
     * @param Db          $zdb         Database instance
     * @param Preferences $preferences Preferences
     */
    public function __construct(private readonly Db $zdb, private readonly Preferences $preferences)
    {
        $this->loaded = false;
        $this->prices = [];
        $this->inactives = [];
        $this->pubkey = null;
        $this->privkey = null;
        $this->webhook_secret = null;
        //installation defaults
        $this->country = 'FR';
        $this->currency = 'eur';
        $this->load();
    }

    /**
     * Load preferences form the database and amounts from core contributions types
     */
    public function load(): void
    {
        try {
            $results = $this->zdb->selectAll(STRIPE_PREFIX . self::TABLE);

            /** @var \ArrayObject<string, mixed> $row */
            foreach ($results as $row) {
                switch ($row->nom_pref) {
                    case 'stripe_pubkey':
                        $this->pubkey = $row->val_pref;
                        break;
                    case 'stripe_country':
                        $this->country = $row->val_pref;
                        break;
                    case 'stripe_currency':
                        $this->currency = $row->val_pref;
                        break;
                    case 'stripe_inactives':
                        $this->inactives = explode(',', $row->val_pref);
                        break;
                    default:
                        //we've got a preference not intended
                        Analog::log(
                            '[' . static::class . '] unknown preference `'
                            . $row->nom_pref . '` in the database.',
                            Analog::WARNING
                        );
                }
            }
            $this->privkey = (string)$this->preferences->getPluginValue(self::PREF_PRIVKEY);
            $this->webhook_secret = (string)$this->preferences->getPluginValue(self::PREF_WEBHOOK_SECRET);
            $this->loaded = true;
            $this->loadContributionsTypes();
        } catch (\Exception $e) {
            Analog::log(
                '[' . static::class . '] Cannot load stripe settings |'
                . $e->getMessage(),
                Analog::ERROR
            );
            //consider plugin is not loaded when missing the main settings
            $this->loaded = false;
        }
    }

    /**
     * Load amounts from core contributions types
     */
    private function loadContributionsTypes(): void
    {
        try {
            $ct = new ContributionsTypes($this->zdb);
            $this->prices = $ct->getCompleteList();
            //amounts should be loaded here
            $this->amounts_loaded = true;
        } catch (\Exception $e) {
            Analog::log(
                '[' . static::class . '] Cannot load amounts from core contributions types'
                . '` | ' . $e->getMessage(),
                Analog::ERROR
            );
            //amounts are not loaded at this point
            $this->amounts_loaded = false;
        }
    }

    /**
     * Store values in the database
     *
     * @param Login $login Logged in user
     */
    public function store(Login $login): bool
    {
        if (!$this->storeSecrets($login)) {
            return false;
        }

        try {
            //store stripe pubkey
            $values = [
                'nom_pref' => 'stripe_pubkey',
                'val_pref' => $this->pubkey
            ];
            $update = $this->zdb->update(STRIPE_PREFIX . self::TABLE);
            $update->set($values)
                ->where(
                    [
                        'nom_pref' => 'stripe_pubkey'
                    ]
                );

            $this->zdb->execute($update);

            //store stripe country
            $values = [
                'nom_pref' => 'stripe_country',
                'val_pref' => $this->country
            ];
            $update = $this->zdb->update(STRIPE_PREFIX . self::TABLE);
            $update->set($values)
                ->where(
                    [
                        'nom_pref' => 'stripe_country'
                    ]
                );

            $this->zdb->execute($update);

            //store stripe currency
            $values = [
                'nom_pref' => 'stripe_currency',
                'val_pref' => $this->currency
            ];
            $update = $this->zdb->update(STRIPE_PREFIX . self::TABLE);
            $update->set($values)
                ->where(
                    [
                        'nom_pref' => 'stripe_currency'
                    ]
                );

            $this->zdb->execute($update);

            //store inactives
            $values = [
                'nom_pref' => 'stripe_inactives',
                'val_pref' => implode(',', $this->inactives)
            ];
            $update = $this->zdb->update(STRIPE_PREFIX . self::TABLE);
            $update->set($values)
                ->where(
                    [
                        'nom_pref' => 'stripe_inactives'
                    ]
                );

            $this->zdb->execute($update);

            Analog::log(
                '[' . static::class
                . '] Stripe settings were sucessfully stored',
                Analog::DEBUG
            );

            return true;
        } catch (\Exception $e) {
            Analog::log(
                '[' . static::class . '] Cannot store stripe settings'
                . '` | ' . $e->getMessage(),
                Analog::ERROR
            );
            return false;
        }
    }

    /**
     * Get an amount in the smallest unit of the currency, as Stripe expects it
     *
     * @param string $amount   Amount of payment
     * @param string $currency Currency used
     *
     * @return ?int Null if the amount cannot be charged
     */
    public function getUnitAmount(string $amount, string $currency): ?int
    {
        //19.99 * 100 is 1998.9999999999998
        $unit_amount = $this->isZeroDecimal($currency) ? round((float)$amount) : round((float)$amount * 100);
        if (!is_finite($unit_amount) || abs($unit_amount) > self::MAX_UNIT_AMOUNT) {
            return null;
        }
        return (int)$unit_amount;
    }

    /**
     * Store secrets that changed in core preferences, that encrypt them
     *
     * One that cannot be decrypted is loaded as empty: it is left as it is
     * stored, unless a new one has been set.
     *
     * @param Login $login Logged in user
     */
    private function storeSecrets(Login $login): bool
    {
        $secrets = array_filter(
            [
                self::PREF_PRIVKEY => (string)$this->privkey,
                self::PREF_WEBHOOK_SECRET => (string)$this->webhook_secret
            ],
            fn(string $value, string $name): bool => $value !== (string)$this->preferences->getPluginValue($name),
            ARRAY_FILTER_USE_BOTH
        );

        return $secrets === [] || $this->preferences->setValues($secrets, $login);
    }

    /**
     * Stripe Checkout
     *
     * @param array<string, mixed> $metadata Array of metadata to transmit with payment
     * @param string               $amount   Amount of payment
     * @param string               $currency Currency used
     * @return                     array<string,mixed>|bool
     */
    public function checkout(array $metadata, string $amount, string $currency): array|bool
    {
        try {
            $stripe = new StripeClient($this->getPrivKey());
            $checkout_amount = $this->getUnitAmount($amount, $currency);
            if ($checkout_amount === null) {
                throw new \UnexpectedValueException('Amount is out of bounds');
            }
            $session = $stripe->checkout->sessions->create([
                'success_url' => $this->preferences->getURL() . '/plugins/stripe/success?session_id={CHECKOUT_SESSION_ID}',
                'cancel_url' => $this->preferences->getURL() . '/plugins/stripe/cancel',
                'line_items' => [
                    [
                        'price_data' => [
                            'currency' => $this->getCurrency(),
                            'product_data' => [
                                'name' => $metadata['item_name']
                            ],
                            'unit_amount' => $checkout_amount
                        ],
                        'quantity' => 1
                    ],
                ],
                'mode' => 'payment',
                'payment_intent_data' => [
                    'description' => $metadata['item_name'],
                    'metadata' => $metadata,
                ],
                'ui_mode' => 'hosted_page'
            ]);
            $contents = json_encode($session);

            return json_decode($contents, associative: true);
        } catch (\Exception $e) {
            Analog::log(
                '[' . static::class . '] Cannot create Stripe checkout'
                . '` | ' . $e->getMessage(),
                Analog::ERROR
            );
            return false;
        }
    }

    /**
     * Get Stripe public key
     */
    public function getPubKey(): ?string
    {
        return $this->pubkey;
    }

    /**
     * Get Stripe private key
     */
    public function getPrivKey(): ?string
    {
        return $this->privkey;
    }

    /**
     * Get Stripe webhook secret
     */
    public function getWebhookSecret(): ?string
    {
        return $this->webhook_secret;
    }

    /**
     * Get Stripe country
     */
    public function getCountry(): ?string
    {
        return $this->country;
    }

    /**
     * Get Stripe currency
     */
    public function getCurrency(): ?string
    {
        return $this->currency;
    }

    /**
     * Get loaded and active amounts
     *
     * @param Login $login Login instance
     *
     * @return array<int, array<string,mixed>>
     */
    public function getAmounts(Login $login): array
    {
        $prices = [];
        foreach ($this->prices as $k => $v) {
            $amount = $this->isZeroDecimal($this->getCurrency()) ? round((float)$v['amount']) : $v['amount'];
            if (!$this->isInactive($k) && $amount > 0) {
                if ($login->isLogged() || $v['extra'] == ContributionsTypes::DONATION_TYPE) {
                    $prices[$k] = $v;
                }
            }
        }
        return $prices;
    }

    /**
     * Get loaded amounts
     *
     * @return array<int, array<string,mixed>>
     */
    public function getAllAmounts(): array
    {
        return $this->prices;
    }

    /**
     * Get all countries
     *
     * @return array<string, mixed>
     */
    public function getAllCountries(): array
    {
        // Countries names are voluntarily not translatable.
        $countries = [
            "AE" => "United Arab Emirates",
            "AT" => "Austria",
            "AU" => "Australia",
            "BE" => "Belgium",
            "BG" => "Bulgaria",
            "BR" => "Brazil",
            "CA" => "Canada",
            "CH" => "Switzerland",
            "CY" => "Cyprus",
            "CZ" => "Czech Republic",
            "DE" => "Germany",
            "DK" => "Denmark",
            "EE" => "Estonia",
            "ES" => "Spain",
            "FI" => "Finland",
            "FR" => "France",
            "GB" => "United Kingdom",
            "GI" => "Gibraltar",
            "GR" => "Greece",
            "HK" => "Hong Kong SAR China",
            "HR" => "Croatia",
            "HU" => "Hungary",
            "IE" => "Ireland",
            "IT" => "Italy",
            "JP" => "Japan",
            "LI" => "Liechtenstein",
            "LT" => "Lithuania",
            "LU" => "Luxembourg",
            "LV" => "Latvia",
            "MT" => "Malta",
            "MX" => "Mexico",
            "MY" => "Malaysia",
            "NL" => "Netherlands",
            "NO" => "Norway",
            "NZ" => "New Zealand",
            "PL" => "Poland",
            "PT" => "Portugal",
            "RO" => "Romania",
            "SE" => "Sweden",
            "SG" => "Singapore",
            "SI" => "Slovenia",
            "SK" => "Slovakia",
            "TH" => "Thailand",
            "US" => "United States"
        ];

        asort($countries);
        return $countries;
    }

    /**
     * Get all currencies
     *
     * @param string $country Stripe country
     *
     * @return array<string, string>
     */
    public function getAllCurrencies(string $country): array
    {
        // Currencies names are voluntarily not translatable.
        $allCurrencies = [
            "aed" => "AED - United Arab Emirates Dirham",
            "afn" => "AFN - Afghan Afghani",
            "all" => "ALL - Albanian Lek",
            "amd" => "AMD - Armenian Dram",
            "ang" => "ANG - Netherlands Antillean Guilder",
            "aoa" => "AOA - Angolan Kwanza",
            "ars" => "ARS - Argentine Peso",
            "aud" => "AUD - Australian Dollar",
            "awg" => "AWG - Aruban Florin",
            "azn" => "AZN - Azerbaijani Manat",
            "bam" => "BAM - Bosnia and Herzegovina Convertible Mark",
            "bbd" => "BBD - Barbadian Dollar",
            "bdt" => "BDT - Bangladeshi Taka",
            "bgn" => "BGN - Bulgarian Lev",
            "bhd" => "BHD - Bahraini Dinar",
            "bif" => "BIF - Burundian Franc",
            "bmd" => "BMD - Bermudian Dollar",
            "bnd" => "BND - Brunei Dollar",
            "bob" => "BOB - Bolivian Boliviano",
            "brl" => "BRL - Brazilian Real",
            "bsd" => "BSD - Bahamian Dollar",
            "bwp" => "BWP - Botswana Pula",
            "byn" => "BYN - Belarusian Ruble",
            "bzd" => "BZD - Belize Dollar",
            "cad" => "CAD - Canadian Dollar",
            "cdf" => "CDF - Congolese Franc",
            "chf" => "CHF - Swiss Franc",
            "clp" => "CLP - Chilean Peso",
            "cny" => "CNY - Chinese Yuan",
            "cop" => "COP - Colombian Peso",
            "crc" => "CRC - Costa Rican Colón",
            "cve" => "CVE - Cape Verdean Escudo",
            "czk" => "CZK - Czech Koruna",
            "djf" => "DJF - Djiboutian Franc",
            "dkk" => "DKK - Danish Krone",
            "dop" => "DOP - Dominican Peso",
            "dzd" => "DZD - Algerian Dinar",
            "egp" => "EGP - Egyptian Pound",
            "etb" => "ETB - Ethiopian Birr",
            "eur" => "EUR - Euro",
            "fjd" => "FJD - Fijian Dollar",
            "fkp" => "FKP - Falkland Islands Pound",
            "gbp" => "GBP - British Pound Sterling",
            "gel" => "GEL - Georgian Lari",
            "gip" => "GIP - Gibraltar Pound",
            "gmd" => "GMD - Gambian Dalasi",
            "gnf" => "GNF - Guinean Franc",
            "gtq" => "GTQ - Guatemalan Quetzal",
            "gyd" => "GYD - Guyanese Dollar",
            "hkd" => "HKD - Hong Kong Dollar",
            "hnl" => "HNL - Honduran Lempira",
            "htg" => "HTG - Haitian Gourde",
            "huf" => "HUF - Hungarian Forint",
            "idr" => "IDR - Indonesian Rupiah",
            "ils" => "ILS - Israeli New Shekel",
            "inr" => "INR - Indian Rupee",
            "isk" => "ISK - Icelandic Króna",
            "jmd" => "JMD - Jamaican Dollar",
            "jod" => "JOD - Jordanian Dinar",
            "jpy" => "JPY - Japanese Yen",
            "kes" => "KES - Kenyan Shilling",
            "kgs" => "KGS - Kyrgyzstani Som",
            "khr" => "KHR - Cambodian Riel",
            "kmf" => "KMF - Comorian Franc",
            "krw" => "KRW - South Korean Won",
            "kwd" => "KWD - Kuwaiti Dinar",
            "kyd" => "KYD - Cayman Islands Dollar",
            "kzt" => "KZT - Kazakhstani Tenge",
            "lak" => "LAK - Laotian Kip",
            "lbp" => "LBP - Lebanese Pound",
            "lkr" => "LKR - Sri Lankan Rupee",
            "lrd" => "LRD - Liberian Dollar",
            "lsl" => "LSL - Lesotho Loti",
            "mad" => "MAD - Moroccan Dirham",
            "mdl" => "MDL - Moldovan Leu",
            "mga" => "MGA - Malagasy Ariary",
            "mkd" => "MKD - Macedonian Denar",
            "mmk" => "MMK - Myanmar Kyat",
            "mnt" => "MNT - Mongolian Tögrög",
            "mop" => "MOP - Macanese Pataca",
            "mur" => "MUR - Mauritian Rupee",
            "mvr" => "MVR - Maldivian Rufiyaa",
            "mwk" => "MWK - Malawian Kwacha",
            "mxn" => "MXN - Mexican Peso",
            "myr" => "MYR - Malaysian Ringgit",
            "mzn" => "MZN - Mozambican Metical",
            "nad" => "NAD - Namibian Dollar",
            "ngn" => "NGN - Nigerian Naira",
            "nio" => "NIO - Nicaraguan Córdoba",
            "nok" => "NOK - Norwegian Krone",
            "npr" => "NPR - Nepalese Rupee",
            "nzd" => "NZD - New Zealand Dollar",
            "omr" => "OMR - Omani Rial",
            "pab" => "PAB - Panamanian Balboa",
            "pen" => "PEN - Peruvian Sol",
            "pgk" => "PGK - Papua New Guinean Kina",
            "php" => "PHP - Philippine Peso",
            "pkr" => "PKR - Pakistani Rupee",
            "pln" => "PLN - Polish Zloty",
            "pyg" => "PYG - Paraguayan Guarani",
            "qar" => "QAR - Qatari Rial",
            "ron" => "RON - Romanian Leu",
            "rsd" => "RSD - Serbian Dinar",
            "rub" => "RUB - Russian Ruble",
            "rwf" => "RWF - Rwandan Franc",
            "sar" => "SAR - Saudi Riyal",
            "sbd" => "SBD - Solomon Islands Dollar",
            "scr" => "SCR - Seychellois Rupee",
            "sek" => "SEK - Swedish Krona",
            "sgd" => "SGD - Singapore Dollar",
            "shp" => "SHP - Saint Helena Pound",
            "sle" => "SLE - Sierra Leonean Leone",
            "sos" => "SOS - Somali Shilling",
            "srd" => "SRD - Surinamese Dollar",
            "std" => "STD - São Tomé and Príncipe Dobra",
            "szl" => "SZL - Swazi Lilangeni",
            "thb" => "THB - Thai Baht",
            "tjs" => "TJS - Tajikistani Somoni",
            "tnd" => "TND - Tunisian Dinar",
            "top" => "TOP - Tongan Paʻanga",
            "try" => "TRY - Turkish Lira",
            "ttd" => "TTD - Trinidad and Tobago Dollar",
            "twd" => "TWD - New Taiwan Dollar",
            "tzs" => "TZS - Tanzanian Shilling",
            "uah" => "UAH - Ukrainian Hryvnia",
            "ugx" => "UGX - Ugandan Shilling",
            "usd" => "USD - United States Dollar",
            "uyu" => "UYU - Uruguayan Peso",
            "uzs" => "UZS - Uzbekistani Som",
            "vnd" => "VND - Vietnamese Dong",
            "vuv" => "VUV - Vanuatu Vatu",
            "wst" => "WST - Samoan Tala",
            "xaf" => "XAF - Central African CFA Franc",
            "xcd" => "XCD - East Caribbean Dollar",
            "xcg" => "XCG - Gold Currency Unit",
            "xof" => "XOF - West African CFA Franc",
            "yer" => "YER - Yemeni Rial",
            "zar" => "ZAR - South African Rand",
            "zmw" => "ZMW - Zambian Kwacha",
            "xpf" => "XPF - CFP Franc"
        ];

        try {
            $stripe = new StripeClient($this->getPrivKey());
            $countrySpec = $stripe->countrySpecs->retrieve($country, []);
            $countryCurrencies = $countrySpec->supported_payment_currencies;

            $supportedCurrencies = array_intersect_key($allCurrencies, array_flip($countryCurrencies));
            asort($supportedCurrencies);

            return $supportedCurrencies;
        } catch (\Exception $e) {
            Analog::log(
                '[' . static::class . '] Cannot get supported currencies'
                . '` | ' . $e->getMessage(),
                Analog::ERROR
            );
            return $allCurrencies;
        }
    }

    /**
     * Is currency a zero-decimal?
     * https://docs.stripe.com/currencies#zero-decimal
     *
     * @param ?string $currency Currency, null when not configured
     */
    public function isZeroDecimal(?string $currency): bool
    {
        $zeroDecimalCurrencies = [
            "bif",
            "clp",
            "djf",
            "gnf",
            "jpy",
            "kmf",
            "krw",
            "mga",
            "pyg",
            "rwf",
            "vnd",
            "vuv",
            "xaf",
            "xof",
            "xpf"
        ];

        return in_array(strtolower((string)$currency), $zeroDecimalCurrencies, strict: true);
    }

    /**
     * Is the plugin loaded?
     */
    public function isLoaded(): bool
    {
        return $this->loaded;
    }

    /**
     * Are amounts loaded?
     */
    public function areAmountsLoaded(): bool
    {
        return $this->amounts_loaded;
    }

    /**
     * Set stripe public key
     *
     * @param string $pubkey public key
     */
    public function setPubKey(string $pubkey): void
    {
        $this->pubkey = $pubkey;
    }

    /**
     * Set stripe private key
     *
     * @param string $privkey private key
     */
    public function setPrivKey(string $privkey): void
    {
        $this->privkey = $privkey;
    }

    /**
     * Set stripe webhook secret
     *
     * @param string $secret webhook secret
     */
    public function setWebhookSecret(string $secret): void
    {
        $this->webhook_secret = $secret;
    }

    /**
     * Set stripe country
     *
     * @param string $country country
     */
    public function setCountry(string $country): void
    {
        $this->country = $country;
    }

    /**
     * Set stripe currency
     *
     * @param string $currency currency
     */
    public function setCurrency(string $currency): void
    {
        $this->currency = $currency;
    }

    /**
     * Check if the specified contribution is active
     *
     * @param int $id type identifier
     */
    public function isInactive(int $id): bool
    {
        return in_array($id, $this->inactives);
    }

    /**
     * Set inactives types
     *
     * @param array<int, string> $inactives array of inactives types
     */
    public function setInactives(array $inactives): void
    {
        $this->inactives = $inactives;
    }

    /**
     * Unset inactives types
     */
    public function unsetInactives(): void
    {
        $this->inactives = [];
    }

    /**
     * Get the user IP address, as submissions are counted
     *
     * @return string Grouped address, "unknown" when it cannot be determined, empty from the command line
     */
    public function getUserIPAddress(): string
    {
        // No client to count against, from the command line
        if (!isset($_SERVER['REMOTE_ADDR'])) {
            return '';
        }

        // History resolves the address the way the rest of Galette does: the
        // preferences say how many proxies sit in front of the site, if any
        $address = AuthThrottle::normalizeAddress(History::findUserIPAddress($this->preferences));

        // An unknown address is still counted, all together
        return $address !== '' ? $address : 'unknown';
    }
}
