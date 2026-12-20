<?php

namespace App\Services;

use App\Models\Member;
use App\Models\SubscriptionPayment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class MidtransService
{
    public function createMonthlySubscription(Member $member): SubscriptionPayment
    {
        $this->ensureConfigured();

        $payment = SubscriptionPayment::create([
            'member_id' => $member->id,
            'order_id' => 'PF-MEM-' . Str::uuid(),
            'amount' => $this->monthlyPrice(),
            'status' => 'pending',
        ]);

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->withBasicAuth(config('services.midtrans.server_key'), '')
                ->post($this->snapUrl(), [
                    'transaction_details' => [
                        'order_id' => $payment->order_id,
                        'gross_amount' => $payment->amount,
                    ],
                    'item_details' => [[
                        'id' => 'monthly-membership',
                        'price' => $payment->amount,
                        'quantity' => 1,
                        'name' => 'Planet Fitness Membership - 1 Bulan',
                    ]],
                    'customer_details' => [
                        'first_name' => $member->full_name,
                        'email' => $member->user?->email,
                        'phone' => $member->phone,
                    ],
                    'callbacks' => [
                        'finish' => route('member.payment.show'),
                    ],
                    'notification_url' => route('midtrans.notification'),
                ]);

            if (! $response->successful() || ! $response->json('token') || ! $response->json('redirect_url')) {
                $gatewayMessage = data_get($response->json(), 'error_messages.0')
                    ?? data_get($response->json(), 'message')
                    ?? 'Respons token tidak valid.';

                Log::error('Midtrans Snap token creation failed.', [
                    'order_id' => $payment->order_id,
                    'status' => $response->status(),
                    'response' => $response->json(),
                    'sandbox' => ! config('services.midtrans.is_production'),
                ]);

                throw new RuntimeException("Midtrans menolak transaksi ({$response->status()}): {$gatewayMessage}");
            }

            $payment->update([
                'snap_token' => $response->json('token'),
                'snap_redirect_url' => $response->json('redirect_url'),
            ]);

            return $payment->fresh();
        } catch (\Throwable $exception) {
            $payment->update(['status' => 'failed']);
            throw $exception;
        }
    }

    public function handleNotification(array $payload): ?SubscriptionPayment
    {
        $orderId = (string) ($payload['order_id'] ?? '');
        $statusCode = (string) ($payload['status_code'] ?? '');
        $grossAmount = (string) ($payload['gross_amount'] ?? '');
        $signature = (string) ($payload['signature_key'] ?? '');
        $serverKey = (string) config('services.midtrans.server_key');

        $expectedSignature = hash('sha512', $orderId . $statusCode . $grossAmount . $serverKey);
        if ($orderId === '' || $serverKey === '' || ! hash_equals($expectedSignature, $signature)) {
            return null;
        }

        $payment = SubscriptionPayment::with('member')->where('order_id', $orderId)->first();
        if (! $payment) {
            return null;
        }

        // The signed notification must also match the amount created for this
        // membership order; a different amount must never activate access.
        if ((int) (float) $grossAmount !== $payment->amount) {
            return null;
        }

        $transactionStatus = (string) ($payload['transaction_status'] ?? 'pending');
        return $this->applyGatewayStatus($payment, $transactionStatus, $payload);
    }

    public function syncFromGateway(SubscriptionPayment $payment): SubscriptionPayment
    {
        $this->ensureConfigured();

        $response = Http::acceptJson()
            ->withBasicAuth(config('services.midtrans.server_key'), '')
            ->connectTimeout(5)
            ->timeout(10)
            ->get($this->statusUrl($payment->order_id));

        if (! $response->successful()) {
            throw new RuntimeException('Midtrans gagal memeriksa status transaksi.');
        }

        $payload = $response->json();
        if (($payload['order_id'] ?? null) !== $payment->order_id
            || (int) (float) ($payload['gross_amount'] ?? 0) !== (int) $payment->amount) {
            throw new RuntimeException('Data status transaksi Midtrans tidak cocok dengan transaksi membership.');
        }

        return $this->applyGatewayStatus(
            $payment,
            (string) ($payload['transaction_status'] ?? 'pending'),
            $payload,
        );
    }

    private function applyGatewayStatus(SubscriptionPayment $payment, string $transactionStatus, array $payload): SubscriptionPayment
    {
        $isPaid = $transactionStatus === 'settlement'
            || ($transactionStatus === 'capture' && ($payload['fraud_status'] ?? 'accept') === 'accept');

        return DB::transaction(function () use ($payment, $transactionStatus, $payload, $isPaid) {
            $lockedPayment = SubscriptionPayment::with('member')
                ->whereKey($payment->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            // Midtrans may deliver the same successful status more than once.
            // Apply a membership extension only on the first transition to paid.
            if ($lockedPayment->status === 'paid') {
                return $lockedPayment;
            }

            $lockedPayment->update([
                'status' => $isPaid ? 'paid' : $transactionStatus,
                'payment_type' => $payload['payment_type'] ?? null,
                'paid_at' => $isPaid ? now() : null,
                'gateway_payload' => $payload,
            ]);

            if ($isPaid && $lockedPayment->member) {
                $member = Member::whereKey($lockedPayment->member_id)->lockForUpdate()->firstOrFail();
                $startsAt = $member->subscription_expires_at && $member->subscription_expires_at->isFuture()
                    ? $member->subscription_expires_at
                    : now();

                $member->update([
                    'subscription_type' => 'premium',
                    'subscription_expires_at' => $startsAt->copy()->addMonth(),
                ]);
            }

            return $lockedPayment->fresh('member');
        });
    }

    public function monthlyPrice(): int
    {
        return (int) config('services.midtrans.monthly_price');
    }

    private function ensureConfigured(): void
    {
        if (! config('services.midtrans.server_key') || ! config('services.midtrans.client_key')) {
            throw new RuntimeException('MIDTRANS_SERVER_KEY atau MIDTRANS_CLIENT_KEY belum diatur di server.');
        }
    }

    private function snapUrl(): string
    {
        return config('services.midtrans.is_production')
            ? 'https://app.midtrans.com/snap/v1/transactions'
            : 'https://app.sandbox.midtrans.com/snap/v1/transactions';
    }

    private function statusUrl(string $orderId): string
    {
        $baseUrl = config('services.midtrans.is_production')
            ? 'https://api.midtrans.com/v2'
            : 'https://api.sandbox.midtrans.com/v2';

        return $baseUrl . '/' . rawurlencode($orderId) . '/status';
    }
}
