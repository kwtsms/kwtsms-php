<?php

namespace KwtSMS\Tests;

use KwtSMS\ApiErrors;
use KwtSMS\KwtSMS;
use PHPUnit\Framework\TestCase;

/**
 * Tracks every post() call and returns queued mock responses.
 * Falls back to a generic OK response when the queue is exhausted.
 */
class TrackingMockKwtSMS extends KwtSMS
{
    /** @var array<int, array<string, mixed>> */
    public $calls = [];

    /** @var array<int, array<string, mixed>> */
    public $mockResponses = [];

    protected function post(string $endpoint, array $payload): array
    {
        $this->calls[] = ['endpoint' => $endpoint, 'payload' => $payload];

        if (!empty($this->mockResponses)) {
            return ApiErrors::enrichError(array_shift($this->mockResponses));
        }

        return ApiErrors::enrichError([
            'result' => 'OK',
            'msg-id' => 'DEFAULT_MSG_ID',
            'available' => 100.0,
            'purchased' => 1000.0,
            'points-charged' => 1.0,
            'balance-after' => 99.0,
        ]);
    }
}

// sample numbers removed; tests that pass a number through validate()
// read KWTSMS_TEST_NUMBER via the TestNumber trait (skip when unset), pass-through fields and
// early-return tests use the placeholder, bulk tests keep generated numbers (post() mocked,
// never the network).
class KwtSMSClientTest extends TestCase
{
    use TestNumber;

    /** @var TrackingMockKwtSMS */
    private $client;

    protected function setUp(): void
    {
        // Empty log_file disables logging so tests don't write files
        $this->client = new TrackingMockKwtSMS('php_username', 'php_password', 'TEST', true, '');
    }

    // -----------------------------------------------------------------------
    // validate()
    // -----------------------------------------------------------------------

    public function testValidateAllValid(): void
    {
        $result = $this->client->validate([$this->kwtTestNumber(), $this->kwtOtherTestNumber()]);

        $this->assertSame(2, $result['ok']);
        $this->assertSame(0, $result['er']);
        $this->assertSame(2, $result['nr']);
        $this->assertEmpty($result['rejected']);
        $this->assertSame('', $result['error']);
        $this->assertCount(2, $result['_valid_list']);
    }

    public function testValidateAllInvalid(): void
    {
        $result = $this->client->validate(['abc', 'not-a-phone']);

        $this->assertSame(0, $result['ok']);
        $this->assertSame(2, $result['er']);
        $this->assertCount(2, $result['rejected']);
        $this->assertStringContainsString('2 invalid', $result['error']);
        $this->assertEmpty($result['_valid_list']);
    }

    public function testValidateMixed(): void
    {
        $result = $this->client->validate([$this->kwtTestNumber(), 'bad@email.com', '712345678']);

        $this->assertSame(2, $result['ok']);
        $this->assertSame(1, $result['er']);
        $this->assertCount(1, $result['rejected']);
        $this->assertSame('bad@email.com', $result['rejected'][0]['number']);
    }

    public function testValidateCommaStringInput(): void
    {
        $result = $this->client->validate($this->kwtTestNumber() . ',' . $this->kwtOtherTestNumber());

        $this->assertSame(2, $result['ok']);
        $this->assertSame(0, $result['er']);
    }

    public function testValidateRawResultsShape(): void
    {
        $result = $this->client->validate($this->kwtTestNumber());

        $this->assertArrayHasKey('raw', $result);
        $this->assertCount(1, $result['raw']);
        $this->assertArrayHasKey('phone', $result['raw'][0]);
        $this->assertArrayHasKey('valid', $result['raw'][0]);
        $this->assertArrayHasKey('normalized', $result['raw'][0]);
    }

    // -----------------------------------------------------------------------
    // send() edge cases
    // -----------------------------------------------------------------------

    public function testSendNoValidNumbersReturnsErr006(): void
    {
        $result = $this->client->send('abc', 'Test message');

        $this->assertSame('ERROR', $result['result']);
        $this->assertSame('ERR006', $result['code']);
        $this->assertArrayHasKey('invalid', $result);
        $this->assertCount(1, $result['invalid']);
    }

    public function testSendEmptyMessageReturnsErr009(): void
    {
        $result = $this->client->send($this->kwtTestNumber(), '');

        $this->assertSame('ERROR', $result['result']);
        $this->assertSame('ERR009', $result['code']);
        // Truly empty input: description must NOT mention cleaning
        $this->assertStringNotContainsString('cleaning', (string) ($result['description'] ?? ''));
    }

    public function testSendEmojiOnlyMessageReturnsErr009WithCleaningDescription(): void
    {
        // Emoji-only message becomes empty after clean_message(): ERR009 fires locally,
        // no API call made, and description explains WHY it is empty.
        $result = $this->client->send($this->kwtTestNumber(), '😀🔥');

        $this->assertSame('ERROR', $result['result']);
        $this->assertSame('ERR009', $result['code']);
        $this->assertStringContainsString('cleaning', (string) ($result['description'] ?? ''));
        // No API call should have been made
        $this->assertEmpty($this->client->calls);
    }

