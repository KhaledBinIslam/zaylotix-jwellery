<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesShops;
use Tests\TestCase;

/**
 * The sign-in page is shown to people who are not signed in yet, so it speaks the product default (Bangla).
 * A wrong password or a lapsed subscription must not produce an English sentence in the middle of a Bangla screen.
 */
class LoginMessagesTest extends TestCase
{
    use RefreshDatabase, CreatesShops;

    public function test_a_wrong_password_is_reported_in_bangla(): void
    {
        [, $owner] = $this->createShopWithOwner([], ['password' => 'Tr1ckyGold#Pass']);

        $this->post('/login', ['login' => $owner->phone, 'password' => 'wrong-password'])
            ->assertSessionHasErrors(['login' => 'ফোন নম্বর/ইমেইল অথবা পাসওয়ার্ড ভুল।']);
    }

    public function test_too_many_attempts_are_reported_in_bangla_with_the_wait_time(): void
    {
        [, $owner] = $this->createShopWithOwner([], ['password' => 'Tr1ckyGold#Pass']);

        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['login' => $owner->phone, 'password' => 'wrong-password']);
        }

        $errors = $this->post('/login', ['login' => $owner->phone, 'password' => 'wrong-password'])
            ->assertSessionHasErrors('login')
            ->baseResponse->getSession()->get('errors')->get('login');

        $this->assertStringContainsString('অনেকবার ভুল চেষ্টা হয়েছে', $errors[0]);
        $this->assertMatchesRegularExpression('/\d+ সেকেন্ড/u', $errors[0]);
    }

    public function test_a_lapsed_subscription_is_reported_in_bangla(): void
    {
        [, $owner] = $this->createShopWithOwner(['subscription_expiry' => now()->subDay()->toDateString()], ['password' => 'Tr1ckyGold#Pass']);

        $this->post('/login', ['login' => $owner->phone, 'password' => 'Tr1ckyGold#Pass'])
            ->assertSessionHasErrors(['login' => 'আপনার সাবস্ক্রিপশন বন্ধ আছে। অনুগ্রহ করে অ্যাডমিনের সাথে যোগাযোগ করুন।']);
        $this->assertGuest('web');
    }
}
