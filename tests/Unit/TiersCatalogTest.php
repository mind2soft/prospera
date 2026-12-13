<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The public tiers page (issue #153) renders its comparison matrix from
 * config/tiers.php — the same catalog the #148 entitlement gate keys off.
 * These invariants keep the catalog renderable and the public listing from
 * drifting from the actual gating: every feature ships on at least one
 * declared tier, every referenced tier exists, every feature carries
 * English and French display copy, and entitled (paid) surfaces never ship
 * on the free tier.
 */
class TiersCatalogTest extends TestCase
{
    /**
     * @var array{tiers: array<int, array{key: string, label: array<string, string>}>, features: array<int, array{key: string, tiers: array<int, string>, entitlement?: string, name: array<string, string>, description: array<string, string>}>}
     */
    private array $catalog;

    protected function setUp(): void
    {
        /** @var array{tiers: array<int, array{key: string, label: array<string, string>}>, features: array<int, array{key: string, tiers: array<int, string>, entitlement?: string, name: array<string, string>, description: array<string, string>}>} $catalog */
        $catalog = require __DIR__.'/../../config/tiers.php';
        $this->catalog = $catalog;
    }

    public function test_the_catalog_defines_the_free_and_open_tiers(): void
    {
        $keys = array_column($this->catalog['tiers'], 'key');

        $this->assertSame(['free', 'open'], $keys);
    }

    public function test_every_feature_ships_on_declared_tiers(): void
    {
        $tierKeys = array_column($this->catalog['tiers'], 'key');

        foreach ($this->catalog['features'] as $feature) {
            $this->assertNotEmpty(
                $feature['tiers'],
                "Feature {$feature['key']} ships on no tier.",
            );

            foreach ($feature['tiers'] as $tierKey) {
                $this->assertContains(
                    $tierKey,
                    $tierKeys,
                    "Feature {$feature['key']} references undeclared tier {$tierKey}.",
                );
            }
        }
    }

    public function test_every_feature_carries_english_and_french_copy(): void
    {
        foreach ($this->catalog['features'] as $feature) {
            foreach (['name', 'description'] as $field) {
                $this->assertNotEmpty(
                    $feature[$field]['en'] ?? '',
                    "Feature {$feature['key']} is missing an English {$field}.",
                );
                $this->assertNotEmpty(
                    $feature[$field]['fr'] ?? '',
                    "Feature {$feature['key']} is missing a French {$field}.",
                );
            }
        }
    }

    public function test_entitled_features_never_ship_on_the_free_tier(): void
    {
        foreach ($this->catalog['features'] as $feature) {
            if (isset($feature['entitlement'])) {
                $this->assertNotContains(
                    'free',
                    $feature['tiers'],
                    "Entitled feature {$feature['key']} must not ship on the free tier.",
                );
            }
        }
    }
}
