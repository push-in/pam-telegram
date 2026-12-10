# Changelog

## 0.2.1 - 2026-12-10

### Security

- **A scene belongs to the channel a member speaks as.** Messages sent "as a channel" in a group all come
  from Telegram's `Channel_Bot` (`from.id` 136817688), and the scene's owner was `from.id`: a member speaking
  as one channel could answer the steps of, or `/cancel`, the scene that another member entered as another
  channel. The owner is now `sender_chat.id` when the message has one, otherwise `from.id`, so a scene saved by
  0.2.0 for a member keeps working. Anonymous admins of a group all speak as the group and still share its
  scene. `Context::senderId()` returns that identity.

## 0.2.0 - 2026-12-09

### Security

- **Webhooks need a secret.** `handleWebhook()` accepted any update when the `Bot` had no `webhookSecret`, the
  default, so anyone who knew the webhook URL could forge one: any `from.id` (past an admin check), a
  `successful_payment`, or messages that make the bot reply, edit or delete in its chats. Without a
  `webhookSecret` it now answers `401` to every update and logs why once; `allowUnsignedWebhook: true` accepts
  unsigned updates on purpose. `setWebhook()` refuses to run without a secret, and a `secret_token` in its
  `$extra` that differs from the bot's is an error, no longer dropped. `Bot::generateWebhookSecret()` makes one
  (32 random bytes, in hex).
- **Scene steps run after the middleware.** An active scene took the update before any `use()` middleware, so
  authorization, ban and rate-limit middleware never saw scene steps. With the default per-chat session, any
  member of a group could answer the steps of a scene another member had opened: a non-admin confirmed the
  admin's transfer. A scene now takes the update where the handlers start, after the middleware added before
  them, and it belongs to the member who entered it: other members' updates go to the handlers.
  `$ctx->enter($name, shared: true)` lets anyone in the chat answer a scene. `/cancel` leaves only the
  sender's scene.
- **The bot token stays out of exception traces.** `Api` and every transport mark the request URL
  `#[\SensitiveParameter]`. PHP keeps the arguments of every frame unless `zend.exception_ignore_args` is on
  (PAM leaves it off), and error reporters send them. `Api` turns any exception of a transport into a
  `TransportException` without the token and without the original exception. The PAM runtime's request
  cancellation is the exception: it is rethrown unchanged. `PamTransport` no longer chains the HTTP client's
  exception, and `StreamTransport` keeps `fopen()`'s warning, which holds the URL, from the application's error
  handler.

### Upgrading

- Require `pushinbr/pam-telegram:^0.2`. In Composer, `^0.1` means `>=0.1.0 <0.2.0`, so a project that requires
  `^0.1` stays on 0.1.3, which accepts forged updates, even after `composer update`.
- A webhook bot without a `webhookSecret` answers `401` to every update. Make a secret with
  `Bot::generateWebhookSecret()`, pass it to the `Bot` as `webhookSecret`, and call `setWebhook()` again so
  Telegram sends it.
- Middleware added before your first handler also runs for scene steps now. One that stops updates (an admin
  check) also stops the scene steps of the members it rejects.
- In a group, a scene follows the member who entered it. Enter a scene the whole chat answers with
  `shared: true`. A scene saved in a session by 0.1.x does not record its member, so it ends at the next update.
- `Api` reports a transport's exceptions other than `TransportException` as a `TransportException`
  ("Bot API request failed (Class): message").

## 0.1.3 - 2026-12-02

- Documentation links point to https://pamphp.com. No code changes.

## 0.1.2 - 2026-12-02

- Stop long polling gracefully on `Ctrl+C` (SIGINT) and SIGTERM under the PAM runtime. `run()` only trapped
  signals when `PHP_SAPI` was `cli`, but `pam bot.php` runs as `embed`, so the bot died without confirming the
  updates it had handled. It now uses the runtime signal API (`Pam\Async\onSignal()`) when available and pcntl on
  plain PHP, and leaves signals alone inside a PAM request and under PHP-FPM.
- The first signal hands SIGINT/SIGTERM back to their previous handlers, so a second `Ctrl+C` quits at once.

## 0.1.1 - 2026-12-02

- README: PAM-first quick start (install PAM, `pam composer require`, `pam bot.php`) following the ecosystem layout.
- Tests, fixtures and docblocks use English, app-neutral examples.

## 0.1.0 - 2026-12-02

First release.

- `Bot`: middleware chain, `on()` filter queries, `command()`, `hears()`, `callbackQuery()`, `catch()`.
- Long polling (`run()`) with backoff, signal handling and update confirmation on stop.
- Webhooks (`handleWebhook()`, `setWebhook()`) with constant-time secret check.
- `Context` shortcuts: `reply`, `replyWithPhoto`, `replyWithDocument`, `typing`, `answer`, `edit`, `editMarkup`, `delete`.
- Per-chat sessions: `MemorySessionStore` (bounded) and `CacheSessionStore` (PSR-16).
- Wizard scenes stored in the session, with `/cancel`.
- `Api`: every Bot API method, multipart uploads with `attach://`, file download, 429 auto-retry, optional `RateLimiter`.
- Transports: cURL (keep-alive), PAM runtime client, PHP streams.
- `InlineKeyboard`, `Keyboard`, `Format::html()`, `Format::markdownV2()`.
