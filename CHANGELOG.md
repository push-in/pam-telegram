# Changelog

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