    public function testSendEmojiOnlyMessageOnBulkPathReturnsErr009(): void
    {
        // ERR009 must fire locally before any API call even on the >500 bulk path.
        $result = $this->client->send($this->makeNumbers(501), '🔥🎉');

        $this->assertSame('ERROR', $result['result']);
        $this->assertSame('ERR009', $result['code']);
        $this->assertStringContainsString('cleaning', (string) ($result['description'] ?? ''));
        // The bulk path must never be reached: zero API calls
        $this->assertEmpty($this->client->calls);
    }

    public function testSendHtmlOnlyMessageReturnsErr009(): void
    {
        $result = $this->client->send($this->kwtTestNumber(), '<b></b>');

        $this->assertSame('ERROR', $result['result']);
        $this->assertSame('ERR009', $result['code']);
        $this->assertStringContainsString('cleaning', (string) ($result['description'] ?? ''));
    }

    public function testSendWithMixedNumbersReturnsInvalidInResponse(): void
    {
        $this->client->mockResponses = [
            ['result' => 'OK', 'msg-id' => 'MSG001', 'points-charged' => 1.0, 'balance-after' => 99.0],
        ];

        $result = $this->client->send([$this->kwtTestNumber(), 'invalid@email.com'], 'Hello');

        $this->assertSame('OK', $result['result']);
        $this->assertArrayHasKey('invalid', $result);
        $this->assertCount(1, $result['invalid']);
        $this->assertSame('invalid@email.com', $result['invalid'][0]['number']);
    }

    public function testSendAllValidNoInvalidKey(): void
    {
        $this->client->mockResponses = [
            ['result' => 'OK', 'msg-id' => 'MSG001'],
        ];

        $result = $this->client->send($this->kwtTestNumber(), 'Hello');

        $this->assertSame('OK', $result['result']);
        $this->assertArrayNotHasKey('invalid', $result);
    }

    // -----------------------------------------------------------------------
    // balance() and purchased()
    // -----------------------------------------------------------------------

    public function testBalanceReturnsFloat(): void
    {
        $this->client->mockResponses = [
            ['result' => 'OK', 'available' => 42.5, 'purchased' => 100.0],
        ];

        $balance = $this->client->balance();

        $this->assertSame(42.5, $balance);
    }

    public function testBalanceReturnsNullOnError(): void
    {
        $this->client->mockResponses = [
            ['result' => 'ERROR', 'code' => 'ERR003'],
        ];

        $this->assertNull($this->client->balance());
    }

    public function testPurchasedIsNullBeforeAnyCall(): void
    {
        $this->assertNull($this->client->purchased());
    }

    public function testPurchasedIsSetAfterBalance(): void
    {
        $this->client->mockResponses = [
            ['result' => 'OK', 'available' => 42.5, 'purchased' => 100.0],
        ];

        $this->client->balance();

        $this->assertSame(100.0, $this->client->purchased());
    }

    public function testPurchasedIsSetAfterVerify(): void
    {
        $this->client->mockResponses = [
            ['result' => 'OK', 'available' => 50.0, 'purchased' => 200.0],
        ];

        $this->client->verify();

        $this->assertSame(200.0, $this->client->purchased());
    }

    // -----------------------------------------------------------------------
    // senderids() normalization
    // -----------------------------------------------------------------------

    public function testSenderIdsNormalizesKey(): void
    {
        $this->client->mockResponses = [
            ['result' => 'OK', 'senderid' => ['MYAPP', 'KWT-SMS']],
        ];

        $result = $this->client->senderids();

        $this->assertSame('OK', $result['result']);
        $this->assertArrayHasKey('senderids', $result);
        $this->assertSame(['MYAPP', 'KWT-SMS'], $result['senderids']);
    }

    public function testSenderIdsOnError(): void
    {
        $this->client->mockResponses = [
            ['result' => 'ERROR', 'code' => 'ERR003'],
        ];

        $result = $this->client->senderids();

        $this->assertSame('ERROR', $result['result']);
        $this->assertArrayNotHasKey('senderids', $result);
    }

    // -----------------------------------------------------------------------
    // coverage() normalization
    // -----------------------------------------------------------------------

    public function testCoverageNormalizesKey(): void
    {
        $this->client->mockResponses = [
            ['result' => 'OK', 'list' => ['965', '966', '971']],
        ];

        $result = $this->client->coverage();

        $this->assertSame('OK', $result['result']);
        $this->assertArrayHasKey('prefixes', $result);
        $this->assertSame(['965', '966', '971'], $result['prefixes']);
    }

    public function testCoverageOnError(): void
    {
        $this->client->mockResponses = [
            ['result' => 'ERROR', 'code' => 'ERR003'],
        ];

        $result = $this->client->coverage();

        $this->assertSame('ERROR', $result['result']);
        $this->assertArrayNotHasKey('prefixes', $result);
    }

    // -----------------------------------------------------------------------
    // Bulk send (> 500 numbers)
    // -----------------------------------------------------------------------

