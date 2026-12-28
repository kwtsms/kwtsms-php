<?php

declare(strict_types=1);

namespace KwtSMS\Tests;

use KwtSMS\KwtSMS;
use PHPUnit\Framework\TestCase;

/** One API call stops at the time set with setTimeout(), against a local server that never answers. */
class TimeoutTest extends TestCase
{
    public function test_a_silent_server_is_left_after_the_set_time(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($server);

        $sms = new class ('user', 'pass') extends KwtSMS {
            /** @return array<string, mixed> */
            public function call(string $url): array
            {
                return $this->transport($url, '{}');
            }
        };
        $sms->setTimeout(1);

        $start = microtime(true);
        $answer = $sms->call('http://' . stream_socket_get_name($server, false) . '/');
        $took = microtime(true) - $start;
        fclose($server);

        $this->assertFalse($answer['body']);
        $this->assertSame(CURLE_OPERATION_TIMEDOUT, $answer['errno']);
        $this->assertGreaterThan(0.9, $took);
        $this->assertLessThan(3.0, $took);
    }
}
