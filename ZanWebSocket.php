<?php

declare(strict_types=1);

namespace ZanHosting\ZanWebSocket;

use InvalidArgumentException;
use RuntimeException;
use ZanHosting\ZanWebSocket\_dto\ZanWebSocketFrame;
use ZanHosting\ZanWebSocket\_dto\ZanWebSocketResponse;
use function array_change_key_case;
use function array_shift;
use function base64_encode;
use function explode;
use function fclose;
use function feof;
use function fread;
use function fwrite;
use function hash;
use function hash_equals;
use function implode;
use function intdiv;
use function is_resource;
use function microtime;
use function pack;
use function parse_url;
use function preg_match;
use function random_bytes;
use function str_contains;
use function str_repeat;
use function stream_get_meta_data;
use function stream_set_timeout;
use function stream_socket_client;
use function strlen;
use function strtolower;
use function substr;
use function trim;
use function unpack;
use const CASE_LOWER;

/**
 * Synchronous WebSocket client intended for calls scoped to a single request.
 */
final class ZanWebSocket
{
    private const string HANDSHAKE_GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';
    private const int MAX_HANDSHAKE_BYTES = 16_384;

    /** @var resource|null */
    private mixed $socket = null;

    private bool $closed = true;
    private int $maxMessageBytes = 0;
    private ?float $deadline = null;

    public function __destruct()
    {
        $this->close();
    }

    public function connect(
        string $url,
        int $timeoutSeconds = 30,
        int $maxMessageBytes = 100_000_000,
    ): ZanWebSocketResponse {
        if ($timeoutSeconds <= 0 || $maxMessageBytes <= 0) {
            throw new InvalidArgumentException(
                message: 'WebSocket timeouts and size limits must be positive.',
            );
        }

        $this->close();
        $this->deadline = null;
        $parts = parse_url(url: $url);
        if ($parts === false) {
            return new ZanWebSocketResponse(
                errorMessage: 'Invalid WebSocket URL.',
            );
        }
        $scheme = strtolower(string: $parts['scheme'] ?? '');
        if (
            (
                $scheme !== 'ws'
                && $scheme !== 'wss'
            )
            || !isset($parts['host'])
        ) {
            return new ZanWebSocketResponse(
                errorMessage: 'Invalid WebSocket URL.',
            );
        }

        $host = trim(string: $parts['host'], characters: '[]');
        $port = $parts['port'] ?? ($scheme === 'wss' ? 443 : 80);
        $path = $parts['path'] ?? '/';
        if (isset($parts['query'])) {
            $path .= '?' . $parts['query'];
        }
        if (
            preg_match(pattern: '/[\x00-\x1F\x7F]/', subject: $host) === 1
            || preg_match(pattern: '/[\x00-\x1F\x7F]/', subject: $path) === 1
        ) {
            return new ZanWebSocketResponse(
                errorMessage: 'Invalid WebSocket URL.',
            );
        }

        $formattedHost = str_contains(haystack: $host, needle: ':')
            ? "[{$host}]"
            : $host;
        $transport = $scheme === 'wss' ? 'tls' : 'tcp';
        $socket = @stream_socket_client(
            address: "{$transport}://{$formattedHost}:{$port}",
            error_code: $errorCode,
            error_message: $errorMessage,
            timeout: $timeoutSeconds,
        );
        if ($socket === false) {
            return new ZanWebSocketResponse(
                errorMessage: "WebSocket connection failed: {$errorMessage} ({$errorCode}).",
            );
        }

        $this->socket = $socket;
        $this->closed = false;
        $this->maxMessageBytes = $maxMessageBytes;
        stream_set_timeout(
            stream: $this->socket,
            seconds: $timeoutSeconds,
        );

        $handshake = $this->performHandshake(
            host: $formattedHost,
            port: $port,
            path: $path,
        );
        if ($handshake->isError()) {
            $this->closed = true;
            $this->closeSocket();
        }
        return $handshake;
    }

