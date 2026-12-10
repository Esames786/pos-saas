<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * EDGE 0.9.1 (W8) — the short Branch Server email: SILENT / SICK / RECOVERED. Plain, 8th-class English plus one Roman-Urdu
 * line; what it means for selling, the one thing to do, the link to Settings → Offline Edge. Never a secret in it.
 * Sent INLINE by `edge:alerts:watch` (EdgeAlertWatchService), never queued: a tenant context has no jobs table.
 */
class EdgeBranchServerAlertMail extends Mailable
{
    public const KIND_SILENT = 'silent';
    public const KIND_SICK = 'sick';
    public const KIND_RECOVERED = 'recovered';

    /**
     * @param  string       $sinceText  the local time the problem started (e.g. "5:16 PM"), in the branch's time zone
     * @param  string|null  $reason     what the Branch Server said about its database (shown in the body only)
     * @param  string|null  $pageUrl    https://<shop>/settings/offline-edge, or null when the shop has no address on file
     */
    public function __construct(
        public string $kind,
        public string $brand,
        public string $businessName,
        public string $branchName,
        public string $sinceText,
        public ?string $reason,
        public ?string $pageUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine());
    }

    public function subjectLine(): string
    {
        $who = $this->brand . ': ' . $this->branchName . ' Branch Server';

        return match ($this->kind) {
            self::KIND_SILENT => $who . ' silent since ' . $this->sinceText,
            self::KIND_SICK => $who . ' is sick: local database problem',
            default => $who . ' back to normal',
        };
    }

    public function content(): Content
    {
        return new Content(view: 'emails.edge-branch-server-alert');
    }
}
