<?php

declare(strict_types=1);

namespace App\Mail;

use App\Mail\Concerns\RetriesDelivery;
use App\Models\User;
use App\Settings\NotificationSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The generic "you have a new notification" email (issue #163): the
 * notification center received a row, and this is the heads-up only —
 * no details, no links, nothing but the mention of Prospera (the
 * announcement payload itself never rides in the mail).
 *
 * The recipient id is all the mailable carries; user, verified address
 * and toggle are re-resolved **at send time** (docs/notifications.md —
 * the gate helper contract). Not `ShouldBeEncrypted`: the payload holds
 * no links and no user content — the one id is not sensitive — while
 * every other mailable in the app encrypts because its payload carries
 * them. The producer queues it with `Mail::queue()`: after the
 * announcement row's transaction commits (the app-wide convention), or —
 * as the schedule-notifications producer (#162) does — inside the
 * claim's transaction, which keeps "a rolled-back run never mails" only
 * because the shipped `database` queue commits the job row with the
 * claim. Gated on the recipient's `announcements` toggle at dispatch,
 * and re-checked here at send time.
 */
class Announcement extends Mailable implements ShouldQueue
{
    use Queueable, RetriesDelivery, SerializesModels;

    /**
     * @param  int  $recipientUserId  the recipient, for the send-time
     *                                gate and address resolution
     */
    public function __construct(
        public readonly int $recipientUserId,
    ) {}

    /**
     * Get the message envelope — the same subject in every locale
     * (`lang/{locale}/mail.php`), no user-chosen values in it.
     */
    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('mail.announcement.subject'),
        );
    }

    /**
     * Get the message content definition: a plain-text view, localized
     * through lang/{locale}/mail.php and rendered unescaped ({!! !!}).
     */
    public function content(): Content
    {
        return new Content(
            text: 'mail.announcement',
        );
    }

    /**
     * Deliver the message — unless the recipient is no longer eligible at
     * send time: account gone, address unverified, or notifications turned
     * off (master switch or the `announcements` toggle — settings can
     * change while the mail waits in the queue).
     */
    public function send($mailer)
    {
        $recipient = User::find($this->recipientUserId);

        if ($recipient === null
            || $recipient->email_verified_at === null
            || ! $recipient->wantsNotification(NotificationSettings::ANNOUNCEMENTS)) {
            return null;
        }

        // The recipient and the locale are resolved **here**, at send time
        // (`to()` appends, so any queued hint address is cleared first).
        // `Mailable::send()` renders inside this locale.
        $locale = $recipient->locale;

        $this->to = [];
        $this->to($recipient->email);
        $this->locale(
            $locale !== null && array_key_exists($locale, config('app.available_locales'))
                ? $locale
                : 'en',
        );

        return parent::send($mailer);
    }
}