    /**
     * Sets a hard deadline (microtime(true) seconds) for subsequent reads, or
     * null to clear it. The connection timeout bounds each individual read,
     * while this bounds all reads combined regardless of peer frame rate.
     */
    public function setDeadline(?float $deadline): void
    {
        $this->deadline = $deadline;
    }

    public function sendText(string $payload): ZanWebSocketResponse
    {
        return $this->writeFrame(opcode: 0x1, payload: $payload);
    }

    public function receiveText(): ZanWebSocketResponse
    {
        $message = '';
        $messageOpcode = null;

        while (true) {
            $frame = $this->readFrame();
            if ($frame->isError()) {
                return new ZanWebSocketResponse(
                    errorMessage: $frame->errorMessage,
                );
            }

            if ($frame->opcode === 0x8) {
                $this->replyToClose(payload: $frame->payload);
                return new ZanWebSocketResponse(
                    errorMessage: 'WebSocket peer closed the connection.',
                );
            }
            if ($frame->opcode === 0x9) {
                $pong = $this->writeFrame(
                    opcode: 0xA,
                    payload: $frame->payload,
                );
                if ($pong->isError()) {
                    return $pong;
                }
                continue;
            }
            if ($frame->opcode === 0xA) {
                continue;
            }
            if ($frame->opcode === 0x1) {
                if ($messageOpcode !== null) {
                    return new ZanWebSocketResponse(
                        errorMessage: 'Invalid WebSocket message sequence.',
                    );
                }
                $messageOpcode = $frame->opcode;
            } elseif ($frame->opcode === 0x0) {
                if ($messageOpcode === null) {
                    return new ZanWebSocketResponse(
                        errorMessage: 'Unexpected WebSocket continuation frame.',
                    );
                }
            } else {
                return new ZanWebSocketResponse(
                    errorMessage: 'Unsupported WebSocket frame type.',
                );
            }

            $message .= $frame->payload;
            if (strlen(string: $message) > $this->maxMessageBytes) {
                return new ZanWebSocketResponse(
                    errorMessage: 'WebSocket message exceeded the maximum size.',
                );
            }
            if ($frame->isFinal) {
                return new ZanWebSocketResponse(payload: $message);
            }
        }
    }

    public function close(): ZanWebSocketResponse
    {
        if ($this->closed) {
            return new ZanWebSocketResponse();
        }

        $this->closed = true;
        $response = new ZanWebSocketResponse();
        if (is_resource(value: $this->socket)) {
            $response = $this->writeFrame(opcode: 0x8, payload: '');
        }
        $this->closeSocket();
        return $response;
    }

    public function isConnected(): bool
    {
        return !$this->closed && is_resource(value: $this->socket);
    }