    /**
     * Generate N distinct valid Kuwait numbers.
     *
     * @return array<int, string>
     */
    private function makeNumbers(int $count): array
    {
        $numbers = [];
        for ($i = 0; $i < $count; $i++) {
            $numbers[] = '96598' . str_pad((string) $i, 6, '0', STR_PAD_LEFT);
        }
        return $numbers;
    }

    public function testBulkSendChunksIntoTwoBatches(): void
    {
        $this->client->mockResponses = [
            ['result' => 'OK', 'msg-id' => 'BATCH1', 'points-charged' => 500.0, 'balance-after' => 800.0],
            ['result' => 'OK', 'msg-id' => 'BATCH2', 'points-charged' => 1.0, 'balance-after' => 799.0],
        ];

        $result = $this->client->send($this->makeNumbers(501), 'Bulk test');

        $this->assertSame('OK', $result['result']);
        $this->assertSame(2, $result['batches']);
        $this->assertSame(501, $result['numbers']);
        $this->assertCount(2, $result['msg-ids']);
        $this->assertSame(501.0, $result['points-charged']);
        $this->assertSame(799.0, $result['balance-after']);

        // Verify exactly 2 'send' endpoint calls, no extra 'balance' pre-fetch
        $sendCalls = array_values(array_filter($this->client->calls, function ($c) {
            return $c['endpoint'] === 'send';
        }));
        $this->assertCount(2, $sendCalls);

        // First batch: 500 numbers
        $this->assertCount(500, explode(',', $sendCalls[0]['payload']['mobile']));
        // Second batch: 1 number
        $this->assertCount(1, explode(',', $sendCalls[1]['payload']['mobile']));
    }

    public function testBulkSendPartialResultWhenSomeBatchesFail(): void
    {
        $this->client->mockResponses = [
            ['result' => 'OK', 'msg-id' => 'BATCH1', 'points-charged' => 500.0, 'balance-after' => 800.0],
            ['result' => 'ERROR', 'code' => 'ERR010', 'description' => 'Zero balance'],
        ];

        $result = $this->client->send($this->makeNumbers(501), 'Partial test');

        $this->assertSame('PARTIAL', $result['result']);
        $this->assertCount(1, $result['msg-ids']);
        $this->assertCount(1, $result['errors']);
        $this->assertSame(2, $result['batches']);
    }

    public function testBulkSendAllFailedBubblesFirstError(): void
    {
        $this->client->mockResponses = [
            ['result' => 'ERROR', 'code' => 'ERR010', 'description' => 'Zero balance'],
            ['result' => 'ERROR', 'code' => 'ERR010', 'description' => 'Zero balance'],
        ];

        $result = $this->client->send($this->makeNumbers(501), 'All fail test');

        $this->assertSame('ERROR', $result['result']);
        $this->assertSame('ERR010', $result['code']);
        $this->assertSame(2, $result['batches']);
        $this->assertCount(2, $result['errors']);
        // Action should be bubbled from ApiErrors map
        $this->assertStringContainsString('Recharge credits', $result['action']);
    }

    public function testBulkSendNoBalancePreFetchCall(): void
    {
        $this->client->mockResponses = [
            ['result' => 'OK', 'msg-id' => 'B1', 'points-charged' => 500.0, 'balance-after' => 800.0],
            ['result' => 'OK', 'msg-id' => 'B2', 'points-charged' => 500.0, 'balance-after' => 600.0],
        ];

        $this->client->send($this->makeNumbers(1001), 'No pre-fetch test');

        $balanceCalls = array_filter($this->client->calls, function ($c) {
            return $c['endpoint'] === 'balance';
        });
        $this->assertCount(0, $balanceCalls);
    }

    public function testBulkSendInvalidNumbersReportedInResult(): void
    {
        $this->client->mockResponses = [
            ['result' => 'OK', 'msg-id' => 'B1', 'points-charged' => 500.0, 'balance-after' => 800.0],
            ['result' => 'OK', 'msg-id' => 'B2', 'points-charged' => 1.0, 'balance-after' => 799.0],
        ];

        $numbers = $this->makeNumbers(501);
        $numbers[] = 'bad_number';

        $result = $this->client->send($numbers, 'Mixed bulk');

        $this->assertSame('OK', $result['result']);
        $this->assertArrayHasKey('invalid', $result);
        $this->assertCount(1, $result['invalid']);
        $this->assertSame('bad_number', $result['invalid'][0]['number']);
    }

    // -----------------------------------------------------------------------
    // from_env()
    // -----------------------------------------------------------------------

    public function testFromEnvWithMissingFileDoesNotThrow(): void
    {
        $client = KwtSMS::from_env('/completely/nonexistent/path/.env');
        $this->assertInstanceOf(KwtSMS::class, $client);
    }

