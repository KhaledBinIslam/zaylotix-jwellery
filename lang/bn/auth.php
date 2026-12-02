<?php

/*
 * Bangla sign-in messages. The sign-in page is shown to people who are not signed in yet, so its locale is the
 * product default (Bangla) — without this file a wrong password produced an English sentence in a Bangla screen.
 * (App\Http\Middleware\SetLocaleFromUser picks the locale; a missing key falls back to the framework's English text.)
 */
return [
    'failed' => 'ফোন নম্বর/ইমেইল অথবা পাসওয়ার্ড ভুল।',
    'password' => 'পাসওয়ার্ড ভুল।',
    'throttle' => 'অনেকবার ভুল চেষ্টা হয়েছে। অনুগ্রহ করে :seconds সেকেন্ড পরে আবার চেষ্টা করুন।',
];
