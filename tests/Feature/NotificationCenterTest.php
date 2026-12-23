<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\FinancialProfile;
use App\Models\User;
use App\Notifications\Announcement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The notification center endpoints (issue #163, docs/notifications.md):
 * the authenticated user's own `notifications` rows — listed, counted,
 * marked read — with ownership enforced by scoping every query to the
 * user's relation, so another user's row is a 404, never a leak.
 */
final class NotificationCenterTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        FinancialProfile::createOwnedBy($this->user);
    }

    private function announce(string $title = 'announcements.demo.title'): void
    {
        $this->user->notify(new Announcement(['title' => $title]));
    }

    public function test_guests_are_unauthenticated(): void
    {
        $this->getJson('/data/notifications')->assertUnauthorized();
        $this->getJson('/data/notifications/unread-count')->assertUnauthorized();
        $this->postJson('/data/notifications/read-all')->assertUnauthorized();
    }

    public function test_unverified_users_are_forbidden(): void
    {
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->getJson('/data/notifications')->assertForbidden();
    }

    public function test_index_lists_the_latest_notifications_newest_first(): void
    {
        $this->announce('announcements.first');
        $this->travelTo(now()->addMinute());
        $this->announce('announcements.second');

        $this->actingAs($this->user)
            ->getJson('/data/notifications')
            ->assertOk()
            ->assertJsonCount(2, 'notifications')
            ->assertJsonPath('notifications.0.data.title', 'announcements.second')
            ->assertJsonPath('notifications.1.data.title', 'announcements.first');
    }

    public function test_index_maps_the_center_row_shape(): void
    {
        $this->announce();

        $response = $this->actingAs($this->user)->getJson('/data/notifications')->assertOk();

        $row = $response->json('notifications.0');
        $this->assertIsArray($row);
        $this->assertSame(['title' => 'announcements.demo.title'], $row['data']);
        $this->assertNull($row['read_at']);
        $this->assertNotNull($row['created_at']);
        // The notifiable morph columns stay server-side — only the
        // center's contract is exposed.
        $this->assertArrayNotHasKey('notifiable_type', $row);
        $this->assertArrayNotHasKey('notifiable_id', $row);
        $this->assertArrayNotHasKey('type', $row);
    }

    public function test_index_is_capped_at_the_latest_twenty(): void
    {
        foreach (range(1, 25) as $i) {
            $this->user->notify(new Announcement(['title' => "announcements.item.{$i}"]));
        }

        $this->actingAs($this->user)
            ->getJson('/data/notifications')
            ->assertOk()
            ->assertJsonCount(20, 'notifications');
    }

    public function test_unread_count_counts_only_unread_rows(): void
    {
        $this->announce();
        $this->announce();
        $this->user->notifications()->oldest()->first()->markAsRead();

        $this->actingAs($this->user)
            ->getJson('/data/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('count', 1);
    }

    public function test_a_notification_can_be_marked_read(): void
    {
        $this->announce();
        $row = $this->user->notifications()->first();

        $this->actingAs($this->user)
            ->postJson("/data/notifications/{$row->id}/read")
            ->assertOk()
            ->assertJsonStructure(['notification' => ['id', 'data', 'read_at', 'created_at']]);

        $this->assertNotNull($this->user->notifications()->find($row->id)->read_at);
    }

    public function test_read_all_marks_every_unread_row_and_answers_the_count(): void
    {
        $this->announce();
        $this->announce();
        $this->announce();

        $this->actingAs($this->user)
            ->postJson('/data/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('count', 3);

        $this->actingAs($this->user)
            ->getJson('/data/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('count', 0);
    }

    public function test_another_users_notification_is_a_404(): void
    {
        $other = User::factory()->create();
        FinancialProfile::createOwnedBy($other);
        $other->notify(new Announcement(['title' => 'announcements.theirs']));

        $this->announce();
        $own = $this->user->notifications()->first();

        // The owner's own row works...
        $this->actingAs($this->user)->postJson("/data/notifications/{$own->id}/read")->assertOk();

        // ...another user's row is invisible (404), never a leak.
        $theirs = $other->notifications()->first();
        $this->actingAs($this->user)->postJson("/data/notifications/{$theirs->id}/read")->assertNotFound();

        // And the index never lists it.
        $this->actingAs($this->user)
            ->getJson('/data/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'notifications');
    }
}
