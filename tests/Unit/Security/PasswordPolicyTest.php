<?php

namespace Tests\Unit\Security;

use App\Support\Security\PasswordPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PasswordPolicyTest extends TestCase
{
    public static function strong(): array
    {
        return [
            'mixed, 4 classes' => ['Tr1ckyGold#Pass'],
            'long passphrase-ish' => ['Kolkata-Bridge-84-Sunset'],
            'exactly the minimum' => ['Abcdef123!xy'],
        ];
    }

    #[DataProvider('strong')]
    public function test_strong_passwords_pass(string $password): void
    {
        $this->assertSame([], PasswordPolicy::violations($password), implode('; ', PasswordPolicy::violations($password)));
        $this->assertTrue(PasswordPolicy::passes($password));
    }

    public static function weak(): array
    {
        return [
            'the old seeded default' => ['password'],
            'default plus digits' => ['password1234'],
            'too short' => ['Short1!a'],
            'one char class only' => ['alllowercaseletters'],
            'two char classes only' => ['alllowercase12345'],
            'contains product name' => ['Zaylotix@2026Rocks'],
            'contains legacy db name' => ['Byapari#Secret99'],
            'contains "jewellery"' => ['MyJewellery#2026'],
            'repeated run' => ['Xyzzzz9!Qwerty12'],
            'numeric sequence' => ['1234567890123'],
            'empty' => [''],
        ];
    }

    #[DataProvider('weak')]
    public function test_weak_passwords_are_rejected(string $password): void
    {
        $this->assertNotSame([], PasswordPolicy::violations($password), "'{$password}' should have been rejected");
        $this->assertFalse(PasswordPolicy::passes($password));
    }

    public function test_password_may_not_contain_the_users_own_name_or_email(): void
    {
        $this->assertNotSame([], PasswordPolicy::violations('Rahim-Uddin#4821', ['Rahim Uddin', 'rahim', 'uddin']));
        $this->assertNotSame([], PasswordPolicy::violations('owner@Shop#9921', ['owner']));
        // very short personal terms are ignored (a 2-letter name must not forbid every password containing it)
        $this->assertSame([], PasswordPolicy::violations('Tr1ckyGold#Pass', ['Al']));
    }

    public function test_violations_are_human_readable_and_specific(): void
    {
        $v = PasswordPolicy::violations('abc');
        $this->assertContains('must be at least '.PasswordPolicy::MIN_LENGTH.' characters long', $v);
    }
}
