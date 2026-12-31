<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\WebhookEvent;
use App\Services\Webhooks\ProcessStripeEvent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use Symfony\Component\HttpFoundation\Response;

/**
 * Slotwise's own Stripe webhook flow (M9, contracts/billing.md — no external
 * webhook-guard package): signature verification via the Stripe SDK
 * (hash_equals under the hood on the constructed signed payload), 5-minute
 * replay window on the event's created timestamp, idempotent ledger insert
 * into webhook_events (UNIQUE event_id), then a queued handler — the
 * endpoint itself always answers fast (ADR-004).
 *
 * Failure posture: invalid signature → 400 SIGNATURE_INVALID; missing
 * webhook secret → 503 UNAVAILABLE (a config error must never fake-verify);
 * duplicate delivery after processing → plain 200 ack, do nothing; delivery
 * whose processing never completed → re-enqueue (handler idempotent).
 */
final class StripeWebhookController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $secret = config('cashier.webhook.secret');

        if (! is_string($secret) || $secret === '') {
            Log::warning('STRIPE_WEBHOOK_SECRET is not configured — webhook rejected.', [
                'code' => 'WEBHOOK_SECRET_MISSING',
            ]);

            return self::envelope(503, 'UNAVAILABLE', 'Webhook handling is temporarily unavailable.');
        }

        try {
            $event = Webhook::constructEvent(
                $request->getContent(),
                (string) $request->header('Stripe-Signature'),
                $secret,
                config()->integer('cashier.webhook.tolerance'),
            );
        } catch (SignatureVerificationException) {
            return self::envelope(400, 'SIGNATURE_INVALID', 'The webhook signature could not be verified.');
        }

        if (now()->getTimestamp() - $event->created > config()->integer('slotwise.billing.webhook_replay_window_seconds')) {
            Log::warning('Stripe event outside the replay window — rejected.', [
                'code' => 'REPLAY_REJECTED',
                'event_id' => $event->id,
                'event_created' => $event->created,
            ]);

            return self::envelope(400, 'SIGNATURE_INVALID', 'The webhook signature could not be verified.');
        }

        try {
            // The insert runs in its own (nested) transaction: on PostgreSQL
            // a failed statement aborts the surrounding transaction, so
            // without a savepoint the duplicate-delivery path below could
            // not even read the ledger afterwards (25P02). When no outer
            // transaction is open this is simply an atomic single insert.
            DB::transaction(fn (): WebhookEvent => WebhookEvent::query()->create([
                'provider' => 'stripe',
                'event_id' => $event->id,
                'payload' => $request->getContent(),
            ]));
        } catch (UniqueConstraintViolationException) {
            return $this->ackAlreadySeen($event->id);
        }

        dispatch(new ProcessStripeEvent($event->id));

        return response('');
    }

    /**
     * Idempotency path for redeliveries (contracts/billing.md step 6):
     * already-processed events are plain acks; a row with processed_at null
     * means a previous delivery never finished processing, so re-enqueue —
     * the handler is idempotent, so this is safe.
     */
    private function ackAlreadySeen(string $eventId): Response
    {
        $row = WebhookEvent::query()->where('event_id', $eventId)->first();

        if ($row !== null && $row->processed_at === null) {
            dispatch(new ProcessStripeEvent($eventId));
        }

        return response('');
    }

    private static function envelope(int $status, string $code, string $message): JsonResponse
    {
        return new JsonResponse(['error' => $message, 'code' => $code], $status);
    }
}