    /**
     * @backupGlobals disabled
     */
    public function testFromEnvLoadsCredentialsFromFile(): void
    {
        $keys = ['KWTSMS_USERNAME', 'KWTSMS_PASSWORD', 'KWTSMS_SENDER_ID', 'KWTSMS_TEST_MODE', 'KWTSMS_LOG_FILE'];
        $saved = [];
        foreach ($keys as $key) {
            $saved[$key] = getenv($key);
            putenv($key);
            unset($_ENV[$key]);
        }

        $envFile = tempnam(sys_get_temp_dir(), 'kwtsms_env_');
        file_put_contents($envFile, implode("\n", [
            'KWTSMS_USERNAME=fileuser',
            'KWTSMS_PASSWORD=filepass',
            'KWTSMS_SENDER_ID=FILESENDER',
            'KWTSMS_TEST_MODE=1',
            'KWTSMS_LOG_FILE=',
        ]));

        try {
            $client = KwtSMS::from_env($envFile);

            $ref = new \ReflectionClass($client);
            $get = function (string $name) use ($ref, $client) {
                $prop = $ref->getProperty($name);
                if (PHP_VERSION_ID < 80100) { $prop->setAccessible(true); }
                return $prop->getValue($client);
            };

            $this->assertSame('fileuser', $get('username'));
            $this->assertSame('filepass', $get('password'));
            $this->assertSame('FILESENDER', $get('sender_id'));
            $this->assertTrue($get('test_mode'));
            $this->assertSame('', $get('log_file')); // KWTSMS_LOG_FILE= (empty) must disable logging
        } finally {
            unlink($envFile);
            foreach ($saved as $key => $val) {
                if ($val !== false) {
                    putenv("{$key}={$val}");
                    $_ENV[$key] = $val;
                }
            }
        }
    }

    /**
     * @backupGlobals disabled
     */
    public function testFromEnvStripsQuotesFromValues(): void
    {
        $savedUser = getenv('KWTSMS_USERNAME');
        $savedPass = getenv('KWTSMS_PASSWORD');
        putenv('KWTSMS_USERNAME');
        putenv('KWTSMS_PASSWORD');
        unset($_ENV['KWTSMS_USERNAME'], $_ENV['KWTSMS_PASSWORD']);

        $envFile = tempnam(sys_get_temp_dir(), 'kwtsms_env_');
        file_put_contents($envFile, "KWTSMS_USERNAME=\"quoted_user\"\nKWTSMS_PASSWORD='single_quoted'\n");

        try {
            $client = KwtSMS::from_env($envFile);

            $ref = new \ReflectionClass($client);
            $get = function (string $name) use ($ref, $client) {
                $prop = $ref->getProperty($name);
                if (PHP_VERSION_ID < 80100) { $prop->setAccessible(true); }
                return $prop->getValue($client);
            };

            $this->assertSame('quoted_user', $get('username'));
            $this->assertSame('single_quoted', $get('password'));
        } finally {
            unlink($envFile);
            if ($savedUser !== false) {
                putenv("KWTSMS_USERNAME={$savedUser}");
                $_ENV['KWTSMS_USERNAME'] = $savedUser;
            }
            if ($savedPass !== false) {
                putenv("KWTSMS_PASSWORD={$savedPass}");
                $_ENV['KWTSMS_PASSWORD'] = $savedPass;
            }
        }
    }

    /**
     * @backupGlobals disabled
     */
    public function testFromEnvStripsInlineComments(): void
    {
        $savedUser = getenv('KWTSMS_USERNAME');
        putenv('KWTSMS_USERNAME');
        unset($_ENV['KWTSMS_USERNAME']);

        $envFile = tempnam(sys_get_temp_dir(), 'kwtsms_env_');
        file_put_contents($envFile, "KWTSMS_USERNAME=commentuser # this is a comment\n");

        try {
            $client = KwtSMS::from_env($envFile);

            $ref = new \ReflectionClass($client);
            $prop = $ref->getProperty('username');
            if (PHP_VERSION_ID < 80100) { $prop->setAccessible(true); }

            $this->assertSame('commentuser', $prop->getValue($client));
        } finally {
            unlink($envFile);
            if ($savedUser !== false) {
                putenv("KWTSMS_USERNAME={$savedUser}");
                $_ENV['KWTSMS_USERNAME'] = $savedUser;
            }
        }
    }

    // -----------------------------------------------------------------------
    // Constructor: log file path traversal guard
    // -----------------------------------------------------------------------

    private function getLogFile(KwtSMS $client): string
    {
        // $log_file is private on KwtSMS; reflect on the declaring class, not the subclass
        $prop = (new \ReflectionClass(KwtSMS::class))->getProperty('log_file');
        if (PHP_VERSION_ID < 80100) { $prop->setAccessible(true); }
        return (string) $prop->getValue($client);
    }

    public function testConstructorRejectsLogPathWithDotDot(): void
    {
        $client = new TrackingMockKwtSMS('u', 'p', 'S', false, '../../etc/kwtsms.log');
        $this->assertSame('', $this->getLogFile($client));
    }

    public function testConstructorAcceptsNormalLogPath(): void
    {
        $client = new TrackingMockKwtSMS('u', 'p', 'S', false, '/var/log/kwtsms.log');
        $this->assertSame('/var/log/kwtsms.log', $this->getLogFile($client));
    }

    public function testConstructorAcceptsRelativeLogPath(): void
    {
        $client = new TrackingMockKwtSMS('u', 'p', 'S', false, 'logs/kwtsms.log');
        $this->assertSame('logs/kwtsms.log', $this->getLogFile($client));
    }

