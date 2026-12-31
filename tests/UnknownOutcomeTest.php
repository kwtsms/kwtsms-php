<?php

namespace KwtSMS\Tests;

use KwtSMS\KwtSMS;
use PHPUnit\Framework\TestCase;

/**
 * Replaces the HTTPS call with queued outcomes so the real post() rules run without a network.
 * An outcome is a transport array, or a callable that runs during the "request".
 */
class TransportStubKwtSMS extends KwtSMS
{
    /** @var int */
    public $requests = 0;

    /** @var array<int, mixed> */
    public $queue = [];

    protected function transport(string $url, string $json): array
    {
        $this->requests++;
        $next = array_shift($this->queue);
        if (is_callable($next)) {
            $next = $next($this);
        }

        return $next;
    }

    /** @return array<string, mixed> */
    public static function ok(): array
    {
        return self::reply(200, '{"result":"OK","msg-id":"abc","numbers":1,"points-charged":1,"balance-after":99}');
    }

    /** @return array<string, mixed> */
    public static function reply(int $http, string $body): array
    {
        return ['body' => $body, 'http' => $http, 'errno' => 0, 'error' => '', 'connected' => true];
    }

    /** @return array<string, mixed> */
    public static function failure(int $errno, string $error, bool $connected): array
    {
        return ['body' => false, 'http' => 0, 'errno' => $errno, 'error' => $error, 'connected' => $connected];
    }
}

class UnknownOutcomeTest extends TestCase
{
    private const NUMBER = '96550000001';
    private const ACTION = 'The message may have been accepted. Check the Sending Queue or message reports in your kwtSMS account before you send it again.';

    private function client(): TransportStubKwtSMS
    {
        return new TransportStubKwtSMS('u', 'p', 'TEST', true, '');
    }

    /** @param array<string, mixed> $r */
    private function assertUnknown(array $r): void
    {
        $this->assertSame('ERROR', $r['result']);
        $this->assertSame('UNKNOWN_OUTCOME', $r['code']);
        $this->assertSame(self::ACTION, $r['action']);
    }

    public function testTimeoutAfterConnectIsUnknownAndNotRetried(): void
    {
        $c = $this->client();
        $c->queue = [TransportStubKwtSMS::failure(28, 'Operation timed out', true)];
        $this->assertUnknown($c->send(self::NUMBER, 'Hi'));
        $this->assertSame(1, $c->requests);
    }

    public function testResetIsUnknown(): void
    {
        $c = $this->client();
        $c->queue = [TransportStubKwtSMS::failure(56, 'Connection reset by peer', true)];
        $this->assertUnknown($c->send(self::NUMBER, 'Hi'));
    }

    public function testEmptyReplyIsUnknown(): void
    {
        $c = $this->client();
        $c->queue = [TransportStubKwtSMS::failure(52, 'Empty reply from server', true)];
        $this->assertUnknown($c->send(self::NUMBER, 'Hi'));
    }

    public function test502HtmlIsUnknown(): void
    {
        $c = $this->client();
        $c->queue = [TransportStubKwtSMS::reply(502, '<html>Bad Gateway</html>')];
        $this->assertUnknown($c->send(self::NUMBER, 'Hi'));
        $this->assertSame(1, $c->requests);
    }

    public function testConnectionRefusedStaysNetwork(): void
    {
        $c = $this->client();
        $c->queue = [TransportStubKwtSMS::failure(7, 'Connection refused', false)];
        $r = $c->send(self::NUMBER, 'Hi');
        $this->assertSame('ERR999', $r['code']);
        $this->assertStringContainsString('Network error', $r['description']);
    }

    public function testDnsAndTlsFailuresStayNetwork(): void
    {
        foreach ([[6, 'Could not resolve host'], [35, 'SSL connect error'], [28, 'Connection timed out']] as [$errno, $msg]) {
            $c = $this->client();
            $c->queue = [TransportStubKwtSMS::failure($errno, $msg, false)];
            $this->assertSame('ERR999', $c->send(self::NUMBER, 'Hi')['code'], $msg);
        }
    }

