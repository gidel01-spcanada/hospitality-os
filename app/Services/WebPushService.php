<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Throwable;

class WebPushService
{
    public function send(User $user, array $payload): int
    {
        $publicKey = (string) config('services.web_push.public_key');
        $privateKey = (string) config('services.web_push.private_key');
        if ($publicKey === '' || $privateKey === '') {
            return 0;
        }

        try {
            $webPush = WebPush::create([
                'VAPID' => [
                    'subject' => (string) config('services.web_push.subject'),
                    'publicKey' => $publicKey,
                    'privateKey' => $privateKey,
                ],
                'automaticPadding' => true,
            ]);
        } catch (Throwable $exception) {
            Log::error('Web Push configuration failed.', ['user_id' => $user->id, 'exception' => $exception]);

            return 0;
        }

        $subscriptions = $user->pushSubscriptions()->get();
        foreach ($subscriptions as $stored) {
            $webPush->queueNotification(
                Subscription::create([
                    'endpoint' => $stored->endpoint,
                    'keys' => ['p256dh' => $stored->public_key, 'auth' => $stored->auth_token],
                ]),
                json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            );
        }

        $sent = 0;
        foreach ($webPush->flush() as $report) {
            if ($report->isSuccess()) {
                $sent++;

                continue;
            }
            if ($report->isSubscriptionExpired()) {
                $user->pushSubscriptions()
                    ->where('endpoint_hash', hash('sha256', $report->getEndpoint()))
                    ->delete();
            }
        }

        return $sent;
    }
}
