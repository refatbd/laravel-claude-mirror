<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Controllers\Concerns;

use GuzzleHttp\Psr7\MultipartStream;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\File\UploadedFile;

trait ForwardsClaudeRequestBody
{
    /**
     * @param array<string, string> $headers
     */
    protected function resolveRequestBodyAndHeaders(Request $request, array &$headers): ?string
    {
        if (in_array($request->method(), ['GET', 'HEAD'], true)) {
            return null;
        }

        $raw = (string) $request->getContent();
        $upstreamCt = trim((string) $request->headers->get('X-Claude-Upstream-Content-Type', ''));
        if ($upstreamCt !== '') {
            foreach (array_keys($headers) as $headerName) {
                if (strtolower($headerName) === 'content-type') {
                    unset($headers[$headerName]);
                }
            }
            $headers['Content-Type'] = $upstreamCt;
            if ($raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded) && array_key_exists('__claude_b64', $decoded) && is_string($decoded['__claude_b64'])) {
                    if ($decoded['__claude_b64'] === '') {
                        return '';
                    }
                    $bin = base64_decode($decoded['__claude_b64'], true);
                    if ($bin !== false) {
                        return $bin;
                    }
                }
            }
        }
        if ($raw !== '') {
            $contentEncoding = $request->headers->get('Content-Encoding');
            if ($contentEncoding !== null && $contentEncoding !== '') {
                $headers['Content-Encoding'] = $contentEncoding;
            }

            return $raw;
        }

        $files = $request->allFiles();
        $fields = $request->request->all();
        $isMultipartHeader = stripos((string) $request->headers->get('Content-Type', ''), 'multipart/form-data') !== false;

        if ($files === [] && (!$isMultipartHeader || $fields === [])) {
            return $raw;
        }

        $elements = [];
        $appendField = static function (string $name, mixed $value) use (&$appendField, &$elements): void {
            if (is_array($value)) {
                foreach ($value as $k => $sub) {
                    $appendField($name . '[' . $k . ']', $sub);
                }
                return;
            }
            if ($value instanceof UploadedFile) {
                return;
            }
            $elements[] = [
                'name' => $name,
                'contents' => (string) $value,
            ];
        };

        foreach ($fields as $key => $value) {
            $appendField((string) $key, $value);
        }

        $appendFile = static function (string $name, mixed $file) use (&$appendFile, &$elements): void {
            if (is_array($file)) {
                foreach ($file as $k => $sub) {
                    $appendFile($name . '[' . $k . ']', $sub);
                }
                return;
            }
            if (!$file instanceof UploadedFile) {
                return;
            }
            $realPath = $file->getRealPath();
            $contents = ($realPath !== false && is_file($realPath)) ? @file_get_contents($realPath) : false;
            if ($contents === false) {
                $contents = $file->getContent();
            }
            $elements[] = [
                'name' => $name,
                'contents' => $contents,
                'filename' => $file->getClientOriginalName() ?: 'upload.bin',
                'headers' => [
                    'Content-Type' => $file->getClientMimeType() ?: 'application/octet-stream',
                ],
            ];
        };

        foreach ($files as $key => $file) {
            $appendFile((string) $key, $file);
        }

        if ($elements === []) {
            return $raw;
        }

        $multipart = new MultipartStream($elements);
        foreach (array_keys($headers) as $headerName) {
            if (strtolower($headerName) === 'content-type') {
                unset($headers[$headerName]);
            }
        }
        $headers['Content-Type'] = 'multipart/form-data; boundary=' . $multipart->getBoundary();

        return (string) $multipart;
    }
}
