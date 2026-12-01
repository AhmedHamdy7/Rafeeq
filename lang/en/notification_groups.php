<?php

return [
    'sections' => [
        'passenger' => 'Riding',
        'driver' => 'Driving',
    ],
    'subsections' => [
        'rides' => 'Rides',
        'requests_routes' => 'Requests and routes',
        'drives' => 'Drives',
        'riders' => 'Riders',
        'money_account' => 'Money and account',
    ],
    'groups' => [
        'ride_day' => ['label' => 'Ride day', 'description' => 'Leave now, driver on the way, at the pickup'],
        'evening_before' => ['label' => 'Evening before', 'description' => 'Riding tomorrow? Who is coming tomorrow'],
        'driver_answers' => ['label' => 'Answers from drivers', 'description' => 'Accepted, new pickup, a seat opened'],
        'watched_routes' => ['label' => 'Watched routes', 'description' => 'A trip on a route you watch'],
        'messages' => ['label' => 'Messages', 'description' => 'Chat, YuGo support and ratings'],
        'fees_warnings' => ['label' => 'Fees and warnings', 'description' => 'Fees, warnings and their decisions'],
        'reminders' => ['label' => 'Reminders', 'description' => 'Finishing sign-up, your first trip and getting back to YuGo'],
        'news' => ['label' => 'News and tips', 'description' => 'News from YuGo and app updates'],
        'drive_day' => ['label' => 'Drive day', 'description' => 'Leave reminder, riders’ changes, a rider can’t come'],
        'new_requests' => ['label' => 'New requests', 'description' => 'Accept or decline from the notification'],
        'riders_answers' => ['label' => 'Riders’ answers', 'description' => 'Suggested pickups, new times, waiting list'],
        'yugo_fee' => ['label' => 'YuGo fee', 'description' => 'Due Friday, payment checked'],
        'papers' => ['label' => 'Papers', 'description' => '30 and 7 days before one ends'],
    ],
];
