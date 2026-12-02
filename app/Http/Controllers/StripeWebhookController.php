<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\CheckoutSettlementService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Stripe\Charge;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Exception\UnexpectedValueException;
use Stripe\Webhook;
use Symfony\Component\HttpFoundation\Response;

class StripeWebhookController extends Controller
{
    public function __invoke(Request $request, CheckoutSettlementService $settlementService): Response
    {
        $secret = config('services.stripe.webhook_secret');

        abort_if(!is_string($secret) || $secret === '', 503);

        try {
            $event = Webhook::constructEvent(
                $request->getContent(),
                $request->header('Stripe-Signature', ''),
                $secret
            );
        } catch (SignatureVerificationException | UnexpectedValueException) {
            return response('Invalid Stripe webhook.', 400);
        }

        $expectedStatus = match ($event->type) {
            'charge.succeeded' => 'succeeded',
            'charge.failed' => 'failed',
            default => null,
        };

        if ($expectedStatus === null) {
            return response()->noContent();
        }

        $charge = $event->data?->object;
        $isPaid = $expectedStatus === 'succeeded';

        if (
            !$charge instanceof Charge
            || $charge->status !== $expectedStatus
            || $charge->paid !== $isPaid
            || ($isPaid && $charge->captured !== true)
        ) {
            return response()->noContent();
        }

        $attemptId = $charge->metadata?->checkout_attempt_id;

        if (!is_string($attemptId) || !Str::isUuid($attemptId)) {
            return response()->noContent();
        }

        $order = Order::where('checkout_attempt_id', strtolower($attemptId))->first();

        if ($order === null) {
            return response()->noContent();
        }

        $expectedAmount = (int) round((float) $order->total_price * 100);

        if (
            $charge->currency !== 'usd'
            || $charge->amount !== $expectedAmount
            || ($isPaid && $charge->amount_captured !== $expectedAmount)
            || $charge->metadata?->invoice_number !== $order->invoice_number
            || $charge->metadata?->user_id !== (string) $order->user_id
        ) {
            Log::warning('Stripe charge does not match the checkout order.', [
                'order_id' => $order->id,
                'stripe_event_id' => $event->id,
            ]);

            return response()->noContent();
        }

        $settlementService->settle($order, $isPaid ? $charge->id : null);

        return response()->noContent();
    }
}