    private function performHandshake(
        string $host,
        int $port,
        string $path,
    ): ZanWebSocketResponse {
        $key = base64_encode(string: random_bytes(length: 16));
        $request = implode(
            separator: "\r\n",
            array: [
                "GET {$path} HTTP/1.1",
                "Host: {$host}:{$port}",
                'Upgrade: websocket',
                'Connection: Upgrade',
                "Sec-WebSocket-Key: {$key}",
                'Sec-WebSocket-Version: 13',
                '',
                '',
            ],
        );
        $write = $this->writeBytes(data: $request);
        if ($write->isError()) {
            return $write;
        }

        $response = '';
        while (!str_contains(haystack: $response, needle: "\r\n\r\n")) {
            if (strlen(string: $response) >= self::MAX_HANDSHAKE_BYTES) {
                return new ZanWebSocketResponse(
                    errorMessage: 'WebSocket handshake exceeded the maximum size.',
                );
            }
            $byte = $this->readBytes(length: 1);
            if ($byte->isError()) {
                return $byte;
            }
            $response .= $byte->payload;
        }

        $lines = explode(separator: "\r\n", string: trim(string: $response));
        $statusLine = array_shift(array: $lines);
        if (
            preg_match(
                pattern: '/^HTTP\/1\.[01] 101(?: |$)/',
                subject: $statusLine,
            ) !== 1
        ) {
            return new ZanWebSocketResponse(
                errorMessage: 'WebSocket upgrade was rejected.',
            );
        }

        $headers = [];
        foreach ($lines as $line) {
            if (!str_contains(haystack: $line, needle: ':')) {
                continue;
            }
            [$name, $value] = explode(separator: ':', string: $line, limit: 2);
            $headers[trim(string: $name)] = trim(string: $value);
        }
        $headers = array_change_key_case(array: $headers, case: CASE_LOWER);

        $expectedAccept = base64_encode(
            string: hash(
                algo: 'sha1',
                data: $key . self::HANDSHAKE_GUID,
                binary: true,
            ),
        );
        $upgrade = strtolower(string: $headers['upgrade'] ?? '');
        $connection = strtolower(string: $headers['connection'] ?? '');
        $accept = $headers['sec-websocket-accept'] ?? '';
        $isValidHandshake =
            $upgrade === 'websocket'
            && str_contains(haystack: $connection, needle: 'upgrade')
            && hash_equals(known_string: $expectedAccept, user_string: $accept);
        if (!$isValidHandshake) {
            return new ZanWebSocketResponse(
                errorMessage: 'Invalid WebSocket upgrade response.',
            );
        }

        return new ZanWebSocketResponse();
    }

    private function readFrame(): ZanWebSocketFrame
    {
        $headerBytes = $this->readBytes(length: 2);
        if ($headerBytes->isError()) {
            return new ZanWebSocketFrame(
                errorMessage: $headerBytes->errorMessage,
            );
        }
        $header = unpack(
            format: 'Cfirst/Csecond',
            string: $headerBytes->payload,
        );
        if ($header === false) {
            return new ZanWebSocketFrame(
                errorMessage: 'Invalid WebSocket frame header.',
            );
        }

        $first = $header['first'];
        $second = $header['second'];
        $isFinal = ($first & 0x80) !== 0;
        $opcode = $first & 0x0F;
        $isMasked = ($second & 0x80) !== 0;
        $payloadLength = $second & 0x7F;

        if (($first & 0x70) !== 0 || $isMasked) {
            return new ZanWebSocketFrame(
                errorMessage: 'Invalid WebSocket frame flags.',
            );
        }

        if ($payloadLength === 126) {
            $lengthBytes = $this->readBytes(length: 2);
            if ($lengthBytes->isError()) {
                return new ZanWebSocketFrame(
                    errorMessage: $lengthBytes->errorMessage,
                );
            }
            $length = unpack(
                format: 'nlength',
                string: $lengthBytes->payload,
            );
            if ($length === false) {
                return new ZanWebSocketFrame(
                    errorMessage: 'Invalid WebSocket frame length.',
                );
            }
            $payloadLength = $length['length'];
        } elseif ($payloadLength === 127) {
            $lengthBytes = $this->readBytes(length: 8);
            if ($lengthBytes->isError()) {
                return new ZanWebSocketFrame(
                    errorMessage: $lengthBytes->errorMessage,
                );
            }
            $length = unpack(
                format: 'Nhigh/Nlow',
                string: $lengthBytes->payload,
            );
            if ($length === false || $length['high'] !== 0) {
                return new ZanWebSocketFrame(
                    errorMessage: 'WebSocket frame exceeded the supported size.',
                );
            }
            $payloadLength = $length['low'];
        }

        $isControlFrame = $opcode >= 0x8;
        if ($isControlFrame && (!$isFinal || $payloadLength > 125)) {
            return new ZanWebSocketFrame(
                errorMessage: 'Invalid WebSocket control frame.',
            );
        }
        if ($payloadLength > $this->maxMessageBytes) {
            return new ZanWebSocketFrame(
                errorMessage: 'WebSocket frame exceeded the maximum size.',
            );
        }

        $payload = '';
        if ($payloadLength > 0) {
            $payloadBytes = $this->readBytes(length: $payloadLength);
            if ($payloadBytes->isError()) {
                return new ZanWebSocketFrame(
                    errorMessage: $payloadBytes->errorMessage,
                );
            }
            $payload = $payloadBytes->payload;
        }

        return new ZanWebSocketFrame(
            isFinal: $isFinal,
            opcode: $opcode,
            payload: $payload,
        );
    }

