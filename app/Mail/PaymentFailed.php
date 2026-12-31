<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Queued owner notice for `invoice.payment_failed` (contracts/billing.md
 * webhook flow: "flag tenant, email owner"). Carries primitives only —
 * tenant resolution already happened in the webhook job — and rides the
 * default queue like every other outbound mail (ADR-004).
 */
final class PaymentFailed extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public readonly string $tenantName) {}

    public function envelope(): Envelope
    {
        $from = config('mail.from.address');

        return new Envelope(
            subject: sprintf('%s — payment failed, action needed', $this->tenantName),
            from: is_string($from) ? $from : null,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.payment-failed',
            with: ['tenantName' => $this->tenantName],
        );
    }
}
