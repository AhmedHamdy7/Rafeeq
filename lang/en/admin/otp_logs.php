<?php

// Sign-in codes report: what happened to every code requested in the last days.
return [
    'title' => 'Sign-in codes',
    'sub' => 'Every sign-in code requested, and what became of it. Sent through: :driver. The code itself is never stored or shown.',
    'ranges' => ['today' => 'Today', '24h' => 'Last 24 hours', '7d' => 'Last 7 days'],
    'status' => 'Status',
    'all_statuses' => 'All statuses',
    'statuses' => [
        'verified' => 'Signed in',
        'pending' => 'Waiting',
        'expired' => 'Not used',
        'blocked' => 'Blocked',
    ],
    'purposes' => [
        'authentication' => 'Sign in',
        'phone_change' => 'Change phone',
        'high_risk_action' => 'Confirm an action',
    ],
    'search' => 'Full phone number, e.g. 01112345678',
    'bad_phone' => 'That is not a phone number.',
    'none' => 'No codes requested in this period.',
    'none_for_phone' => 'This number asked for no code in this period.',
    'cards' => [
        'total' => 'Codes requested',
        'verified' => 'Signed in',
        'unused' => 'Not used',
        'blocked' => 'Blocked (too many wrong codes)',
        'unsent' => 'Not handed to Akedly',
    ],
    'cols' => [
        'when' => 'When',
        'phone' => 'Number',
        'purpose' => 'For',
        'status' => 'Status',
        'attempts' => 'Attempts',
        'reference' => 'Akedly reference',
    ],
    'after' => 'after :seconds s',
    'resends' => '{1} resent once|[2,*] resent :count times',
    'not_sent' => 'Not sent',
    'retention' => 'Codes are kept for 7 days, then deleted. Search with the full number to see one member’s codes; numbers are shown masked. Look a reference up in Akedly’s dashboard to see how the message was delivered.',
];