    public function testConstructorStripsNewlinesFromCredentials(): void
    {
        // Newlines in credentials must be stripped to prevent env-injection attacks
        // if the value is later written to a .env file or a log entry.
        $client = new TrackingMockKwtSMS("php_username\n", "php_password\r\n", 'S', false, '');

        $ref = new \ReflectionClass(KwtSMS::class);

        $userProp = $ref->getProperty('username');
        if (PHP_VERSION_ID < 80100) { $userProp->setAccessible(true); }
        $this->assertSame('php_username', $userProp->getValue($client));

        $passProp = $ref->getProperty('password');
        if (PHP_VERSION_ID < 80100) { $passProp->setAccessible(true); }
        $this->assertSame('php_password', $passProp->getValue($client));
    }

    // -----------------------------------------------------------------------
    // verify() unit tests (previously only tested via live API)
    // -----------------------------------------------------------------------

    public function testVerifyReturnsSuccessTuple(): void
    {
        $this->client->mockResponses = [
            ['result' => 'OK', 'available' => 42.5, 'purchased' => 100.0],
        ];

        [$ok, $balance, $err] = $this->client->verify();

        $this->assertTrue($ok);
        $this->assertSame(42.5, $balance);
        $this->assertSame('', $err);
    }

    public function testVerifyReturnsFailureTuple(): void
    {
        $this->client->mockResponses = [
            ['result' => 'ERROR', 'code' => 'ERR003'],
        ];

        [$ok, $balance, $err] = $this->client->verify();

        $this->assertFalse($ok);
        $this->assertSame(0.0, $balance);
        $this->assertStringContainsString('API credentials', $err);
    }

    // -----------------------------------------------------------------------
    // send() boundary: exactly 500 numbers must use single-send path
    // -----------------------------------------------------------------------

    public function testSend500NumbersUsesSingleSendPath(): void
    {
        $this->client->mockResponses = [
            ['result' => 'OK', 'msg-id' => 'MSG001'],
        ];

        $result = $this->client->send($this->makeNumbers(500), 'Boundary test');

        $this->assertSame('OK', $result['result']);

        $sendCalls = array_values(array_filter($this->client->calls, function ($c) {
            return $c['endpoint'] === 'send';
        }));
        $this->assertCount(1, $sendCalls);
        // Single send path: no 'batches' key
        $this->assertArrayNotHasKey('batches', $result);
    }

    public function testSend501NumbersUsesBulkPath(): void
    {
        $this->client->mockResponses = [
            ['result' => 'OK', 'msg-id' => 'B1', 'points-charged' => 500.0, 'balance-after' => 800.0],
            ['result' => 'OK', 'msg-id' => 'B2', 'points-charged' => 1.0, 'balance-after' => 799.0],
        ];

        $result = $this->client->send($this->makeNumbers(501), 'Bulk boundary test');

        $this->assertSame('OK', $result['result']);
        $this->assertArrayHasKey('batches', $result);
        $this->assertSame(2, $result['batches']);
    }

    // -----------------------------------------------------------------------
    // Phone deduplication
    // -----------------------------------------------------------------------

    public function testSendDeduplicatesDuplicateNumbers(): void
    {
        $this->client->mockResponses = [
            ['result' => 'OK', 'msg-id' => 'MSG001'],
        ];

        // Three entries: two are the same normalized number
        $n = $this->kwtTestNumber();
        $result = $this->client->send(
            [$n, $n, $this->kwtOtherTestNumber()],
            'Dedup test'
        );

        $this->assertSame('OK', $result['result']);

        $sendCalls = array_values(array_filter($this->client->calls, function ($c) {
            return $c['endpoint'] === 'send';
        }));
        $this->assertCount(1, $sendCalls);
        // Only 2 unique numbers in the payload, not 3
        $this->assertCount(2, explode(',', $sendCalls[0]['payload']['mobile']));
    }

    public function testSendDeduplicatesNormalizedEquivalents(): void
    {
        $this->client->mockResponses = [
            ['result' => 'OK', 'msg-id' => 'MSG001'],
        ];

        // "+965 XXXX-XXXX" and "965XXXXXXXX" normalize to the same number
        $result = $this->client->send(
            [$this->kwtTestNumberVariant('plus-space-dash'), $this->kwtTestNumber()],
            'Normalization dedup test'
        );

        $this->assertSame('OK', $result['result']);

        $sendCalls = array_values(array_filter($this->client->calls, function ($c) {
            return $c['endpoint'] === 'send';
        }));
        $this->assertCount(1, $sendCalls);
        $this->assertCount(1, explode(',', $sendCalls[0]['payload']['mobile']));
    }

    public function testValidateStillCountsDuplicatesForAuditing(): void
    {
        // validate() should NOT deduplicate - it reports every input entry
        $n = $this->kwtTestNumber();
        $result = $this->client->validate([$n, $n]);

        $this->assertSame(2, $result['ok']);  // both entries are valid
        $this->assertCount(2, $result['_valid_list']);
    }

    // -----------------------------------------------------------------------
    // status()
    // -----------------------------------------------------------------------

