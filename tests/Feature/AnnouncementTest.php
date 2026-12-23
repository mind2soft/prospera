<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\DeleteAccount;
use App\Mail\Announcement as AnnouncementMail;
use App\Models\User;
use App\Notifications\Announcement;
use App\Settings\NotificationSettings;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * Announcement notifications (issue #163, docs/notifications.md): the
 * database-channel row that feeds the notification center, the payload
 * contract its constructor enforces, and the separate queued announcement
 * email — its send-time gate, recipient and locale resolution, and the
 * no-links / no-sensitive-info rule.
 */
final class AnnouncementTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    /** The real mailer, resolved before Mail::fake() swaps the facade. */
    private Mailer $mailer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mailer = $this->app->make('mailer');
        Mail::fake();

        $this->user = User::factory()->create();
    }

    /** @param array<string, mixed> $attributes */
    private function settings(User $user, string $key, bool $value): void
    {
        $user->notification_settings = $user->notification_settings->with([$key => $value]);
        $user->save();
    }

    /** Deliver the way the queue worker would; null when suppressed at send time. */
    private function deliver(AnnouncementMail $mail): ?Email
    {
        $transport = $this->mailer->getSymfonyTransport();
        $before = count($transport->messages());
        $mail->send($this->mailer);

        if (count($transport->messages()) === $before) {
            return null;
        }

        return $this->lastEmail();
    }

    private function lastEmail(): Email
    {
        $email = $this->mailer->getSymfonyTransport()->messages()->last()?->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $email);

        return $email;
    }

    // --- the database row ---

    public function test_the_row_is_the_only_channel_and_is_always_written(): void
    {
        $notification = new Announcement(['title' => 'announcements.demo.title']);

        $this->assertSame(['database'], $notification->via($this->user));

        $this->user->notify($notification);

        // The email is a separate mailable — the channel never sends it.
        Mail::assertNothingSent();
        Mail::assertNothingQueued();

        $this->assertDatabaseHas('notifications', [
            'type' => Announcement::class,
            'notifiable_id' => $this->user->id,
        ]);
        $this->assertSame(
            ['title' => 'announcements.demo.title'],
            $this->user->notifications()->first()->data,
        );
    }

    public function test_the_row_is_written_even_when_the_email_toggle_is_off(): void
    {
        $this->settings($this->user, NotificationSettings::ANNOUNCEMENTS, false);

        $this->user->notify(new Announcement(['title' => 'announcements.demo.title']));

        // The center row is unconditional — the toggle gates the email only.
        $this->assertSame(1, $this->user->notifications()->count());
        $this->assertFalse($this->user->wantsNotification(NotificationSettings::ANNOUNCEMENTS));
    }

    public function test_a_rolled_back_producer_transaction_leaves_no_row_and_no_mail(): void
    {
        // The producer pattern (docs/notifications.md — Notification
        // center): the row is written inside the transaction and the
        // heads-up is queued through afterCommit, so a rollback leaves
        // neither behind.
        $user = $this->user;

        try {
            DB::transaction(function () use ($user): void {
                $user->notify(new Announcement(['title' => 'announcements.demo.title']));
                DB::afterCommit(fn () => Mail::queue(new AnnouncementMail($user->id)));

                throw new RuntimeException('the producer rolled back');
            });
        } catch (RuntimeException) {
            // The rollback is the point of the test.
        }

        $this->assertDatabaseMissing('notifications', ['notifiable_id' => $user->id]);
        Mail::assertNothingQueued();
    }

    // --- the payload contract ---

    public function test_a_missing_title_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Announcement([]);
    }

    public function test_an_empty_title_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Announcement(['title' => '']);
    }

    public function test_a_non_string_body_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Announcement(['title' => 'a', 'body' => 42]);
    }

    public function test_non_array_params_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Announcement(['title' => 'a', 'params' => 'nope']);
    }

    public function test_nested_params_are_rejected(): void
    {
        // Scalars only (the shape the TS contract renders): a nested
        // structure would smuggle arbitrary content into the plaintext
        // JSON column (docs/notifications.md — the payload contract).
        $this->expectException(InvalidArgumentException::class);

        new Announcement(['title' => 'a', 'params' => ['nested' => ['deep' => 1]]]);
    }

    public function test_an_action_without_label_and_url_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Announcement(['title' => 'a', 'action' => ['label' => 'Only']]);
    }

    /** @return list<array{string}> */
    public static function offSiteUrls(): array
    {
        return [
            ['https://example.com/phish'],
            ['http://example.com'],
            ['//example.com'],
            ['javascript:alert(1)'],
        ];
    }

    #[DataProvider('offSiteUrls')]
    public function test_off_site_action_urls_are_rejected(string $url): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Announcement(['title' => 'a', 'action' => ['label' => 'Go', 'url' => $url]]);
    }

    /** @return list<array{string}> */
    public static function backslashAndControlCharUrls(): array
    {
        return [
            // The WHATWG URL parser treats `\` as `/` for http(s) origins:
            // `/\evil.com` resolves off-site in every browser.
            ['/\\evil.com'],
            ['/\\example.com/ledgers'],
            // Parsers strip some control characters before resolving;
            // they are garbage in a path either way.
            ["/\nevil.com"],
            ["/\texample.com"],
            ["/\x00ledgers"],
        ];
    }

    #[DataProvider('backslashAndControlCharUrls')]
    public function test_backslashed_or_control_char_action_urls_are_rejected(string $url): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Announcement(['title' => 'a', 'action' => ['label' => 'Go', 'url' => $url]]);
    }

    public function test_an_app_internal_action_url_is_accepted(): void
    {
        $notification = new Announcement([
            'title' => 'a',
            'action' => ['label' => 'Go', 'url' => '/ledgers/1'],
        ]);

        $this->assertSame('/ledgers/1', $notification->data['action']['url']);
    }

    // --- the announcement email ---

    public function test_the_email_is_a_queued_mailable(): void
    {
        Mail::queue(new AnnouncementMail($this->user->id));

        Mail::assertQueued(AnnouncementMail::class, 1);
    }

    public function test_the_email_is_delivered_with_a_generic_body_and_no_links(): void
    {
        $mail = new AnnouncementMail($this->user->id);
        $email = $this->deliver($mail);

        $this->assertNotNull($email, 'A verified recipient with the toggle on gets the email.');
        $this->assertTrue($mail->hasTo($this->user->email));

        $body = $email->getTextBody() ?? '';
        $this->assertNotSame('', $body);
        $this->assertStringContainsString('Prospera', $body);
        // No links: the announcement email carries no URL and no anchor at
        // all (docs/notifications.md — the no-links rule).
        $this->assertStringNotContainsString('http', $body);
        $this->assertStringNotContainsString('<a ', $body);
    }

    public function test_the_email_is_suppressed_when_the_toggle_is_off(): void
    {
        $this->settings($this->user, NotificationSettings::ANNOUNCEMENTS, false);

        $this->assertNull($this->deliver(new AnnouncementMail($this->user->id)));
    }

    public function test_the_email_is_suppressed_when_the_master_switch_is_off(): void
    {
        $this->settings($this->user, NotificationSettings::MASTER, false);

        $this->assertNull($this->deliver(new AnnouncementMail($this->user->id)));
    }

    public function test_the_email_is_suppressed_for_an_unverified_recipient(): void
    {
        $this->user->forceFill(['email_verified_at' => null])->save();

        $this->assertNull($this->deliver(new AnnouncementMail($this->user->id)));
    }

    public function test_the_email_is_suppressed_when_the_recipient_is_gone(): void
    {
        $mail = new AnnouncementMail($this->user->id);
        $this->user->delete();

        $this->assertNull($this->deliver($mail));
    }

    public function test_the_email_follows_the_recipient_locale(): void
    {
        $this->user->forceFill(['locale' => 'fr'])->save();

        $email = $this->deliver(new AnnouncementMail($this->user->id));

        $this->assertNotNull($email);
        $this->assertSame(__('mail.announcement.subject', [], 'fr'), $email->getSubject());
    }

    /** @return list<array{string|null}> */
    public static function fallbackLocales(): array
    {
        return [
            // A non-null locale that is not installed (absent from
            // app.available_locales) — the send-time gate falls back.
            ['de'],
            // A null locale ("follow the browser") — the users column is
            // nullable (docs: the fallback is `en`).
            [null],
        ];
    }

    #[DataProvider('fallbackLocales')]
    public function test_an_unknown_or_missing_locale_falls_back_to_english(?string $locale): void
    {
        $this->user->forceFill(['locale' => $locale])->save();

        $email = $this->deliver(new AnnouncementMail($this->user->id));

        $this->assertNotNull($email);
        $this->assertSame(__('mail.announcement.subject', [], 'en'), $email->getSubject());
    }

    // --- account deletion cleanup ---

    public function test_deleting_the_account_removes_the_notification_rows(): void
    {
        $this->user->notify(new Announcement(['title' => 'announcements.demo.title']));
        $this->user->notify(new Announcement(['title' => 'announcements.demo.title']));
        $this->assertSame(2, $this->user->notifications()->count());

        app(DeleteAccount::class)->handle($this->user);

        $this->assertDatabaseMissing('notifications', ['notifiable_id' => $this->user->id]);
    }
}
