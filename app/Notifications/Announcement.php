<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Notification;
use InvalidArgumentException;

/**
 * An announcement in the notification center (issue #163): one row in
 * Laravel's `notifications` table — the database channel, which **is** the
 * notification center (docs/notifications.md — Notification center).
 *
 * The notification is **not** queued: the database row is written inside
 * the producer's transaction, so the center never misses a row a committed
 * action created and a rolled-back one never leaves a ghost behind. The
 * generic "you have a new notification" email is **not** a channel here —
 * it is the separate {@see \App\Mail\Announcement} mailable that the
 * producer queues with `Mail::queue()`: after the transaction commits
 * (the app-wide convention, docs/notifications.md), or — as the
 * schedule-notifications producer (#162) does — **inside** the claim's
 * transaction, which keeps "a rolled-back run never mails" only because
 * the shipped `database` queue commits the job row with the claim. Either
 * way a rolled-back action never leaves a sent email behind, and the row
 * and the mail each stay independently testable.
 *
 * `data` is the payload contract the notification center renders
 * (docs/notifications.md):
 *
 * - `title`  — full vue-i18n message key of the headline (required)
 * - `body`   — optional vue-i18n key of a one-line detail
 * - `params` — optional replacement values for the two keys — **display
 *   values only**: the column is plaintext JSON, so encrypted amounts and
 *   any other sensitive value must never ride along (docs/encryption.md)
 * - `action` — optional `{label, url}`: a vue-i18n key and an
 *   app-internal path the center renders as a link; the url is validated
 *   here so a producer can never turn a notification into an off-site
 *   redirect
 *
 * Producers ship the catalog entries for their keys with the keys they
 * use — the center renders a missing key as the key itself, never as an
 * error.
 */
class Announcement extends Notification
{
    /**
     * @param  array<string, mixed>  $data  the payload contract above
     */
    public function __construct(public readonly array $data)
    {
        $this->assertContract($data);
    }

    /**
     * The database channel only — the row **is** the notification center
     * and is always written. The announcement email is deliberately not a
     * channel here: it is the separate {@see \App\Mail\Announcement}
     * mailable the producer queues with `Mail::queue()` — after the
     * transaction commits (the app-wide convention), or inside the
     * claim's transaction on the `database` queue (#162) — so a
     * rolled-back action never leaves a sent email behind.
     *
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * The payload stored in the `notifications.data` column — validated
     * in the constructor, so what the center reads is what was checked.
     *
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return $this->data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertContract(array $data): void
    {
        if (! is_string($data['title'] ?? null) || $data['title'] === '') {
            throw new InvalidArgumentException('The announcement title (a vue-i18n key) is required.');
        }

        if (isset($data['body']) && ! is_string($data['body'])) {
            throw new InvalidArgumentException('The announcement body must be a vue-i18n key string.');
        }

        if (isset($data['params'])) {
            if (! is_array($data['params'])) {
                throw new InvalidArgumentException('The announcement params must be an array.');
            }

            // Scalars only — the shape the center's TS contract renders
            // (Record<string, string | number>). A nested structure would
            // smuggle arbitrary content into the plaintext JSON column.
            foreach ($data['params'] as $value) {
                if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
                    throw new InvalidArgumentException('The announcement params must be scalar display values.');
                }
            }
        }

        if (! isset($data['action'])) {
            return;
        }

        if (! is_array($data['action'])
            || ! is_string($data['action']['label'] ?? null)
            || ! is_string($data['action']['url'] ?? null)) {
            throw new InvalidArgumentException('The announcement action needs a label and a url.');
        }

        $url = $data['action']['url'];

        // The center renders the url as a link: only app-internal paths
        // are accepted, so a notification can never point off-site. The
        // rejection covers every way a browser can read the path as a
        // different origin: no protocol (`://`), no protocol-relative
        // `//` prefix, no backslash (the WHATWG URL parser treats `\` as
        // `/` for http(s) origins — `/\evil.com` resolves off-site), and
        // no control characters (parsers strip some before resolving).
        if (! str_starts_with($url, '/')
            || str_starts_with($url, '//')
            || str_contains($url, '://')
            || str_contains($url, '\\')
            || preg_match('~[\x00-\x1F\x7F]~', $url) === 1) {
            throw new InvalidArgumentException('The announcement action url must be an app-internal path.');
        }
    }
}
