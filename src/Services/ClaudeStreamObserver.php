<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Services;

/**
 * Incrementally parses Claude.ai SSE response chunks without buffering client delivery,
 * collecting normalized telemetry for SaaS observeBackendStreamUsing hooks.
 */
class ClaudeStreamObserver
{
    protected string $buffer = '';
    protected ?string $model = null;
    protected ?string $title = null;
    protected ?string $stopReason = null;
    protected ?string $errorMessage = null;
    protected int $inputTokens = 0;
    protected int $outputTokens = 0;
    protected int $eventCount = 0;
    protected bool $sawMessageStop = false;
    protected bool $sawErrorEvent = false;
    protected bool $pendingTrailingCr = false;
    protected string $textPreview = '';

    public function __construct(
        protected ?string $conversationId = null
    ) {}

    public function feed(string $chunk): void
    {
        if ($chunk === '') {
            return;
        }

        if ($this->pendingTrailingCr) {
            $chunk = "\r" . $chunk;
            $this->pendingTrailingCr = false;
        }

        if (str_ends_with($chunk, "\r")) {
            $this->pendingTrailingCr = true;
            $chunk = substr($chunk, 0, -1);
            if ($chunk === '') {
                return;
            }
        }

        $normalized = str_replace(["\r\n", "\r"], "\n", $chunk);
        $this->buffer .= $normalized;

        while (($pos = strpos($this->buffer, "\n\n")) !== false) {
            $block = substr($this->buffer, 0, $pos);
            $this->buffer = substr($this->buffer, $pos + 2);
            $this->processEventBlock($block);
        }
    }

    public function eventCount(): int
    {
        return $this->eventCount;
    }

    /**
     * @return array<string, mixed>
     */
    public function telemetry(): array
    {
        return [
            'conversation_id' => $this->conversationId,
            'model' => $this->model,
            'title' => $this->title,
            'stop_reason' => $this->stopReason,
            'input_tokens' => $this->inputTokens,
            'output_tokens' => $this->outputTokens,
            'event_count' => $this->eventCount,
            'error' => $this->errorMessage,
            'text_preview' => mb_strimwidth($this->textPreview, 0, 200, '…'),
        ];
    }

    /**
     * @return array{event: string, telemetry: array<string, mixed>}
     */
    public function finish(bool $hadTransportError = false, ?string $transportError = null): array
    {
        if ($this->pendingTrailingCr) {
            $this->buffer .= "\n";
            $this->pendingTrailingCr = false;
        }

        if (trim($this->buffer) !== '') {
            $this->processEventBlock($this->buffer);
            $this->buffer = '';
        }

        if ($hadTransportError && $this->errorMessage === null) {
            $this->errorMessage = $transportError ?: 'Upstream stream interrupted';
        }

        if (!$this->sawMessageStop && !$hadTransportError && !$this->sawErrorEvent && $this->errorMessage === null) {
            $this->errorMessage = 'Upstream stream ended before message_stop';
        }

        $failed = $hadTransportError || $this->sawErrorEvent || !$this->sawMessageStop;

        return [
            'event' => $failed ? 'failed' : 'completed',
            'telemetry' => $this->telemetry(),
        ];
    }

    protected function processEventBlock(string $block): void
    {
        $eventName = null;
        $dataLines = [];

        foreach (explode("\n", $block) as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            if (str_starts_with($trimmed, 'event:')) {
                $eventName = trim(substr($trimmed, 6));
            } elseif (str_starts_with($trimmed, 'data:')) {
                $dataLines[] = ltrim(substr($trimmed, 5));
            }
        }

        if ($dataLines === []) {
            return;
        }

        $rawData = implode("\n", $dataLines);
        if ($rawData === '[DONE]') {
            $this->sawMessageStop = true;
            return;
        }

        $decoded = json_decode($rawData, true);
        if (!is_array($decoded)) {
            return;
        }

        $this->eventCount++;
        $type = (string) ($decoded['type'] ?? $eventName ?? '');

        if ($type === 'message_start' && is_array($decoded['message'] ?? null)) {
            $msg = $decoded['message'];
            if (!empty($msg['model']) && is_string($msg['model'])) {
                $this->model = $msg['model'];
            }
            if (isset($msg['usage']['input_tokens'])) {
                $this->inputTokens = max($this->inputTokens, (int) $msg['usage']['input_tokens']);
            }
        } elseif ($type === 'content_block_delta' && is_array($decoded['delta'] ?? null)) {
            $delta = $decoded['delta'];
            if (($delta['type'] ?? null) === 'text_delta' && is_string($delta['text'] ?? null)) {
                if (strlen($this->textPreview) < 400) {
                    $this->textPreview .= $delta['text'];
                }
            }
        } elseif ($type === 'message_delta') {
            if (!empty($decoded['delta']['stop_reason']) && is_string($decoded['delta']['stop_reason'])) {
                $this->stopReason = $decoded['delta']['stop_reason'];
            }
            if (isset($decoded['usage']['output_tokens'])) {
                $this->outputTokens = max($this->outputTokens, (int) $decoded['usage']['output_tokens']);
            }
        } elseif ($type === 'title' && is_string($decoded['title'] ?? null)) {
            $this->title = $decoded['title'];
        } elseif ($type === 'message_stop') {
            $this->sawMessageStop = true;
        } elseif ($type === 'error') {
            $this->sawErrorEvent = true;
            $errMsg = $decoded['error']['message'] ?? $decoded['message'] ?? 'Claude stream error';
            $this->errorMessage = is_string($errMsg) ? $errMsg : 'Claude stream error';
        }
    }
}