    public function testStatusReturnsOkResponse(): void
    {
        $this->client->mockResponses = [
            ['result' => 'OK', 'status' => 'sent', 'description' => 'Message successfully sent to gateway'],
        ];

        $result = $this->client->status('abc123');

        $this->assertSame('OK', $result['result']);
        $this->assertSame('sent', $result['status']);
        $this->assertSame('Message successfully sent to gateway', $result['description']);
    }

    public function testStatusCallsCorrectEndpointWithMsgId(): void
    {
        $result = $this->client->status('myMsgId999');

        $this->assertCount(1, $this->client->calls);
        $this->assertSame('status', $this->client->calls[0]['endpoint']);
        $this->assertSame('myMsgId999', $this->client->calls[0]['payload']['msgid']);
    }

    public function testStatusOnErr029MessageNotFound(): void
    {
        $this->client->mockResponses = [
            ['result' => 'ERROR', 'code' => 'ERR029', 'description' => 'Message does not exist'],
        ];

        $result = $this->client->status('bad-id');

        $this->assertSame('ERROR', $result['result']);
        $this->assertSame('ERR029', $result['code']);
        $this->assertArrayHasKey('action', $result);
    }

    public function testStatusOnErr030MessageStuckInQueue(): void
    {
        $this->client->mockResponses = [
            ['result' => 'ERROR', 'code' => 'ERR030', 'description' => 'Message stuck in queue'],
        ];

        $result = $this->client->status('stuck-id');

        $this->assertSame('ERROR', $result['result']);
        $this->assertSame('ERR030', $result['code']);
        $this->assertStringContainsString('Queue', $result['action']);
    }

    // -----------------------------------------------------------------------
    // dlr()
    // -----------------------------------------------------------------------

    public function testDlrReturnsOkWithReport(): void
    {
        $this->client->mockResponses = [
            ['result' => 'OK', 'report' => [['Number' => self::$testNumberPlaceholder, 'Status' => 'Received by recipient']]],
        ];

        $result = $this->client->dlr('abc123');

        $this->assertSame('OK', $result['result']);
        $this->assertArrayHasKey('report', $result);
        $this->assertCount(1, $result['report']);
        $this->assertSame(self::$testNumberPlaceholder, $result['report'][0]['Number']);
        $this->assertSame('Received by recipient', $result['report'][0]['Status']);
    }

    public function testDlrCallsCorrectEndpointWithMsgId(): void
    {
        $result = $this->client->dlr('myMsgId999');

        $this->assertCount(1, $this->client->calls);
        $this->assertSame('dlr', $this->client->calls[0]['endpoint']);
        $this->assertSame('myMsgId999', $this->client->calls[0]['payload']['msgid']);
    }

    public function testDlrOnErr019NoReportsFound(): void
    {
        $this->client->mockResponses = [
            ['result' => 'ERROR', 'code' => 'ERR019', 'description' => 'No delivery reports found'],
        ];

        $result = $this->client->dlr('no-report-id');

        $this->assertSame('ERROR', $result['result']);
        $this->assertSame('ERR019', $result['code']);
        $this->assertArrayHasKey('action', $result);
    }

    public function testDlrOnErr021NotAvailableYet(): void
    {
        $this->client->mockResponses = [
            ['result' => 'ERROR', 'code' => 'ERR021', 'description' => 'No delivery report available yet'],
        ];

        $result = $this->client->dlr('pending-id');

        $this->assertSame('ERROR', $result['result']);
        $this->assertSame('ERR021', $result['code']);
        $this->assertStringContainsString('later', $result['action']);
    }

    // -----------------------------------------------------------------------
    // .env parser edge cases
    // -----------------------------------------------------------------------

    /**
     * @backupGlobals disabled
     */
    public function testFromEnvHandlesTabBeforeComment(): void
    {
        $savedUser = getenv('KWTSMS_USERNAME');
        putenv('KWTSMS_USERNAME');
        unset($_ENV['KWTSMS_USERNAME']);

        $envFile = tempnam(sys_get_temp_dir(), 'kwtsms_env_');
        // Tab character between value and # comment
        file_put_contents($envFile, "KWTSMS_USERNAME=tabuser\t# tab comment\n");

        try {
            $client = KwtSMS::from_env($envFile);

            $prop = (new \ReflectionClass(KwtSMS::class))->getProperty('username');
            if (PHP_VERSION_ID < 80100) { $prop->setAccessible(true); }

            $this->assertSame('tabuser', $prop->getValue($client));
        } finally {
            unlink($envFile);
            if ($savedUser !== false) {
                putenv("KWTSMS_USERNAME={$savedUser}");
                $_ENV['KWTSMS_USERNAME'] = $savedUser;
            }
        }
    }

