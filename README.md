# PAM Telegram

**Telegram bots in PHP that stay alive.** Middleware, commands, filters, sessions,
wizard scenes, keyboards, uploads, flood control, long polling and webhooks in one
dependency-free Composer package. Built for the [PAM runtime](https://github.com/push-in/pam)
and usable from any PHP 8.3+ application: Nimbus, Laravel, Symfony, Slim or a plain script.

```bash
composer require pushinbr/pam-telegram
```

## Quick start

```php
use Pam\Telegram\Bot;
use Pam\Telegram\Context;
use Pam\Telegram\Keyboard\InlineKeyboard;

$bot = new Bot(getenv('TELEGRAM_BOT_TOKEN'));

$bot->command('start', fn (Context $ctx) => $ctx->reply('Olá! Envie /saldo.'));

$bot->command('saldo', fn (Context $ctx) => $ctx->reply('Seu saldo: R$ 150,00', [
    'reply_markup' => InlineKeyboard::make()->text('Atualizar', 'saldo:refresh'),
]));

$bot->callbackQuery('saldo:refresh', function (Context $ctx) {
    $ctx->answer('Atualizado');
    $ctx->edit('Seu saldo: R$ 151,00');
});

$bot->on('message:photo', fn (Context $ctx) => $ctx->reply('Recebi a foto.'));

$bot->run(); // long polling: no public URL, no open port
```

Run it with `pam bot.php` or `php bot.php`. An idle bot costs nothing: Telegram holds
each `getUpdates` request open for 30 seconds. `SIGINT`/`SIGTERM` stop it cleanly and
already-handled updates are confirmed, so a restart never processes them twice.

## Handlers

| Method | Runs when | `$ctx->match` |
| --- | --- | --- |
| `use(fn ($ctx, $next) => …)` | every update; call `$next()` to continue | |
| `on('message:text', …)` | a [filter query](#filter-queries) matches | |
| `command('start', …)` | `/start`, `/start@your_bot` | text after the command |
| `hears('Saldo', …)` / `hears('/^pix (\d+)$/i', …)` | exact text or regex | text or regex groups |
| `callbackQuery('ok', …)` / `callbackQuery('/^order:(\d+)$/', …)` | button press | data or regex groups |
| `catch(fn (Throwable $e, Context $ctx) => …)` | a handler throws | |

The first handler that matches wins; it continues the chain only if it calls `$next()`.

### Filter queries

`message`, `message:text`, `:photo` (any message-like update: messages, channel posts,
edits, business messages), `callback_query:data`, `message:entities:url`, `my_chat_member`…
Pass a list to match any of them.

## Context

```php
$ctx->text();            // text or caption
$ctx->chatId(); $ctx->userId(); $ctx->from(); $ctx->chat(); $ctx->message();
$ctx->command();         // ['name' => 'start', 'args' => 'ref_42', 'mention' => null]
$ctx->reply('<b>Oi</b>', ['parse_mode' => 'HTML']);  // keeps forum topic / business connection
$ctx->replyWithPhoto(InputFile::fromPath('/tmp/qr.png'));
$ctx->replyWithDocument('BQACAgEAAx…');              // file_id or URL: no upload
$ctx->typing();
$ctx->answer('Feito', alert: false);                 // callback queries: always answer
$ctx->edit('Novo texto'); $ctx->editMarkup(null); $ctx->delete();
$ctx->api->call('anyBotApiMethod', [...]);
```

Escape untrusted text with `Format::html()` or `Format::markdownV2()` before formatting it.

## Sessions

`$ctx->session` is a per-chat array that is saved after each update.

| Store | Use it when |
| --- | --- |
| `MemorySessionStore` (default) | PAM, long polling, any long-lived process. Bounded by entries and TTL |
| `CacheSessionStore($psr16Cache)` | PHP-FPM or several workers: Laravel `Cache::store()`, Symfony, Nimbus |
| your own `SessionStore` | database, Redis… |
| `sessions: false` | stateless bots |

```php
$bot = new Bot($token, sessions: new CacheSessionStore(Cache::store('redis')));
```

## Scenes (multi-step conversations)

A scene is a list of steps. Step 0 runs when the chat enters the scene; every later
message of that chat goes to the current step until the scene ends. State lives in the
session, so scenes survive restarts and work with webhooks. `/cancel` leaves any scene.

```php
use Pam\Telegram\Scene;

$bot->scene('saque',
    function (Context $ctx, Scene $scene) {
        $ctx->reply('Qual valor?');
        $scene->next();
    },
    function (Context $ctx, Scene $scene) {
        $value = (float) str_replace(',', '.', (string) $ctx->text());
        if ($value <= 0) {
            return $ctx->reply('Valor inválido, tente de novo.'); // same step runs again
        }
        $scene->data['valor'] = $value;
        $ctx->reply('Qual a chave Pix?');
        $scene->next();
    },
    function (Context $ctx, Scene $scene) {
        $ctx->reply("Saque de R$ {$scene->data['valor']} para {$ctx->text()} solicitado.");
        $scene->leave();
    },
);

$bot->command('saque', fn (Context $ctx) => $ctx->enter('saque'));
```

`$scene->next()`, `back()`, `to($step)`, `leave()`; a step that calls none of them runs
again on the next message. Scenes expire after 15 minutes idle (`sceneTtl`).

## Webhooks

```php
$bot = new Bot($token, webhookSecret: getenv('TELEGRAM_WEBHOOK_SECRET'));
$bot->setWebhook('https://example.com/telegram'); // once
```

`handleWebhook($body, $secretHeader)` returns the status to answer: `401` for a wrong
secret, `400` for a bad body, otherwise `200`. Handler errors still answer `200` so
Telegram does not redeliver the update in a loop.

```php
// PAM / Nimbus
$app->post('/telegram', fn ($request, $response) => $response->json([], $bot->handleWebhook(
    $request->body(),
    $request->getHeader('x-telegram-bot-api-secret-token'),
)));

// Laravel
Route::post('/telegram', fn (Request $r) => response('', $bot->handleWebhook(
    $r->getContent(),
    $r->header('X-Telegram-Bot-Api-Secret-Token'),
)));

// Plain PHP
http_response_code($bot->handleWebhook(
    file_get_contents('php://input'),
    $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? null,
));
```

## API client

Every Bot API method works, including ones released after this package:

```php
$api = $bot->api; // or new Api($token)
$api->sendMessage(chat_id: 42, text: 'Oi');
$api->sendMessage(['chat_id' => 42, 'text' => 'Oi']);
$api->sendMediaGroup(chat_id: 42, media: [
    ['type' => 'photo', 'media' => InputFile::fromPath('a.jpg')], // uploaded as attach://
    ['type' => 'photo', 'media' => 'AgACAgEAAx…'],               // existing file_id
]);
$bytes = $api->download($fileId);
```

- `TelegramException` (`errorCode`, `description`, `retryAfter()`, `migrateToChatId()`) when Telegram says no.
- `TransportException` when the Bot API cannot be reached. Messages never contain the token.
- HTTP 429 is retried automatically after `retry_after` (up to `maxRetries`, `maxRetryAfter`).
  Network errors are not retried, so a message is never sent twice.
- Broadcasting? Pass `new RateLimiter()` to the `Api` to stay under 30 msg/s overall,
  1 msg/s per private chat and 20 msg/min per group.
- Self-hosted [Bot API server](https://github.com/tdlib/telegram-bot-api): `new Api($token, baseUrl: 'http://localhost:8081')`.

### Transports

`AutoTransport` (default) uses ext-curl with a reused connection, then the PAM runtime
HTTP client, then PHP streams: no extension is required. Pass `new PamTransport()` to
make Bot API calls non-blocking inside a PAM request Fiber, or implement `Transport`
yourself.

## Testing your bot

Implement `Transport` with canned responses and call `$bot->handle($update)` with an
update array: no network needed. See `tests/Support/FakeTransport.php`.

## License

Apache-2.0. API design inspired by [grammY](https://grammy.dev) (MIT); no code was copied.
Not affiliated with Telegram.
