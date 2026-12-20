<?php

namespace App\Http\Controllers\Member;

use App\Http\Controllers\Controller;
use App\Models\SubscriptionPayment;
use App\Services\MidtransService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class SubscriptionPaymentController extends Controller
{
    public function __construct(private MidtransService $midtrans)
    {
    }

    public function show(): View
    {
        $member = Auth::user()->member;

        if ($member->hasActiveSubscription()) {
            return view('member.subscription-payment', [
                'member' => $member,
                'payment' => null,
                'error' => null,
                'paymentWasReused' => false,
            ]);
        }

        // Midtrans returns the order_id in its finish URL. Resolve it through
        // the current member's payments, then verify status with Midtrans API.
        $orderId = request()->query('order_id');
        $payment = $orderId
            ? $member->subscriptionPayments()->where('order_id', $orderId)->first()
            : null;

        $payment ??= $member->subscriptionPayments()
            ->where('status', 'pending')
            ->whereNotNull('snap_token')
            ->latest()
            ->first();

        $paymentWasReused = (bool) $payment;
        if ($payment) {
            try {
                $payment = $this->midtrans->syncFromGateway($payment);
            } catch (\Throwable $exception) {
                // Keep the existing Snap transaction usable if the status API
                // is temporarily unavailable; the browser query is not trusted.
                report($exception);
            }

            $member->refresh();
            if ($member->hasActiveSubscription()) {
                return view('member.subscription-payment', [
                    'member' => $member,
                    'payment' => null,
                    'error' => null,
                    'paymentWasReused' => false,
                ]);
            }
        }

        $error = null;
        if (! $payment || $payment->status !== 'pending' || ! $payment->snap_token) {
            try {
                $payment = $this->midtrans->createMonthlySubscription($member);
                $paymentWasReused = false;
            } catch (\Throwable $exception) {
                report($exception);
                $error = $exception->getMessage();
            }
        }

        return view('member.subscription-payment', compact('member', 'payment', 'error', 'paymentWasReused'));
    }

    public function retry(): RedirectResponse
    {
        $member = Auth::user()->member;

        $member->subscriptionPayments()->where('status', 'pending')->update(['status' => 'expired']);

        return redirect()->route('member.payment.show');
    }

    public function notification(Request $request): JsonResponse
    {
        $payment = $this->midtrans->handleNotification($request->all());

        if (! $payment) {
            return response()->json(['message' => 'Invalid payment notification.'], 403);
        }

        return response()->json(['message' => 'Notification processed.']);
    }
}
