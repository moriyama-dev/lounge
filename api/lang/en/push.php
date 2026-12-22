<?php

/*
 * Web Push copy. Keep the key structure identical to ja/push.php.
 * :name placeholders are filled from the notification's data (App\Services\PushNotifier::payload).
 */
return [
    'message_received' => [
        'title' => 'Message from :sender_name',
        'body' => '[:project_title] :excerpt',
    ],
    'dm_received' => [
        'title' => 'Message from :sender_name',
        'body' => '[Direct] :excerpt',
    ],
    'task_pending_review' => [
        'title' => 'Review requested',
        'body' => '":task_title" is waiting for your review',
    ],
    'task_approved' => [
        'title' => 'Task approved',
        'body' => '":task_title"',
    ],
    'task_rejected' => [
        'title' => 'Changes requested',
        'body' => '":task_title" :comment',
    ],
    'request_created' => [
        'title' => 'New request',
        'body' => ':company_name: ":request_title"',
    ],
    'request_started' => [
        'title' => 'Work has started',
        'body' => '":request_title"',
    ],
    'request_delivered' => [
        'title' => 'Ready for your review',
        'body' => '":request_title" has been delivered',
    ],
    'request_revision' => [
        'title' => 'Revision requested',
        'body' => '":request_title" :excerpt',
    ],
    'request_approved' => [
        'title' => 'Request completed',
        'body' => '":request_title" was approved',
    ],
    'request_comment' => [
        'title' => 'Comment from :actor_name',
        'body' => '":request_title" :excerpt',
    ],
    'request_on_hold' => [
        'title' => 'Request put on hold',
        'body' => '":request_title" :excerpt',
    ],
    'request_cancelled' => [
        'title' => 'Request cancelled',
        'body' => '":request_title"',
    ],
    'queue_paused' => [
        'title' => 'Request queue paused',
        'body' => ':company_name :excerpt',
    ],
    'queue_resumed' => [
        'title' => 'Request queue resumed',
        'body' => ':company_name',
    ],
    'testimonial_received' => [
        'title' => 'New testimonial (:rating★)',
        'body' => ':company_name: :excerpt',
    ],
    'testimonial_updated' => [
        'title' => 'Testimonial edited (:rating★)',
        'body' => ':company_name: :excerpt',
    ],
    'testimonial_deleted' => [
        'title' => 'Testimonial withdrawn',
        'body' => ':company_name: :excerpt',
    ],
    'invitation_accepted' => [
        'title' => 'A new client joined from an invitation',
        'body' => ':actor_name (:email) at :company_name',
    ],
    'own_passkey_added' => [
        'title' => 'A passkey was added to your account',
        'body' => 'Device: :device. If this wasn\'t you, contact Takumi Web Services right away.',
    ],
    'passkey_added' => [
        'title' => 'A passkey was added',
        'body' => ':actor_name (:email) added ":device"',
    ],
    'own_email_changed' => [
        'title' => 'Your sign-in email address was changed',
        'body' => 'New address: :email. If this wasn\'t you, contact Takumi Web Services right away.',
    ],
    'email_changed' => [
        'title' => 'An email address was changed',
        'body' => ':actor_name: :old_email → :email',
    ],
    'login_help' => [
        'title' => 'A client can\'t sign in',
        'body' => ':actor_name (:email). Send them a passkey link.',
    ],
    'own_password_changed' => [
        'title' => 'Your password was changed',
        'body' => 'If this wasn\'t you, sign in with your passkey and change it right away.',
    ],
    'passkey_link_used' => [
        'title' => 'A passkey link was used',
        'body' => 'A passkey was added to :actor_name (:email)',
    ],
    'referral_received' => [
        'title' => 'New referral',
        'body' => ':referred_name, from :company_name',
    ],
    'invoice_sent' => [
        'title' => 'New invoice',
        'body' => 'Invoice :invoice_number',
    ],
    'invoice_paid' => [
        'title' => 'Payment received',
        'body' => 'Your receipt for invoice :invoice_number is ready',
    ],
    // body_dm: a meeting started from the one-to-one chat (no project name).
    'call_scheduled' => [
        'title' => 'Meeting scheduled',
        'body' => ':host_name · :at (:project_title)',
        'body_dm' => ':host_name · :at',
    ],
    'call_incoming' => [
        'title' => ':host_name is inviting you to a meeting',
        'body' => ':project_title — tap to join',
        'body_dm' => 'Tap to join',
    ],
    'subscription_created' => [
        'title' => 'Subscription',
        'body' => 'Please add a payment method for ":subscription_name"',
    ],
    'subscription_started' => [
        'title' => 'Subscription started',
        'body' => '":subscription_name"',
    ],
    'subscription_canceled' => [
        'title' => 'Subscription canceled',
        'body' => '":subscription_name"',
    ],
    'subscription_payment_failed' => [
        'title' => 'Payment failed',
        'body' => '":subscription_name" :amount',
    ],
    'subscription_amount_changed' => [
        'title' => 'Subscription amount changing',
        'body' => '":subscription_name" will be :amount (before tax) from the next payment',
    ],
    'subscription_bank_failed' => [
        'title' => 'Bank account not verified',
        'body' => '":subscription_name" — please register your bank account again',
    ],
    'subscription_bank_reminder' => [
        'title' => 'Bank account still not verified',
        'body' => '":subscription_name" — waiting for the micro-deposit amounts',
    ],
    'test' => [
        'title' => 'Test notification',
        'body' => 'This device can receive notifications',
    ],
];
