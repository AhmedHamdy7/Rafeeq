<?php

namespace App\Domains\Trip\Support;

use App\Domains\Notification\Support\FcmPushSender;
use App\Domains\Trip\Contracts\LiveActivitySender;
use App\Domains\Trip\Models\LiveActivity;

final readonly class FcmLiveActivitySender implements LiveActivitySender
{
    public function __construct(private FcmPushSender $fcm) {}

    public function send(LiveActivity $activity, array $content, bool $end): void
    {
        $collapse = "live-{$activity->getKey()}";

        if ($activity->platform === 'ios') {
            if ($activity->fcm_token === null) {
                return;
            }

            $this->fcm->sendMessage([
                'token' => $activity->fcm_token,
                'apns' => [
                    'live_activity_token' => $activity->push_token,
                    'headers' => ['apns-priority' => '10', 'apns-collapse-id' => $collapse],
                    'payload' => ['aps' => [
                        'timestamp' => now()->getTimestamp(),
                        'event' => $end ? 'end' : 'update',
                        'content-state' => (object) $content,
                    ]],
                ],
            ]);

            return;
        }

        $this->fcm->sendMessage([
            'token' => $activity->push_token,
            'data' => [
                'type' => 'live_activity',
                'event' => $end ? 'end' : 'update',
                'activityId' => (string) $activity->getKey(),
                'content' => (string) json_encode($content),
            ],
            'android' => ['priority' => 'high', 'collapse_key' => $collapse],
        ]);
    }
}
