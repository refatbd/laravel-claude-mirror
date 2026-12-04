<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Tests\Unit;

use Refatbd\LaravelClaudeMirror\Services\ClaudeStreamObserver;
use Refatbd\LaravelClaudeMirror\Tests\TestCase;

class ClaudeStreamObserverTest extends TestCase
{
    public function test_handles_split_chunks_crlf_and_collects_telemetry(): void
    {
        $observer = new ClaudeStreamObserver('conv-123');

        $part1 = "event: message_start\r\ndata: {\"type\":\"message_start\",\"message\":{\"id\":\"msg_1\",\"model\":\"claude-opus-4-1\",\"usage\":{\"input_tokens\":42}}}\r\n\r\n";
        $part2 = "event: content_block_delta\r";
        $part3 = "\ndata: {\"type\":\"content_block_delta\",\"index\":0,\"delta\":{\"type\":\"text_delta\",\"text\":\"Hello world!\"}}\r\n\r\n";
        $part4 = "event: message_delta\r\ndata: {\"type\":\"message_delta\",\"delta\":{\"stop_reason\":\"end_turn\"},\"usage\":{\"output_tokens\":17}}\r\n\r\n";
        $part5 = "event: title\r\ndata: {\"type\":\"title\",\"title\":\"Greeting Chat\"}\r\n\r\nevent: message_stop\r\ndata: {\"type\":\"message_stop\"}\r\n\r\n";

        $observer->feed($part1);
        $observer->feed($part2);
        $observer->feed($part3);
        $observer->feed($part4);
        $observer->feed($part5);

        $result = $observer->finish();

        $this->assertSame('completed', $result['event']);
        $this->assertSame('conv-123', $result['telemetry']['conversation_id']);
        $this->assertSame('claude-opus-4-1', $result['telemetry']['model']);
        $this->assertSame('Greeting Chat', $result['telemetry']['title']);
        $this->assertSame('end_turn', $result['telemetry']['stop_reason']);
        $this->assertSame(42, $result['telemetry']['input_tokens']);
        $this->assertSame(17, $result['telemetry']['output_tokens']);
    }

    public function test_marks_stream_failed_on_error_event_or_abrupt_eof(): void
    {
        $errorObserver = new ClaudeStreamObserver('conv-err');
        $errorObserver->feed("event: error\ndata: {\"type\":\"error\",\"error\":{\"type\":\"overloaded_error\",\"message\":\"Overloaded\"}}\n\n");
        $errResult = $errorObserver->finish();

        $this->assertSame('failed', $errResult['event']);
        $this->assertSame('Overloaded', $errResult['telemetry']['error']);

        $abruptObserver = new ClaudeStreamObserver('conv-eof');
        $abruptObserver->feed("event: message_start\ndata: {\"type\":\"message_start\",\"message\":{\"model\":\"claude-sonnet-4-5\"}}\n\n");
        $eofResult = $abruptObserver->finish();

        $this->assertSame('failed', $eofResult['event']);
        $this->assertSame('Upstream stream ended before message_stop', $eofResult['telemetry']['error']);
    }
}
