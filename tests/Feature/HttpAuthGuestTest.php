<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature;

use App\Facades\LibrenmsConfig;
use App\Models\User;
use App\Providers\LegacyUserProvider;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Authentication\LegacyAuth;
use LibreNMS\Tests\DBTestCase;

final class HttpAuthGuestTest extends DBTestCase
{
    use DatabaseTransactions;

    private string $originalMechanism;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalMechanism = LibrenmsConfig::get('auth_mechanism');
        LibrenmsConfig::set('auth_mechanism', 'http-auth');
        LibrenmsConfig::set('http_auth_guest', 'guest');
        LegacyAuth::reset();
    }

    protected function tearDown(): void
    {
        LibrenmsConfig::set('auth_mechanism', $this->originalMechanism);
        LibrenmsConfig::set('http_auth_guest', null);
        LegacyAuth::reset();
        parent::tearDown();
    }

    public function testUnknownUserIsLoggedInAsTheGuest(): void
    {
        $guest = User::factory()->create(['username' => 'guest', 'auth_type' => 'http-auth']);
        $users = User::count();

        $found = new LegacyUserProvider()->retrieveByCredentials(['username' => 'alice']);

        $this->assertInstanceOf(User::class, $found);
        $this->assertSame($guest->user_id, $found->user_id);
        $this->assertSame('guest', $found->username);
        $this->assertSame($users, User::count());
    }

    public function testKnownUserIsLoggedInAsThemselves(): void
    {
        User::factory()->create(['username' => 'guest', 'auth_type' => 'http-auth']);
        $bob = User::factory()->create(['username' => 'bob', 'auth_type' => 'http-auth']);

        $found = new LegacyUserProvider()->retrieveByCredentials(['username' => 'bob']);

        $this->assertSame($bob->getAuthIdentifier(), $found?->getAuthIdentifier());
    }

    public function testUnknownUserIsRejectedWithoutAGuest(): void
    {
        LibrenmsConfig::set('http_auth_guest', null);

        $this->assertNull(new LegacyUserProvider()->retrieveByCredentials(['username' => 'alice']));
    }
}
