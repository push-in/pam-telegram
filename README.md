<div align="center">

# PAM Telegram

### Telegram bots in PHP that stay alive.

[![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777BB4?logo=php&logoColor=white)](https://github.com/push-in/pam)
[![PAM Runtime](https://img.shields.io/badge/runtime-PAM-20C997)](https://github.com/push-in/pam)
[![Packagist](https://img.shields.io/packagist/v/pushinbr/pam-telegram?color=25c2a0)](https://packagist.org/packages/pushinbr/pam-telegram)
[![CI](https://img.shields.io/github/actions/workflow/status/push-in/pam-telegram/ci.yml?branch=main&label=CI)](https://github.com/push-in/pam-telegram/actions)
[![License](https://img.shields.io/badge/license-Apache--2.0-blue)](LICENSE)

**Commands · filters · sessions · multi-step scenes · keyboards · uploads · long polling · webhooks**

[Documentation](https://pamphp.com/packages/telegram/) · [Start here](#start-here) · [Features](#whats-included) · [Webhooks](#webhooks) · [Anywhere else](#use-it-outside-pam)

</div>

A middleware-based framework for the official Telegram Bot API. PAM keeps the
process alive, so sessions and conversations live in memory, the connection to
Telegram is reused and an idle bot costs nothing. The package has no Composer
dependencies and also runs on PHP-FPM, Laravel, Symfony or a plain script.

<p align="center">
  <img src="https://raw.githubusercontent.com/push-in/pam-telegram/main/docs/bot-chats.svg" alt="Two Telegram chats with a bot: commands with an inline Refresh button, and a multi-step transfer scene" width="764">
</p>

Want your own account instead of a bot (log in by QR, read and send as you)? Use
[`pushinbr/pam-telegram-web`](https://github.com/push-in/pam-telegram-web).

## Start here

### 1. Install PAM

```bash
curl --proto '=https' --proto-redir '=https' --tlsv1.2 \
    --connect-timeout 15 --max-time 60 --max-filesize 1048576 -fsSL \
    https://pamphp.com/install | sh

pam doctor
```

### 2. Create your project and install the library

```bash
mkdir my-bot && cd my-bot
pam composer init --no-interaction
pam composer require pushinbr/pam-telegram:^0.2
```

### 3. Get a bot token

Open [@BotFather](https://t.me/BotFather) in Telegram, send `/newbot` and copy
the token it gives you.

```bash
export TELEGRAM_BOT_TOKEN='123456789:AA...'
```

### 4. Create `bot.php`

```php
<?php

declare(strict_types=1);

require __DIR__.'/vendor/autoload.php';

use Pam\Telegram\Bot;
use Pam\Telegram\Context;
use Pam\Telegram\Keyboard\InlineKeyboard;

$bot = new Bot(getenv('TELEGRAM_BOT_TOKEN'));

$bot->command('start', fn (Context $ctx) => $ctx->reply('Hi! Send /balance.'));

$bot->command('balance', fn (Context $ctx) => $ctx->reply('Your balance: $150.00', [
    'reply_markup' => InlineKeyboard::make()->text('Refresh', 'balance:refresh'),
]));

$bot->callbackQuery('balance:refresh', function (Context $ctx): void {
    $ctx->answer('Updated');
    $ctx->edit('Your balance: $151.00');
});

$bot->on('message:photo', fn (Context $ctx) => $ctx->reply('Nice photo!'));

echo "✓ Bot running. Press Ctrl+C to stop.\n";
$bot->run();
```

### 5. Run it

```bash
pam bot.php
```

Send `/start` to your bot. `run()` uses long polling: no public URL, no open
port. Telegram holds each request open for 30 seconds, so an idle bot uses no
CPU. `Ctrl+C` (or `SIGTERM`) stops it cleanly, under `pam` and on CLI PHP with
pcntl: the bot finishes the update in hand (or the long poll in flight, at most
30 seconds), confirms the updates it already handled so a restart never
processes them twice, and returns from `run()`. Press `Ctrl+C` again to quit
at once. To receive updates by webhook instead, see [Webhooks](#webhooks): a
webhook needs a secret.

## What's included

### Handlers

| Method | Runs when | `$ctx->match` |
| --- | --- | --- |
| `use(fn ($ctx, $next) => …)` | every update, scene steps included when it comes before your handlers; call `$next()` to continue | |
| `on('message:text', …)` | a [filter query](#filter-queries) matches | |
| `command('start', …)` | `/start`, `/start@your_bot` | text after the command |
| `hears('Help', …)` / `hears('/^pay (\d+)$/i', …)` | exact text or regex | text or regex groups |
| `callbackQuery('ok', …)` / `callbackQuery('/^order:(\d+)$/', …)` | button press | data or regex groups |
| `catch(fn (Throwable $e, Context $ctx) => …)` | a handler throws | |

The first handler that matches wins. It continues the chain only if it calls `$next()`.

### Filter queries

`message`, `message:text`, `:photo` (any message-like update: messages, channel
posts, edits, business messages), `callback_query:data`, `message:entities:url`,
`my_chat_member`… Pass a list to match any of them.

### Context

```php
$ctx->text();            // text or caption
$ctx->chatId(); $ctx->userId(); $ctx->senderId(); $ctx->from(); $ctx->chat(); $ctx->message();
$ctx->command();         // ['name' => 'start', 'args' => 'ref_42', 'mention' => null]
$ctx->reply('<b>Hi</b>', ['parse_mode' => 'HTML']);  // keeps forum topic and business connection
$ctx->replyWithPhoto(InputFile::fromPath('/tmp/qr.png'));
$ctx->replyWithDocument('BQACAgEAAx…');              // file_id or URL: no upload
$ctx->typing();
$ctx->answer('Done');                                // always answer callback queries
$ctx->edit('New text'); $ctx->editMarkup(null); $ctx->delete();
$ctx->api->call('anyBotApiMethod', [...]);
```

Escape untrusted text with `Format::html()` or `Format::markdownV2()` before
putting it in a formatted message.

### Sessions

`$ctx->session` is a per-chat array, saved after each update.

| Store | Use it when |
| --- | --- |
| `MemorySessionStore` (default) | PAM, long polling, any long-lived process. Bounded by entries and TTL |
| `CacheSessionStore($psr16Cache)` | PHP-FPM or several workers: Laravel `Cache::store()`, Symfony, Nimbus |
| your own `SessionStore` | database, Redis… |
| `sessions: false` | stateless bots |

### Scenes (multi-step conversations)

A scene is a list of steps. Step 0 runs when a member enters the scene; that
member's later messages in the chat go to the current step until the scene ends.
State lives in the session, so scenes survive restarts and work with webhooks.
`/cancel` leaves the sender's scene.

The middleware you add with `use()` before your handlers runs first, scene steps
included, so an authorization, ban or rate-limit middleware guards them too. In a
group, other members' messages go to your handlers, not to the step. A member
who speaks as a channel is that channel (`$ctx->senderId()`, from `sender_chat`),
so two channels in one group each keep their own scene; the group's anonymous
admins all speak as the group and share one. To let anyone in the chat answer a
scene (a group poll), enter it with `$ctx->enter('poll', shared: true)`.

```php
use Pam\Telegram\Scene;

$bot->scene('transfer',
    function (Context $ctx, Scene $scene): void {
        $ctx->reply('How much?');
        $scene->next();
    },
    function (Context $ctx, Scene $scene): void {
        $amount = (float) $ctx->text();
        if ($amount <= 0) {
            $ctx->reply('Invalid amount, try again.'); // this step runs again

            return;
        }
        $scene->data['amount'] = $amount;
        $ctx->reply('To whom?');
        $scene->next();
    },
    function (Context $ctx, Scene $scene): void {
        $ctx->reply("Sending \${$scene->data['amount']} to {$ctx->text()}.");
        $scene->leave();
    },
);

$bot->command('transfer', fn (Context $ctx) => $ctx->enter('transfer'));
```

`$scene->next()`, `back()`, `to($step)`, `leave()`. A step that calls none of
them runs again on the next message. Idle scenes expire after 15 minutes
(`sceneTtl`).

### Bot API client

Every Bot API method works, including ones released after this package:

```php
$api = $bot->api; // or new Api($token)
$api->sendMessage(chat_id: 42, text: 'Hi');
$api->sendMessage(['chat_id' => 42, 'text' => 'Hi']);
$api->sendMediaGroup(chat_id: 42, media: [
    ['type' => 'photo', 'media' => InputFile::fromPath('a.jpg')], // uploaded as attach://
    ['type' => 'photo', 'media' => 'AgACAgEAAx…'],               // existing file_id
]);
$bytes = $api->download($fileId);
```

- `TelegramException` (`errorCode`, `description`, `retryAfter()`, `migrateToChatId()`) when Telegram refuses.
- `TransportException` when the Bot API cannot be reached. Messages never contain the token.
- HTTP 429 is retried after `retry_after` (`maxRetries`, `maxRetryAfter`). Network
  errors are not retried, so a message is never sent twice.
- Broadcasting? Pass `rateLimiter: new RateLimiter()` to the `Api` to stay under
  30 msg/s overall, 1 msg/s per private chat and 20 msg/min per group.
- Self-hosted [Bot API server](https://github.com/tdlib/telegram-bot-api):
  `new Api($token, baseUrl: 'http://localhost:8081')`.

## Webhooks

```php
$bot = new Bot(getenv('TELEGRAM_BOT_TOKEN'), webhookSecret: getenv('TELEGRAM_WEBHOOK_SECRET'));
$bot->setWebhook('https://example.com/telegram'); // once
```

Make the secret once with `Bot::generateWebhookSecret()` (64 hex characters)
and keep it in your environment, like the token. Telegram sends it in the
`X-Telegram-Bot-Api-Secret-Token` header, and `handleWebhook()` compares it in
constant time. Without a `webhookSecret`, `setWebhook()` throws and
`handleWebhook()` answers `401` to every update: anyone who knows the URL could
otherwise forge updates, with any `from.id` or a `successful_payment`. If
something else authenticates the endpoint, pass `allowUnsignedWebhook: true`.

`handleWebhook($body, $secretHeader)` returns the HTTP status to answer: `401`
for a missing or wrong secret, `400` for a bad body, otherwise `200`. Handler
errors still answer `200`, so Telegram does not redeliver the update in a loop.

```php
// PAM HTTP / Nimbus
$app->post('/telegram', fn ($request, $response) => $response->json([], $bot->handleWebhook(
    $request->body(),
    $request->getHeader('x-telegram-bot-api-secret-token'),
)));
```

## Use it outside PAM

The package needs only PHP 8.3+. Outside PAM, use `CacheSessionStore` so
sessions survive between requests.

```php
// Laravel
Route::post('/telegram', fn (Request $r) => response('', $bot->handleWebhook(
    $r->getContent(),
    $r->header('X-Telegram-Bot-Api-Secret-Token'),
)));

// Plain PHP-FPM
http_response_code($bot->handleWebhook(
    file_get_contents('php://input'),
    $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? null,
));
```

Long polling works the same with `php bot.php`.

### Transports

`AutoTransport` (default) uses ext-curl with a reused connection, then the PAM
runtime HTTP client, then PHP streams: no extension is required. Pass
`new PamTransport()` to the `Api` to make Bot API calls non-blocking inside a
PAM request Fiber, or implement `Transport` yourself.

## Testing your bot

Implement `Transport` with canned responses and call `$bot->handle($update)`
with an update array: no network needed. See
[`tests/Support/FakeTransport.php`](tests/Support/FakeTransport.php).

```bash
pam composer verify   # PHPStan level 9 + PHPUnit
```

## Architecture

```text
your PHP code
      │
      ▼
PAM Telegram ─── middleware, filters, sessions, scenes
      │
      ▼
Transport ────── cURL keep-alive · PAM HTTP client · PHP streams
      │
      ▼
Telegram Bot API (official HTTPS API)
```

## Responsible use

Telegram limits bulk messaging and bans bots that spam. Only message users who
started your bot, honour `/stop`, and use `RateLimiter` for broadcasts. This
project is not affiliated with Telegram.

## License

Open source under the [Apache License 2.0](LICENSE). You may use, modify, and
distribute it, including commercially. API design inspired by
[grammY](https://grammy.dev) (MIT); see [NOTICE](NOTICE).
