<?php

// Account emails (App\Services\AccountMailer). Plain text.
return [
    'email_change' => [
        'subject' => '[:app] Confirm your email address',
        'body' => "Hello :name,\n\nWe received a request to change your :app sign-in email address to this address (:email).\n\nOpen the link below and enter the 6-digit code shown on the screen where you made the request.\n\n:url\n\n- The link expires in :minutes minutes.\n- After :attempts wrong codes, this link stops working.\n- If you didn't request this, you can ignore this email. Nothing changes without the code.\n\n:app",
    ],
    'email_changed' => [
        'subject' => '[:app] Your sign-in email address was changed',
        'body' => "Hello :name,\n\nYour :app sign-in email address was changed to :email (:time).\nWe'll use the new address from now on.\n\nIf this wasn't you, contact :app right away.\n\n:app",
    ],
    'password_reset' => [
        'subject' => '[:app] Reset your password',
        'body' => "Hello :name,\n\nUse the link below to set a new password for :app.\n\n:url\n\n- The link expires in :minutes minutes and works once.\n- Resetting signs you out on all other devices.\n- If you didn't request this, you can ignore this email. Your password won't change.\n\n:app",
    ],
    'password_changed' => [
        'subject' => '[:app] Your password was changed',
        'body' => "Hello :name,\n\nYour :app password was changed (:time).\n\nIf this wasn't you, sign in with your passkey and change it, or contact :app right away.\n\n:app",
    ],
];
