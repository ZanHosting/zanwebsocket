# zanwebsocket

`zanwebsocket` is a synchronous RFC 6455 WebSocket client for short-lived connections within a single PHP request. Use it when a PHP script needs to exchange text messages with a WebSocket server (such as Chromium DevTools or an internal RPC endpoint) without running an async event loop. It supports both `ws://` and `wss://` over PHP stream sockets, handles the HTTP upgrade handshake, sends and receives text frames with configurable timeouts and message-size limits, and returns structured `ZanWebSocketResponse` objects instead of throwing on protocol or connection errors.

## Installation

```sh
composer require zanhosting/zanwebsocket
```

ZanHosting's PHP libraries are released together under one version number, and libraries that use each other must have the same version. Update them all at once, because Composer can leave a library unchanged when you name only that one:

```sh
composer update "zanhosting/*"
```

Versions follow [Calendar Versioning](https://calver.org) as year, month, and count: `2026.12.0` is the first version of December 2026. Code that works with one version keeps working with every later version of the same year, unless a security fix makes a change unavoidable. Anything marked `@internal` can change in any version.

Requires PHP 8.5 or newer with the `hash` extension, plus `openssl` when connecting over `wss://`.

## Usage

```php
use ZanHosting\ZanWebSocket\ZanWebSocket;

$ws = new ZanWebSocket();
$connected = $ws->connect(
    url: 'ws://127.0.0.1:9222/devtools/browser/example',
    timeoutSeconds: 30,
    maxMessageBytes: 100_000_000,
);

if ($connected->isError()) {
    throw new RuntimeException($connected->errorMessage);
}

$sent = $ws->sendText(payload: '{"id":1,"method":"Browser.getVersion"}');
if (!$sent->isError()) {
    $reply = $ws->receiveText();
    if (!$reply->isError()) {
        echo $reply->payload;
    }
}

$ws->close();
```

`timeoutSeconds` limits a single wait, while `setDeadline()` sets an overall deadline across all subsequent reads on the connection. Pass a timestamp in `microtime(true)` seconds (or `null` to clear the deadline), for example `$ws->setDeadline(deadline: microtime(true) + 20.0);`.

## Main components

- `ZanWebSocket`: Manages the WebSocket connection (`connect()`, `sendText()`, `receiveText()`, `setDeadline()`, and `close()`).
- `ZanWebSocketResponse`: Value object carrying the received payload or an `errorMessage`.

## Notes

- Only text frames are supported; receiving a binary frame returns an error ("Unsupported WebSocket frame type."). Ping frames are answered automatically, pong frames are ignored, and a close frame from the peer returns an error.
- `connect()` throws `InvalidArgumentException` if `timeoutSeconds` or `maxMessageBytes` isn't positive. Every other failure (such as an invalid URL, a refused connection, a failed handshake, a timeout, or an oversized message) returns a `ZanWebSocketResponse` with an `errorMessage`.
- `close()` is called automatically when the `ZanWebSocket` object is destroyed.

## Security, contributing, and license

- **Security:** To report a vulnerability privately, follow the instructions in [SECURITY.md](SECURITY.md).
- **Contributing:** See [CONTRIBUTING.md](CONTRIBUTING.md) before opening a pull request.
- **License:** Licensed under the [Apache License 2.0](LICENSE).
