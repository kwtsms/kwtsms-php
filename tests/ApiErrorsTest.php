<?php

namespace KwtSMS\Tests;

use KwtSMS\ApiErrors;
use KwtSMS\KwtSMS;
use PHPUnit\Framework\TestCase;

/**
 * Mocks the remote API post method to simulate gateway behavior and HTTP codes.
 */
class MockKwtSMS extends KwtSMS
{
    /** @var array<string, mixed> */
    public $mockResponse = [];

    /**
     * Override API post request behavior
     * @param string $endpoint
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    protected function post(string $endpoint, array $payload): array
    {
        return ApiErrors::enrichError($this->mockResponse);
    }
}

// sends use KWTSMS_TEST_NUMBER via the TestNumber trait (skip when
// unset) instead of a hardcoded sample number; post() is mocked, no network.
class ApiErrorsTest extends TestCase
{
    use TestNumber;

    /** @var MockKwtSMS */
    private $client;

    protected function setUp(): void
    {
        $this->client = new MockKwtSMS('php_username', 'php_password', 'TEST', true);
    }

    public function testAuthenticationError(): void
    {
        // Injecting an ERR003 response globally
        $this->client->mockResponse = [
            'result' => 'ERROR',
            'code' => 'ERR003',
            'description' => 'Wrong API username or password.',
        ];

        // Ensure Verify parses auth error properly
        [$ok, $bal, $err] = $this->client->verify();

        $this->assertFalse($ok);
        $this->assertSame(0.0, $bal);
        $this->assertStringContainsString('These are your API credentials', $err);

        // Send handles credentials correctly
        $result = $this->client->send($this->kwtTestNumber(), 'Hello Password Mismatch');

        $this->assertSame('ERROR', $result['result']);
        $this->assertSame('ERR003', $result['code']);
        $this->assertStringContainsString('These are your API credentials', $result['action']);
    }

    public function testCountryNotCovered(): void
    {
        $this->client->mockResponse = [
            'result' => 'ERROR',
            'code' => 'ERR026',
        ];

        $result = $this->client->send($this->kwtTestNumber(), 'Testing out of bounds');

        $this->assertSame('ERROR', $result['result']);
        $this->assertSame('ERR026', $result['code']);
        $this->assertStringContainsString('enable the destination country', $result['action']);
    }

    public function testInvalidNumberReturned(): void
    {
        $this->client->mockResponse = [
            'result' => 'ERROR',
            'code' => 'ERR025',
        ];

        $result = $this->client->send($this->kwtTestNumber(), 'Test Invalid');

        $this->assertSame('ERROR', $result['result']);
        $this->assertSame('ERR025', $result['code']);
        $this->assertStringContainsString('country code', $result['action']);
    }

    public function testZeroBalance(): void
    {
        $this->client->mockResponse = [
            'result' => 'ERROR',
            'code' => 'ERR010',
        ];

        $result = $this->client->send($this->kwtTestNumber(), 'Test Broke');

        $this->assertSame('ERROR', $result['result']);
        $this->assertSame('ERR010', $result['code']);
        $this->assertStringContainsString('Recharge credits at kwtsms.com', $result['action']);
    }

    public function testIpBlacklisted(): void
    {
        $this->client->mockResponse = [
            'result' => 'ERROR',
            'code' => 'ERR024',
        ];

        $result = $this->client->send($this->kwtTestNumber(), 'Test IP lockdown');

        $this->assertSame('ERROR', $result['result']);
        $this->assertSame('ERR024', $result['code']);
        $this->assertStringContainsString('disable IP lockdown', $result['action']);
    }

    public function testRateLimiting(): void
    {
        $this->client->mockResponse = [
            'result' => 'ERROR',
            'code' => 'ERR028',
        ];

        $result = $this->client->send($this->kwtTestNumber(), 'Test flood');

        $this->assertSame('ERROR', $result['result']);
        $this->assertSame('ERR028', $result['code']);
        // ERR028 action no longer states a fixed 15 s window.
        $this->assertStringContainsString('10 seconds by default', $result['action']);
    }

    public function testSenderIdBanned(): void
    {
        $this->client->mockResponse = [
            'result' => 'ERROR',
            'code' => 'ERR008',
        ];

        $result = $this->client->send($this->kwtTestNumber(), 'Spammer alert');

        $this->assertSame('ERROR', $result['result']);
        $this->assertSame('ERR008', $result['code']);
        $this->assertStringContainsString('Check your registered sender IDs', $result['action']);
    }

    public function testUnknownApiErrorCode(): void
    {
        $this->client->mockResponse = [
            'result' => 'ERROR',
            'code' => 'ERR999',
            'description' => 'The server is on fire', // Some unique API error we don't know
        ];

        $result = $this->client->send($this->kwtTestNumber(), 'Hello API Future');

        // Doesn't explode. Bubble up the code gracefully
        $this->assertSame('ERROR', $result['result']);
        $this->assertSame('ERR999', $result['code']);
        $this->assertSame('The server is on fire', $result['description']);
        // No action required (we don't map unknowns per the PRD)
        $this->assertArrayNotHasKey('action', $result);
    }

    // ERR034-ERR036 added from the API documentation
    public function testErr034To036HaveDescriptionAndAction(): void
    {
        foreach (['ERR034', 'ERR035', 'ERR036'] as $code) {
            $r = ApiErrors::enrichError(['result' => 'ERROR', 'code' => $code]);
            $this->assertNotEmpty($r['description'], $code);
            $this->assertNotEmpty($r['action'], $code);
        }
        $r = ApiErrors::enrichError(['result' => 'ERROR', 'code' => 'ERR034']);
        $this->assertSame('Your IP is a banned proxy or VPN.', $r['description']);
    }

    // ERR037 (HTTPS required) added
    public function testErr037HttpsRequired(): void
    {
        $r = ApiErrors::enrichError(['result' => 'ERROR', 'code' => 'ERR037']);
        $this->assertStringContainsString('https://www.kwtsms.com/API/', $r['action']);
    }

    public function testErr038BlockedNumber(): void
    {
        $r = ApiErrors::enrichError(['result' => 'ERROR', 'code' => 'ERR038']);
        $this->assertSame('The number does not accept SMS from kwtSMS. Nothing was charged. Do not send to this number again.', $r['action']);
    }
}
