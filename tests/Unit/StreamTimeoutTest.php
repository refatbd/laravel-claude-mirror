<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Tests\Unit;

use Refatbd\LaravelClaudeMirror\Exceptions\UpstreamRequestException;
use Refatbd\LaravelClaudeMirror\Services\Transport\GuzzleTransport;
use Refatbd\LaravelClaudeMirror\Tests\TestCase;

/**
 * read_timeout used to be spent as CURLOPT_TIMEOUT, which caps the whole
 * transfer. A reply that was still arriving normally got cut off the moment it
 * ran long, and curl reports no error when it does that - the caller saw a
 * stream that simply ended and passed it on as a finished reply.
 */
class StreamTimeoutTest extends TestCase
{
    /** @var list<resource> */
    private array $procs = [];

    protected function tearDown(): void
    {
        foreach ($this->procs as $proc) {
            if (is_resource($proc)) {
                @proc_terminate($proc);
                @proc_close($proc);
            }
        }
        $this->procs = [];
        parent::tearDown();
    }

    /** Starts a server that writes $chunks chunks $gapMs apart, then closes. */
    private function dripServer(int $chunks, int $gapMs, int $pauseBeforeLastMs = 0): string
    {
        if (!function_exists('proc_open') || !function_exists('stream_socket_server')) {
            $this->markTestSkipped('proc_open or stream_socket_server unavailable.');
        }

        $code = <<<'PHP_SRV'
[$chunks, $gapMs, $pause] = [(int) $argv[1], (int) $argv[2], (int) $argv[3]];
$srv = stream_socket_server("tcp://127.0.0.1:0", $errno, $err);
if (!$srv) { exit(1); }
echo stream_socket_get_name($srv, false) . "\n";
fflush(STDOUT);
$conn = @stream_socket_accept($srv, 10);
if ($conn) {
    fread($conn, 8192);
    fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\n");
    fflush($conn);
    for ($i = 1; $i <= $chunks; $i++) {
        if ($pause > 0 && $i === $chunks) { usleep($pause * 1000); }
        if (@fwrite($conn, "data: chunk{$i}\n\n") === false) { break; }
        @fflush($conn);
        usleep($gapMs * 1000);
    }
    @fclose($conn);
}
fclose($srv);
PHP_SRV;

        $proc = proc_open(
            [PHP_BINARY, '-r', $code, (string) $chunks, (string) $gapMs, (string) $pauseBeforeLastMs],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($proc);
        $this->procs[] = $proc;
        $address = trim((string) fgets($pipes[1]));
        $this->assertNotSame('', $address, 'The drip server did not report an address.');

        return $address;
    }

    private float $readStartedAt = 0.0;

    /** @return array{0: list<string>, 1: float} */
    private function read(string $address, array $options): array
    {
        $this->readStartedAt = microtime(true);
        $transport = new GuzzleTransport();
        $res = $transport->send('POST', 'http://' . $address . '/v1/messages', $options + [
            'stream' => true,
            'connect_timeout' => 3,
            'body' => '{"ping":true}',
        ]);
        $this->assertSame(200, $res->statusCode());

        $chunks = [];
        $started = microtime(true);
        $res->readStreamChunks(static function (string $chunk) use (&$chunks): void {
            $chunks[] = $chunk;
        });

        return [$chunks, microtime(true) - $started];
    }

    public function test_a_reply_that_keeps_arriving_is_not_cut_at_the_read_timeout(): void
    {
        // Twelve chunks 300ms apart: never idle for a whole second, but well
        // past one second in total. This is the shape of a long answer.
        $address = $this->dripServer(12, 300);

        [$chunks, $elapsed] = $this->read($address, ['read_timeout' => 1, 'stream_timeout' => 30]);

        $this->assertCount(12, $chunks, 'A steadily arriving reply was cut short after ' . round($elapsed, 1) . 's.');
        $this->assertStringContainsString('chunk12', implode('', $chunks));
    }

    public function test_a_reply_that_goes_quiet_is_cut_and_says_so(): void
    {
        // Two chunks, then five seconds of silence before the third.
        $address = $this->dripServer(3, 50, 5000);

        $this->expectException(UpstreamRequestException::class);

        try {
            [$chunks, $elapsed] = $this->read($address, ['read_timeout' => 2, 'stream_timeout' => 60]);
        } catch (UpstreamRequestException $e) {
            $this->assertLessThan(5.0, microtime(true) - $this->readStartedAt, 'The idle timeout took too long to fire.');
            throw $e;
        }
    }

    public function test_the_stream_timeout_caps_the_whole_transfer(): void
    {
        // Busy for far longer than the total cap allows.
        $address = $this->dripServer(60, 200);

        $this->expectException(UpstreamRequestException::class);

        try {
            $this->read($address, ['read_timeout' => 30, 'stream_timeout' => 2]);
        } catch (UpstreamRequestException $e) {
            $this->assertLessThan(5.0, microtime(true) - $this->readStartedAt, 'The total cap did not stop an endless stream.');
            throw $e;
        }
    }
}