    /**
     * @backupGlobals disabled
     */
    public function testFromEnvHandlesMismatchedLeadingQuote(): void
    {
        $savedUser = getenv('KWTSMS_USERNAME');
        putenv('KWTSMS_USERNAME');
        unset($_ENV['KWTSMS_USERNAME']);

        $envFile = tempnam(sys_get_temp_dir(), 'kwtsms_env_');
        // Opening quote with no closing quote: quote should be stripped, value used as-is
        file_put_contents($envFile, "KWTSMS_USERNAME=\"mismatch_user\n");

        try {
            $client = KwtSMS::from_env($envFile);

            $prop = (new \ReflectionClass(KwtSMS::class))->getProperty('username');
            if (PHP_VERSION_ID < 80100) { $prop->setAccessible(true); }

            $this->assertSame('mismatch_user', $prop->getValue($client));
        } finally {
            unlink($envFile);
            if ($savedUser !== false) {
                putenv("KWTSMS_USERNAME={$savedUser}");
                $_ENV['KWTSMS_USERNAME'] = $savedUser;
            }
        }
    }

    /**
     * @backupGlobals disabled
     */
    public function testFromEnvSkipsLinesWithEmptyKey(): void
    {
        $savedSender = getenv('KWTSMS_SENDER_ID');
        putenv('KWTSMS_SENDER_ID');
        unset($_ENV['KWTSMS_SENDER_ID']);

        $envFile = tempnam(sys_get_temp_dir(), 'kwtsms_env_');
        // Line with empty key should be skipped entirely
        file_put_contents($envFile, "=ignored_value\nKWTSMS_SENDER_ID=VALIDKEY\n");

        try {
            KwtSMS::from_env($envFile);
            $this->assertSame('VALIDKEY', getenv('KWTSMS_SENDER_ID'));
        } finally {
            unlink($envFile);
            if ($savedSender !== false) {
                putenv("KWTSMS_SENDER_ID={$savedSender}");
                $_ENV['KWTSMS_SENDER_ID'] = $savedSender;
            }
        }
    }

    /**
     * @backupGlobals disabled
     */
    public function testFromEnvQuotedValuePreservesInternalHash(): void
    {
        $savedPass = getenv('KWTSMS_PASSWORD');
        putenv('KWTSMS_PASSWORD');
        unset($_ENV['KWTSMS_PASSWORD']);

        $envFile = tempnam(sys_get_temp_dir(), 'kwtsms_env_');
        // A quoted value containing # should NOT have it stripped
        file_put_contents($envFile, "KWTSMS_PASSWORD=\"p@ss#word\"\n");

        try {
            $client = KwtSMS::from_env($envFile);

            $prop = (new \ReflectionClass(KwtSMS::class))->getProperty('password');
            if (PHP_VERSION_ID < 80100) { $prop->setAccessible(true); }

            $this->assertSame('p@ss#word', $prop->getValue($client));
        } finally {
            unlink($envFile);
            if ($savedPass !== false) {
                putenv("KWTSMS_PASSWORD={$savedPass}");
                $_ENV['KWTSMS_PASSWORD'] = $savedPass;
            }
        }
    }

    /**
     * KWTSMS_TEST_MODE string coercion: only '1', 'true', 'yes' enable test mode.
     * 'false', '0', '' must NOT enable it.
     *
     * @backupGlobals disabled
     * @dataProvider modeStringProvider
     */
    public function testFromEnvTestModeStringCoercion(string $envValue, bool $expected): void
    {
        $savedMode = getenv('KWTSMS_TEST_MODE');
        putenv('KWTSMS_TEST_MODE');
        unset($_ENV['KWTSMS_TEST_MODE']);

        $envFile = tempnam(sys_get_temp_dir(), 'kwtsms_env_');
        file_put_contents($envFile, "KWTSMS_USERNAME=u\nKWTSMS_PASSWORD=p\nKWTSMS_TEST_MODE={$envValue}\n");

        try {
            $client = KwtSMS::from_env($envFile);
            $prop = (new \ReflectionClass(KwtSMS::class))->getProperty('test_mode');
            if (PHP_VERSION_ID < 80100) { $prop->setAccessible(true); }
            $this->assertSame($expected, $prop->getValue($client), "KWTSMS_TEST_MODE={$envValue}");
        } finally {
            unlink($envFile);
            if ($savedMode !== false) {
                putenv("KWTSMS_TEST_MODE={$savedMode}");
                $_ENV['KWTSMS_TEST_MODE'] = $savedMode;
            }
        }
    }

    /** @return array<string, array{string, bool}> */
    public static function modeStringProvider(): array
    {
        return [
            'value 1 enables'       => ['1',     true],
            'value true enables'    => ['true',  true],
            'value yes enables'     => ['yes',   true],
            'value TRUE enables'    => ['TRUE',  true],
            'value on enables'      => ['on',    true],
            'value Yes enables'     => ['Yes',   true],
            'value padded TRUE'     => [' TRUE ', true],
            'value no disables'     => ['no',    false],
            'value off disables'    => ['off',   false],
            'value false disables'  => ['false', false],  // was broken before fix: (bool)'false' === true
            'value 0 disables'      => ['0',     false],
            'value empty disables'  => ['',      false],
        ];
    }

    // --- Early credential check (v1.6.0) ---

    public function testSendReturnsEarlyOnEmptyUsername(): void
    {
        $client = new TrackingMockKwtSMS('', 'somepass', 'TEST', true, '');
        $result = $client->send(self::$testNumberPlaceholder, 'Hello');

        $this->assertSame('ERROR', $result['result']);
        $this->assertSame('ERR003', $result['code']);
        $this->assertStringContainsString('Missing API credentials', $result['description']);
        $this->assertCount(0, $client->calls, 'post() should not be called with empty username');
    }

