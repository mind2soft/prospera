<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TiersTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_tiers_page_is_public()
    {
        $response = $this->get(route('tiers'));
        $response->assertOk();

        // The page renders its comparison matrix from the catalog shipped
        // with the page (issue #153): the same config/tiers.php the #148
        // entitlement gate keys off, so the public listing and the gating
        // cannot drift apart.
        $response->assertInertia(fn ($page) => $page
            ->component('Tiers')
            ->has('tiers.tiers', 2)
            ->has('tiers.features')
            ->where('tiers.tiers.0.key', 'free')
            ->where('tiers.tiers.1.key', 'open'));
    }

    public function test_signed_in_users_can_visit_the_tiers_page()
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->get(route('tiers'))->assertOk();
    }

    /**
     * Issue #153: Prospera ships tiers, not a pricing page — the English
     * copy must never say "pricing" (the open tier has no public price;
     * access is granted by the maintainers until a checkout exists).
     */
    public function test_the_english_copy_never_says_pricing()
    {
        $content = (string) file_get_contents(resource_path('content/tiers.en.md'));
        $messages = (string) file_get_contents(resource_path('js/locales/en/tiers.json'));

        $this->assertStringNotContainsStringIgnoringCase('pricing', $content);
        $this->assertStringNotContainsStringIgnoringCase('pricing', $messages);

        // The catalog is the artifact that grows with the product: every
        // English display string it carries must obey the same rule.
        $catalog = require config_path('tiers.php');

        foreach ($catalog['tiers'] as $tier) {
            $this->assertStringNotContainsStringIgnoringCase(
                'pricing',
                $tier['label']['en'],
                "Catalog tier {$tier['key']} English label says 'pricing'.",
            );
        }

        foreach ($catalog['features'] as $feature) {
            foreach (['name', 'description'] as $field) {
                $this->assertStringNotContainsStringIgnoringCase(
                    'pricing',
                    $feature[$field]['en'],
                    "Catalog feature {$feature['key']} English {$field} says 'pricing'.",
                );
            }
        }
    }
}