    public function testOtherEndpointsKeepOldBehaviour(): void
    {
        $c = $this->client();
        $c->queue = [TransportStubKwtSMS::reply(502, '<html>Bad Gateway</html>')];
        $this->assertSame('ERR999', $c->status('abc')['code']);
    }

    public function testBulkContinuesAfterUnknownChunk(): void
    {
        $numbers = [];
        for ($i = 0; $i < 1050; $i++) {
            $numbers[] = sprintf('9655%07d', $i);
        }
        $c = $this->client();
        $c->queue = [
            TransportStubKwtSMS::ok(),
            TransportStubKwtSMS::failure(28, 'Operation timed out', true),
            TransportStubKwtSMS::ok(),
        ];
        $r = $c->send($numbers, 'Hi');
        $this->assertSame(3, $c->requests);
        $this->assertSame('PARTIAL', $r['result']);
        $this->assertSame(2, $r['errors'][0]['batch']);
        $this->assertSame('UNKNOWN_OUTCOME', $r['errors'][0]['code']);
    }

    public function testJson502WithoutResultKeyIsUnknown(): void
    {
        $c = $this->client();
        $c->queue = [TransportStubKwtSMS::reply(502, '{"message":"bad gateway"}'), TransportStubKwtSMS::ok()];
        $this->assertUnknown($c->send(self::NUMBER, 'Hi'));
        $this->assertSame(1, $c->requests);
    }

    public function testJson200WithoutResultKeyIsUnknown(): void
    {
        $c = $this->client();
        $c->queue = [TransportStubKwtSMS::reply(200, '{"message":"hi"}')];
        $this->assertUnknown($c->send(self::NUMBER, 'Hi'));
    }