    private function writeFrame(
        int $opcode,
        string $payload,
    ): ZanWebSocketResponse {
        $this->requireConnectedSocket();

        $payloadLength = strlen(string: $payload);
        $header = pack('C', 0x80 | $opcode);
        if ($payloadLength <= 125) {
            $header .= pack('C', 0x80 | $payloadLength);
        } elseif ($payloadLength <= 65_535) {
            $header .= pack('Cn', 0x80 | 126, $payloadLength);
        } else {
            $header .= pack('CNN', 0x80 | 127, 0, $payloadLength);
        }

        $mask = random_bytes(length: 4);
        $repeatedMask = str_repeat(
            string: $mask,
            times: intdiv(num1: $payloadLength + 3, num2: 4),
        );
        $maskedPayload =
            $payload
            ^ substr(
                string: $repeatedMask,
                offset: 0,
                length: $payloadLength,
            );

        return $this->writeBytes(data: $header . $mask . $maskedPayload);
    }

    private function writeBytes(string $data): ZanWebSocketResponse
    {
        $this->requireConnectedSocket();

        $written = 0;
        $length = strlen(string: $data);
        while ($written < $length) {
            $bytes = @fwrite(
                stream: $this->socket,
                data: substr(string: $data, offset: $written),
            );
            if ($bytes === false || $bytes === 0) {
                return new ZanWebSocketResponse(
                    errorMessage: 'WebSocket write failed.',
                );
            }
            $written += $bytes;
        }

        return new ZanWebSocketResponse();
    }

    private function readBytes(int $length): ZanWebSocketResponse
    {
        $this->requireConnectedSocket();

        $data = '';
        $remaining = $length;
        while ($remaining > 0) {
            if ($this->deadline !== null) {
                $secondsLeft = $this->deadline - microtime(as_float: true);
                if ($secondsLeft <= 0) {
                    return new ZanWebSocketResponse(
                        errorMessage: 'WebSocket read timed out.',
                    );
                }
                stream_set_timeout(
                    stream: $this->socket,
                    seconds: (int)$secondsLeft,
                    microseconds: (int)(($secondsLeft - (int)$secondsLeft) * 1_000_000),
                );
            }
            $chunk = @fread(stream: $this->socket, length: $remaining);
            if ($chunk === false || $chunk === '') {
                $metadata = stream_get_meta_data(stream: $this->socket);
                if ($metadata['timed_out']) {
                    return new ZanWebSocketResponse(
                        errorMessage: 'WebSocket read timed out.',
                    );
                }
                if (feof(stream: $this->socket)) {
                    return new ZanWebSocketResponse(
                        errorMessage: 'WebSocket peer closed the connection.',
                    );
                }
                return new ZanWebSocketResponse(
                    errorMessage: 'WebSocket read failed.',
                );
            }
            $data .= $chunk;
            $remaining = $length - strlen(string: $data);
        }

        return new ZanWebSocketResponse(payload: $data);
    }

    private function replyToClose(string $payload): void
    {
        if ($this->isConnected()) {
            $this->writeFrame(opcode: 0x8, payload: $payload);
        }
        $this->closed = true;
        $this->closeSocket();
    }

    private function requireConnectedSocket(): void
    {
        if (!is_resource(value: $this->socket)) {
            throw new RuntimeException(
                message: 'WebSocket operation requires an active connection.',
            );
        }
    }

    private function closeSocket(): void
    {
        if (is_resource(value: $this->socket)) {
            fclose(stream: $this->socket);
        }
        $this->socket = null;
    }
}
