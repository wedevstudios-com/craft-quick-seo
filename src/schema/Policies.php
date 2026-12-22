<?php

namespace wedevstudios\quickseo\schema;

use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\models\SiteIdentity;

/**
 * How the site ships products and takes them back, as structured data. Each policy is on the page once, and
 * offers point to it.
 */
final class Policies
{
    private const CATEGORIES = [
        'finite' => 'https://schema.org/MerchantReturnFiniteReturnWindow',
        'unlimited' => 'https://schema.org/MerchantReturnUnlimitedWindow',
        'none' => 'https://schema.org/MerchantReturnNotPermitted',
    ];
    private const FEES = [
        'free' => 'https://schema.org/FreeReturn',
        'customer' => 'https://schema.org/ReturnFeesCustomerResponsibility',
        'fixed' => 'https://schema.org/ReturnShippingFees',
    ];
    private const METHODS = [
        'mail' => 'https://schema.org/ReturnByMail',
        'store' => 'https://schema.org/ReturnInStore',
        'kiosk' => 'https://schema.org/ReturnAtKiosk',
    ];

    /**
     * @param array<string, string> $ids
     */
    public function __construct(private readonly SiteIdentity $identity, private readonly array $ids)
    {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function returns(int $siteId = 0): ?array
    {
        $returns = $this->identity->returns;
        if ($returns === []) {
            return null;
        }

        return array_filter([
            '@type' => 'MerchantReturnPolicy',
            '@id' => $this->ids['#returns'],
            'applicableCountry' => $returns['countries'],
            'returnPolicyCategory' => self::CATEGORIES[$returns['policy']],
            'merchantReturnDays' => $returns['days'] ?? null,
            'returnFees' => self::FEES[$returns['fees'] ?? ''] ?? null,
            'returnShippingFeesAmount' => isset($returns['amount']) ? ['@type' => 'MonetaryAmount', 'value' => Values::plainNumber($returns['amount']), 'currency' => $returns['currency']] : null,
            'returnMethod' => self::METHODS[$returns['method'] ?? ''] ?? null,
            'merchantReturnLink' => isset($returns['url']) ? Urls::absolute($returns['url'], $siteId) : null,
        ], static fn(mixed $value): bool => $value !== null);
    }

    /**
     * References to the shipping terms for a price.
     *
     * @return array<int, array{'@id': string}>
     */
    public function shippingFor(int|float|null $price, ?string $currency, bool $isFree = false): array
    {
        $references = [];
        foreach ($this->identity->shipping as $index => $row) {
            $free = $isFree || ($row['freeFrom'] !== null && $currency === $row['currency'] && $price !== null && $price >= $row['freeFrom']);
            $references[] = ['@id' => $this->ids['#shipping'] . '-' . ($index + 1) . ($free && $row['rate'] > 0 ? '-free' : '')];
        }

        return $references;
    }

    /**
     * The shipping terms that some items on the page point to.
     *
     * @param array<mixed> $nodes
     * @return array<int, array<string, mixed>>
     */
    public function shippingIn(array $nodes): array
    {
        $used = [];
        array_walk_recursive($nodes, static function(mixed $value, int|string $key) use (&$used): void {
            if ($key === '@id' && is_string($value)) {
                $used[$value] = true;
            }
        });
        $terms = [];
        foreach ($this->identity->shipping as $index => $row) {
            foreach (['' => $row['rate'], '-free' => 0.0] as $suffix => $rate) {
                $id = $this->ids['#shipping'] . '-' . ($index + 1) . $suffix;
                if (isset($used[$id])) {
                    $terms[] = $this->shipping($id, $row, $rate);
                }
            }
        }

        return $terms;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function shipping(string $id, array $row, float $rate): array
    {
        $days = static fn(int $min, int $max): array => ['@type' => 'QuantitativeValue', 'minValue' => $min, 'maxValue' => $max, 'unitCode' => 'DAY'];

        return [
            '@type' => 'OfferShippingDetails',
            '@id' => $id,
            'shippingRate' => ['@type' => 'MonetaryAmount', 'value' => Values::plainNumber($rate), 'currency' => $row['currency']],
            'shippingDestination' => ['@type' => 'DefinedRegion', 'addressCountry' => $row['country']] + ($row['regions'] !== [] ? ['addressRegion' => $row['regions']] : []),
            'deliveryTime' => [
                '@type' => 'ShippingDeliveryTime',
                'handlingTime' => $days($row['handlingMin'], $row['handlingMax']),
                'transitTime' => $days($row['transitMin'], $row['transitMax']),
            ],
        ];
    }
}
