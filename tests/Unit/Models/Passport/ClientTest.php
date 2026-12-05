<?php

namespace Tests\Unit\Models\Passport;

use App\Models\Passport\Client;
use Illuminate\Contracts\Auth\Authenticatable;
use Mockery;
use PHPUnit\Framework\TestCase;

class ClientTest extends TestCase
{
    public function test_first_party_client_skips_authorization_prompt(): void
    {
        $client = new Client;
        $client->forceFill(['owner_id' => null]);

        $this->assertTrue($client->skipsAuthorization(Mockery::mock(Authenticatable::class), []));
    }

    public function test_owned_client_does_not_skip_authorization_prompt(): void
    {
        $client = new Client;
        $client->forceFill(['owner_id' => 'user-uuid']);

        $this->assertFalse($client->skipsAuthorization(Mockery::mock(Authenticatable::class), []));
    }
}