    public function testThrowAfterTheRequestKeepsTheRef(): void
    {
        $c = $this->client();
        $c->queue = [
            static function (): array {
                throw new \RuntimeException('boom');
            },
            TransportStubKwtSMS::ok(),
        ];
        try {
            $c->send(self::NUMBER, 'Hi', null, 'ref-throw');
            $this->fail('expected the exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }
        $this->assertUnknown($c->send(self::NUMBER, 'Hi', null, 'ref-throw'));
        $this->assertSame(1, $c->requests);
    }

    public function testClientRefRepeatAfterOkSendsOnce(): void
    {
        $c = $this->client();
        $c->queue = [TransportStubKwtSMS::ok()];
        $first = $c->send(self::NUMBER, 'Hi', null, 'r1');
        $second = $c->send(self::NUMBER, 'Hi', null, 'r1');
        $this->assertSame(1, $c->requests);
        $this->assertSame('abc', $second['msg-id']);
        $this->assertTrue($second['already_sent']);
        $this->assertArrayHasKey('note', $second);
        $this->assertSame('OK', $first['result']);
    }

    public function testClientRefRepeatAfterUnknownSendsOnce(): void
    {
        $c = $this->client();
        $c->queue = [TransportStubKwtSMS::failure(28, 'Operation timed out', true)];
        $c->send(self::NUMBER, 'Hi', null, 'r1');
        $this->assertUnknown($c->send(self::NUMBER, 'Hi', null, 'r1'));
        $this->assertSame(1, $c->requests);
    }

    public function testClientRefWhilePendingSendsOnce(): void
    {
        $c = $this->client();
        $inner = null;
        $c->queue = [function (TransportStubKwtSMS $self) use (&$inner) {
            $inner = $self->send(self::NUMBER, 'Hi', null, 'r1'); // same reference while the first is running
            return TransportStubKwtSMS::ok();
        }];
        $outer = $c->send(self::NUMBER, 'Hi', null, 'r1');
        $this->assertSame(1, $c->requests);
        $this->assertSame('ERROR', $inner['result']);
        $this->assertSame('SEND_IN_PROGRESS', $inner['code']);
        $this->assertSame('OK', $outer['result']);
    }

    public function testApiErrorDoesNotKeepRef(): void
    {
        $c = $this->client();
        $c->queue = [
            TransportStubKwtSMS::reply(200, '{"result":"ERROR","code":"ERR003","description":"Wrong username or password."}'),
            TransportStubKwtSMS::ok(),
        ];
        $this->assertSame('ERR003', $c->send(self::NUMBER, 'Hi', null, 'r1')['code']);
        $this->assertSame('OK', $c->send(self::NUMBER, 'Hi', null, 'r1')['result']);
        $this->assertSame(2, $c->requests);
    }

    public function testRefOver128CharsRejectedNothingSent(): void
    {
        $c = $this->client();
        $r = $c->send(self::NUMBER, 'Hi', null, str_repeat('x', 129));
        $this->assertSame('ERROR', $r['result']);
        $this->assertSame(0, $c->requests);
    }

    public function testRef128CharsAccepted(): void
    {
        $c = $this->client();
        $c->queue = [TransportStubKwtSMS::ok()];
        $this->assertSame('OK', $c->send(self::NUMBER, 'Hi', null, str_repeat('x', 128))['result']);
    }

    public function testNumericRefsAreNotConfused(): void
    {
        $c = $this->client();
        $c->queue = [TransportStubKwtSMS::ok(), TransportStubKwtSMS::ok()];
        $c->send(self::NUMBER, 'Hi', null, '1');
        $c->send(self::NUMBER, 'Hi', null, '01');
        $this->assertSame(2, $c->requests);
    }

    public function testMemoryIsBounded(): void
    {
        $c = $this->client();
        for ($i = 0; $i < 1005; $i++) {
            $c->queue[] = TransportStubKwtSMS::ok();
            $c->send(self::NUMBER, 'Hi', null, 'r' . $i);
        }
        $this->assertSame(1005, $c->requests);
        $c->queue = [TransportStubKwtSMS::ok()];
        $c->send(self::NUMBER, 'Hi', null, 'r0'); // dropped, goes out again
        $this->assertSame(1006, $c->requests);
        $c->send(self::NUMBER, 'Hi', null, 'r1004'); // still kept
        $this->assertSame(1006, $c->requests);
    }

    /** @return array<int, string> */
    private function numbers(int $n): array
    {
        return array_map(static function (int $i): string {
            return '9659' . str_pad((string) $i, 7, '0', STR_PAD_LEFT);
        }, range(0, $n - 1));
    }

    /** @return array<string, mixed> */
    private function refused(): array
    {
        return ['body' => '{"result":"ERROR","code":"ERR010","description":"x"}'] + TransportStubKwtSMS::ok();
    }

    public function testRefOver500NumbersRejectedNothingSent(): void
    {
        $c = $this->client();
        $r = $c->send($this->numbers(501), 'Hi', null, 'r1');
        $this->assertSame('ERR_INVALID_INPUT', $r['code']);
        $this->assertSame(0, $c->requests);
    }

    public function testBulkNothingAcceptedAndOneLostIsUnknown(): void
    {
        $c = $this->client();
        $c->queue = [$this->refused(), TransportStubKwtSMS::failure(28, 'Operation timed out', true)];
        $r = $c->send($this->numbers(501), 'Hi');
        $this->assertUnknown($r);
        $this->assertSame(['ERR010', 'UNKNOWN_OUTCOME'], array_column($r['errors'], 'code'));
    }

    /** @param array<string, mixed> $r */
    private function assertReused(array $r): void
    {
        $this->assertSame([
            'result' => 'ERROR',
            'code' => 'REFERENCE_REUSED',
            'description' => 'This client reference was already used for a different message.',
            'action' => 'Use a new reference for each new message.',
        ], $r);
    }

    public function testFinishedRefWithOtherContentIsRefused(): void
    {
        $c = $this->client();
        $c->queue = [TransportStubKwtSMS::ok()];
        $c->send(self::NUMBER, 'Hi', null, 'r1');
        $this->assertReused($c->send(self::NUMBER, 'Other code', null, 'r1'));
        $this->assertReused($c->send('96550000002', 'Hi', null, 'r1'));
        $this->assertReused($c->send(self::NUMBER, 'Hi', 'OTHER', 'r1'));
        $this->assertSame(1, $c->requests);
    }

    public function testRunningRefWithOtherContentIsRefused(): void
    {
        $c = $this->client();
        $inner = null;
        $c->queue = [function (TransportStubKwtSMS $self) use (&$inner) {
            $inner = $self->send(self::NUMBER, 'Other', null, 'r1');
            return TransportStubKwtSMS::ok();
        }];
        $this->assertSame('OK', $c->send(self::NUMBER, 'Hi', null, 'r1')['result']);
        $this->assertReused($inner);
        $this->assertSame(1, $c->requests);
    }

    public function testNumberOrderAndDuplicatesDoNotMatter(): void
    {
        $c = $this->client();
        $c->queue = [TransportStubKwtSMS::ok()];
        $c->send([self::NUMBER, '96550000002'], 'Hi', null, 'r1');
        $again = $c->send(['96550000002', self::NUMBER, '+' . self::NUMBER], 'Hi', null, 'r1');
        $this->assertTrue($again['already_sent']);
        $this->assertSame(1, $c->requests);
    }

    public function testLimitNeverDropsARunningRef(): void
    {
        $c = $this->client();
        $inner = null;
        $c->queue = [function (TransportStubKwtSMS $self) use (&$inner) {
            for ($i = 0; $i < 1005; $i++) {
                array_unshift($self->queue, TransportStubKwtSMS::ok());
                $self->send(self::NUMBER, 'Hi', null, 'n' . $i);
            }
            $inner = $self->send(self::NUMBER, 'Hi', null, 'slow');
            return TransportStubKwtSMS::ok();
        }];
        $c->send(self::NUMBER, 'Hi', null, 'slow');
        $this->assertSame('SEND_IN_PROGRESS', $inner['code']);
        $this->assertSame(1006, $c->requests);
    }

    public function testStoreGrowsWhenNothingIsFinished(): void
    {
        $c = $this->client();
        $depth = 0;
        $first = null;
        // 1002 sends, each started while the ones before it are still running.
        $nest = function (TransportStubKwtSMS $self) use (&$nest, &$depth, &$first) {
            if (++$depth < 1002) {
                $self->queue[] = $nest;
                $self->send(self::NUMBER, 'Hi', null, 'p' . $depth);
            } else {
                $first = $self->send(self::NUMBER, 'Hi', null, 'p0');
            }
            return TransportStubKwtSMS::ok();
        };
        $c->queue = [$nest];
        $c->send(self::NUMBER, 'Hi', null, 'p0');
        $this->assertSame('SEND_IN_PROGRESS', $first['code']);
        $this->assertSame(1002, $c->requests);
    }

    public function testUnusableRepliesAreUnknown(): void
    {
        $cases = [[200, '[]'], [200, 'null'], [200, '"ok"'], [502, '{"message":"x"}'], [504, '{"message":"x"}'],
            [200, "\xff\xfe{"], [307, ''], [308, '']];
        foreach ($cases as [$http, $body]) {
            $c = $this->client();
            $c->queue = [TransportStubKwtSMS::reply($http, $body), TransportStubKwtSMS::ok()];
            $this->assertUnknown($c->send(self::NUMBER, 'Hi'));
            $this->assertSame(1, $c->requests);
        }
    }

    public function testErrorCodeWith5xxStaysAndTheRefCanRetry(): void
    {
        foreach ([500, 502, 504] as $http) {
            $c = $this->client();
            $c->queue = [
                TransportStubKwtSMS::reply($http, '{"result":"ERROR","code":"ERR003","description":"x"}'),
                TransportStubKwtSMS::ok(),
            ];
            $this->assertSame('ERR003', $c->send(self::NUMBER, 'Hi', null, 'r1')['code']);
            $this->assertSame('OK', $c->send(self::NUMBER, 'Hi corrected', null, 'r1')['result']);
            $this->assertSame(2, $c->requests);
        }
    }

    public function testBulkAllRefusedKeepsTheApiCode(): void
    {
        $c = $this->client();
        $c->queue = [$this->refused(), $this->refused()];
        $this->assertSame('ERR010', $c->send($this->numbers(501), 'Hi')['code']);
    }

    public function testRepliesThatAreNoVerdict(): void
    {
        $cases = [
            [300, '{"result":"ERROR","code":"ERR010","description":"x"}'],
            [307, '{"result":"ERROR","code":"ERR010","description":"x"}'],
            [307, '{"result":"OK","msg-id":"m1","numbers":1,"points-charged":1,"balance-after":9}'],
            [200, '{"result":null,"code":"ERR010"}'],
            [500, '{"result":null,"code":"ERR010"}'],
            [200, '{"result":null}'],
            [500, '{"result":"OK","msg-id":"m1","numbers":1,"points-charged":1,"balance-after":9}'],
            [503, '{"result":"ERROR","code":"X1"}'],
        ];
        foreach ($cases as [$http, $body]) {
            $c = $this->client();
            $c->queue = [TransportStubKwtSMS::reply($http, $body)];
            $this->assertUnknown($c->send(self::NUMBER, 'Hi'));
        }
    }

    /** @param mixed $blocked */
    private static function okBlocked($blocked): array
    {
        return TransportStubKwtSMS::reply(200, (string) json_encode([
            'result' => 'OK', 'msg-id' => 'abc', 'numbers' => 1, 'points-charged' => 1, 'balance-after' => 99,
            'blocked-numbers' => $blocked, 'new-field' => ['a' => 1],
        ]));
    }

    /** @return array<int, string> */
    private static function manyNumbers(): array
    {
        return array_map(static function (int $i): string {
            return '9655' . (1000000 + $i);
        }, range(0, 1049));
    }

    public function testErr038IsFinalAndFreesTheReference(): void
    {
        $c = $this->client();
        $refused = TransportStubKwtSMS::reply(406, '{"result":"ERROR","code":"ERR038","description":"Blocked."}');
        $c->queue = [$refused, $refused];
        $first = $c->send(self::NUMBER, 'Hi', null, 'r1');
        $this->assertSame(1, $c->requests);
        $this->assertSame('ERROR', $first['result']);
        $this->assertSame('ERR038', $first['code']);
        $this->assertSame('The number does not accept SMS from kwtSMS. Nothing was charged. Do not send to this number again.', $first['action']);
        $this->assertSame('ERR038', $c->send(self::NUMBER, 'Hi', null, 'r1')['code']);
        $this->assertSame(2, $c->requests);
    }

    public function testBlockedNumbersOfOkAnswer(): void
    {
        $c = $this->client();
        $c->queue = [self::okBlocked(['96550000002'])];
        $r = $c->send(self::NUMBER, 'Hi');
        $this->assertSame('OK', $r['result']);
        $this->assertSame(['96550000002'], $r['blocked-numbers']);
    }

    public function testBlockedNumbersOfAllBatchesAreJoined(): void
    {
        $c = $this->client();
        $c->queue = [self::okBlocked(['1']), TransportStubKwtSMS::ok(), self::okBlocked(['2'])];
        $this->assertSame(['1', '2'], $c->send(self::manyNumbers(), 'Hi')['blocked-numbers']);
    }

    public function testBlockedNumbersThatIsNotAListIsIgnored(): void
    {
        foreach (['96550000002', 5, null] as $bad) {
            $c = $this->client();
            $c->queue = [self::okBlocked($bad), self::okBlocked($bad), self::okBlocked($bad), self::okBlocked($bad)];
            $this->assertSame('OK', $c->send(self::NUMBER, 'Hi')['result']);
            $r = $c->send(self::manyNumbers(), 'Hi');
            $this->assertSame('OK', $r['result']);
            $this->assertArrayNotHasKey('blocked-numbers', $r);
        }
        $c = $this->client();
        $c->queue = [self::okBlocked(['a' => 1]), TransportStubKwtSMS::ok(), TransportStubKwtSMS::ok()];
        $r = $c->send(self::manyNumbers(), 'Hi');
        $this->assertSame('OK', $r['result']);
        $this->assertArrayNotHasKey('blocked-numbers', $r);
    }
}
