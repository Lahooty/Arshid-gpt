<?php

declare(strict_types=1);

namespace Tests\Unit;

use Modules\MalwareScan\Infrastructure\ClamAvProtocol;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ClamAvProtocolTest extends TestCase
{
    public function test_reads_nul_terminated_response_without_waiting_for_a_newline(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            self::fail('Unable to create a local socket pair for the ClamAV protocol test.');
        }

        try {
            fwrite($pair[0], "stream: OK\0");
            self::assertSame('stream: OK', ClamAvProtocol::readResponse($pair[1]));
        } finally {
            fclose($pair[0]);
            fclose($pair[1]);
        }
    }

    public function test_rejects_a_response_without_its_nul_terminator(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);

        try {
            fwrite($pair[0], 'stream: OK');
            fclose($pair[0]);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('ClamAV closed the connection before terminating its response.');
            ClamAvProtocol::readResponse($pair[1]);
        } finally {
            if (is_resource($pair[0])) {
                fclose($pair[0]);
            }
            fclose($pair[1]);
        }
    }

    public function test_rejects_responses_that_exceed_the_size_limit(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);

        try {
            fwrite($pair[0], "long-response\0");

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('The ClamAV response exceeded the configured limit.');
            ClamAvProtocol::readResponse($pair[1], 4);
        } finally {
            fclose($pair[0]);
            fclose($pair[1]);
        }
    }
}