    public function testSendReturnsEarlyOnEmptyPassword(): void
    {
        $client = new TrackingMockKwtSMS('someuser', '', 'TEST', true, '');
        $result = $client->send(self::$testNumberPlaceholder, 'Hello');

        $this->assertSame('ERROR', $result['result']);
        $this->assertSame('ERR003', $result['code']);
        $this->assertStringContainsString('Missing API credentials', $result['description']);
        $this->assertCount(0, $client->calls, 'post() should not be called with empty password');
    }

    public function testSendReturnsEarlyOnBothEmpty(): void
    {
        $client = new TrackingMockKwtSMS('', '', 'TEST', true, '');
        $result = $client->send(self::$testNumberPlaceholder, 'Hello');

        $this->assertSame('ERROR', $result['result']);
        $this->assertSame('ERR003', $result['code']);
        $this->assertCount(0, $client->calls, 'post() should not be called with empty credentials');
    }

    // User-Agent identifies the library and the calling app.
    public function testUserAgentDefaultIsLibraryToken(): void
    {
        $this->assertSame('kwtsms-php/' . KwtSMS::VERSION, $this->client->getUserAgent());
        $this->assertMatchesRegularExpression('/^kwtsms-php\/[0-9][0-9A-Za-z.+-]*$/', $this->client->getUserAgent());
    }

    public function testUserAgentPrependsAppToken(): void
    {
        $c = new TrackingMockKwtSMS('php_username', 'php_password', 'TEST', true, '', 'kwtsms-wordpress/3.5.2');
        $this->assertSame('kwtsms-wordpress/3.5.2 kwtsms-php/' . KwtSMS::VERSION, $c->getUserAgent());
    }

    public function testUserAgentSanitizesAppToken(): void
    {
        $ua = KwtSMS::buildUserAgent("my app\r\nX-Injected: 1");
        $this->assertStringNotContainsString("\r", $ua);
        $this->assertStringNotContainsString("\n", $ua);
        $this->assertStringNotContainsString(' X-Injected', $ua);
        $this->assertStringEndsWith(' kwtsms-php/' . KwtSMS::VERSION, $ua);
        $this->assertLessThanOrEqual(64, strlen(explode(' ', KwtSMS::buildUserAgent(str_repeat('a', 200)))[0]));
    }

    // *-exact credit fields tests, fixture values from the live API
    public function testVerifyAndBalancePreferExact(): void
    {
        $this->client->mockResponses = [
            ['result' => 'OK', 'available' => 44, 'purchased' => 0, 'available-exact' => 44.5, 'purchased-exact' => 0],
            ['result' => 'OK', 'available' => 44, 'purchased' => 0, 'available-exact' => 44.5, 'purchased-exact' => 0],
        ];
        $this->assertSame([true, 44.5, ''], $this->client->verify());
        $this->assertSame(44.5, $this->client->balance());
    }

    public function testBalanceWithoutExactKeepsPlainValues(): void
    {
        $this->client->mockResponses = [['result' => 'OK', 'available' => 44, 'purchased' => 100]];
        $this->assertSame(44.0, $this->client->balance());
        $this->assertSame(100.0, $this->client->purchased());
    }

    public function testSingleSendPrefersExact(): void
    {
        $this->client->mockResponses = [[
            'result' => 'OK', 'msg-id' => 'M1', 'numbers' => 1,
            'points-charged' => 3, 'balance-after' => 44,
            'points-charged-exact' => 2.5, 'balance-after-exact' => 44.5,
        ]];
        $result = $this->client->send($this->kwtTestNumber(), 'Hello');
        $this->assertSame(2.5, $result['points-charged']);
        $this->assertSame(44.5, $result['balance-after']);
        $this->assertSame(2.5, $result['points-charged-exact']);
    }

    public function testSingleSendWithoutExactUnchanged(): void
    {
        $this->client->mockResponses = [['result' => 'OK', 'msg-id' => 'M1', 'points-charged' => 3, 'balance-after' => 44]];
        $result = $this->client->send($this->kwtTestNumber(), 'Hello');
        $this->assertSame(3, $result['points-charged']);
        $this->assertSame(44, $result['balance-after']);
        $this->assertArrayNotHasKey('points-charged-exact', $result);
    }

    public function testBulkSendPrefersExact(): void
    {
        $this->client->mockResponses = [
            ['result' => 'OK', 'msg-id' => 'B1', 'points-charged' => 3, 'balance-after' => 44, 'points-charged-exact' => 2.5, 'balance-after-exact' => 44.5],
            ['result' => 'OK', 'msg-id' => 'B2', 'points-charged' => 1, 'balance-after' => 44, 'points-charged-exact' => 0.5, 'balance-after-exact' => 44.0],
        ];
        $result = $this->client->send($this->makeNumbers(501), 'Bulk test');
        $this->assertSame(3.0, $result['points-charged']);
        $this->assertSame(44.0, $result['balance-after']);
    }
}
