<?php

declare(strict_types=1);

namespace Pam\Telegram;

use Pam\Telegram\Exception\TelegramException;
use Pam\Telegram\Exception\TransportException;
use Pam\Telegram\Session\MemorySessionStore;
use Pam\Telegram\Session\SessionStore;
use Pam\Telegram\Transport\Transport;

/**
 * Middleware-based Telegram bot.
 *
 *     $bot = new Bot(getenv('TELEGRAM_TOKEN'));
 *     $bot->command('start', fn (Context $ctx) => $ctx->reply('Hello!'));
 *     $bot->on('message:photo', fn (Context $ctx) => $ctx->reply('Nice photo'));
 *     $bot->run();                                   // long polling, or:
 *     $status = $bot->handleWebhook($body, $secret); // webhook
 */
final class Bot
{
    public const SCENE_KEY = '__scene';

    public readonly Api $api;

    /** @var list<\Closure(Context, \Closure(): mixed): mixed> */
    private array $middleware = [];
    /** @var array<string, list<\Closure(Context, Scene): mixed>> */
    private array $scenes = [];
    /** @var list<string> */
    private array $cancelCommands = ['cancel'];
    private ?\Closure $errorHandler = null;
    private ?SessionStore $sessions;
    /** @var \Closure(Context): ?string */
    private \Closure $sessionKey;
    private \Closure $sleep;
    private bool $running = false;

    /**
     * @param SessionStore|false|null $sessions null = in-memory store, false = no sessions
     * @param ?\Closure(Context): ?string $sessionKey defaults to the chat id
     */
    public function __construct(
        #[\SensitiveParameter] string|Api $token,
        ?Transport $transport = null,
        SessionStore|false|null $sessions = null,
        ?\Closure $sessionKey = null,
        private ?string $username = null,
        #[\SensitiveParameter] private readonly ?string $webhookSecret = null,
        private readonly float $sceneTtl = 900.0,
        ?\Closure $sleep = null,
    ) {
        $this->sleep = $sleep ?? Sleep::default();
        $this->api = $token instanceof Api ? $token : new Api($token, $transport, sleep: $this->sleep);
        $this->sessions = $sessions === false ? null : ($sessions ?? new MemorySessionStore());
        $this->sessionKey = $sessionKey ?? static function (Context $ctx): ?string {
            $id = $ctx->chatId() ?? $ctx->userId();

            return $id === null ? null : (string) $id;
        };
        if ($webhookSecret !== null && preg_match('/^[A-Za-z0-9_-]{1,256}$/D', $webhookSecret) !== 1) {
            throw new \InvalidArgumentException('Webhook secret must be 1-256 characters of A-Z, a-z, 0-9, _ or -.');
        }
    }

    /**
     * Adds middleware: fn (Context $ctx, Closure $next). Call $next() to continue the chain.
     */
    public function use(callable $middleware): self
    {
        $this->middleware[] = \Closure::fromCallable($middleware);

        return $this;
    }

    /**
     * Runs $handler for updates matching a filter query (or any of several).
     *
     * @param string|list<string> $filter
     */
    public function on(string|array $filter, callable $handler): self
    {
        $filters = (array) $filter;
        $handler = \Closure::fromCallable($handler);

        return $this->use(static function (Context $ctx, \Closure $next) use ($filters, $handler): mixed {
            foreach ($filters as $query) {
                if (Filter::matches($ctx->update, $query)) {
                    return $handler($ctx, $next);
                }
            }

            return $next();
        });
    }

    /**
     * /command handler. $ctx->match holds the text after the command.
     *
     * @param string|list<string> $names
     */
    public function command(string|array $names, callable $handler): self
    {
        $names = array_map(static fn (string $name): string => strtolower(ltrim($name, '/')), (array) $names);
        $handler = \Closure::fromCallable($handler);

        return $this->use(function (Context $ctx, \Closure $next) use ($names, $handler): mixed {
            $command = $ctx->command();
            if ($command === null || !in_array($command['name'], $names, true) || !$this->addressedToMe($command['mention'])) {
                return $next();
            }
            $ctx->match = $command['args'];

            return $handler($ctx, $next);
        });
    }

    /**
     * Text handler: exact text, or a regex such as '/^pay (\d+)$/i' ($ctx->match = groups).
     */
    public function hears(string $pattern, callable $handler): self
    {
        return $this->matching($pattern, $handler, static fn (Context $ctx): ?string => $ctx->text());
    }

    /**
     * Button handler: exact callback data or a regex. Remember $ctx->answer().
     */
    public function callbackQuery(string $pattern, callable $handler): self
    {
        return $this->matching($pattern, $handler, static fn (Context $ctx): ?string => $ctx->callbackData());
    }

    /**
     * Registers a wizard scene. Enter it with $ctx->enter($name); step 0 runs at once,
     * each later update of that chat goes to the current step: fn (Context $ctx, Scene $scene).
     */
    public function scene(string $name, callable ...$steps): self
    {
        if ($steps === []) {
            throw new \InvalidArgumentException('A scene needs at least one step.');
        }
        $this->scenes[$name] = array_values(array_map(\Closure::fromCallable(...), $steps));

        return $this;
    }

    /**
     * Commands that abort any scene (default /cancel). The update then continues
     * through the middleware, so a /cancel handler can still answer.
     *
     * @param list<string> $commands
     */
    public function cancelScenesOn(array $commands): self
    {
        $this->cancelCommands = array_map(static fn (string $c): string => strtolower(ltrim($c, '/')), $commands);

        return $this;
    }

    /** Error handler: fn (Throwable $error, Context $ctx). Without one, errors are rethrown. */
    public function catch(callable $handler): self
    {
        $this->errorHandler = \Closure::fromCallable($handler);

        return $this;
    }

    /**
     * Handles one update (from getUpdates or a webhook).
     *
     * @param array<string, mixed> $update
     */
    public function handle(array $update): void
    {
        $ctx = new Context($update, $this->api, $this);
        $sessions = $this->sessions;
        $key = $sessions === null ? null : ($this->sessionKey)($ctx);
        $original = [];
        if ($key !== null) {
            $ctx->session = $original = $sessions->read($key) ?? [];
        }

        try {
            if (!$this->runScene($ctx)) {
                $this->runChain($ctx, 0);
            }
        } catch (\Throwable $error) {
            if ($this->errorHandler === null) {
                throw $error;
            }
            ($this->errorHandler)($error, $ctx);
        } finally {
            if ($key !== null && $ctx->session !== $original) {
                $ctx->session === []
                    ? $sessions->delete($key)
                    : $sessions->write($key, $ctx->session);
            }
        }
    }

    /**
     * Webhook entry point. Returns the HTTP status to answer with. Handler errors
     * still answer 200, so Telegram does not redeliver the update in a loop.
     */
    public function handleWebhook(string $body, ?string $secretToken = null): int
    {
        if (
            $this->webhookSecret !== null
            && ($secretToken === null || !hash_equals($this->webhookSecret, $secretToken))
        ) {
            return 401;
        }
        try {
            $update = json_decode($body, true, 128, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return 400;
        }
        if (!is_array($update) || !is_int($update['update_id'] ?? null)) {
            return 400;
        }
        /** @var array<string, mixed> $update */
        $this->handleSafely($update);

        return 200;
    }

    /**
     * Points Telegram at your webhook URL, with the configured secret.
     *
     * @param array<string, mixed> $extra allowed_updates, max_connections, drop_pending_updates…
     */
    public function setWebhook(string $url, array $extra = []): mixed
    {
        return $this->api->call('setWebhook', ['url' => $url, 'secret_token' => $this->webhookSecret] + $extra);
    }

    /**
     * Long polling. Blocks until stop(), SIGINT/SIGTERM (CLI with pcntl) or $shouldStop() returns true.
     * Telegram holds each request open for $timeout seconds, so an idle bot costs nothing.
     *
     * @param list<string> $allowedUpdates empty = Telegram's default set
     * @param ?\Closure(): bool $shouldStop
     */
    public function run(
        int $timeout = 30,
        array $allowedUpdates = [],
        bool $dropPendingUpdates = false,
        int $limit = 100,
        ?\Closure $shouldStop = null,
    ): void {
        if ($timeout < 0 || $timeout > 50 || $limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException('Polling timeout must be 0-50 s and limit 1-100.');
        }
        $this->api->call('deleteWebhook', ['drop_pending_updates' => $dropPendingUpdates]);
        $this->running = true;
        $restoreSignals = $this->trapSignals();
        $offset = 0;
        $failures = 0;

        try {
            while ($this->running && !($shouldStop !== null && $shouldStop())) {
                try {
                    $updates = $this->api->call('getUpdates', [
                        'offset' => $offset ?: null,
                        'limit' => $limit,
                        'timeout' => $timeout,
                        'allowed_updates' => $allowedUpdates ?: null,
                    ], $timeout + 15.0);
                    $failures = 0;
                } catch (TelegramException $error) {
                    // 401 = bad token, 409 = another instance or a webhook is active.
                    if (in_array($error->errorCode, [401, 404, 409], true)) {
                        throw $error;
                    }
                    ($this->sleep)(min(30.0, 2 ** $failures++));
                    continue;
                } catch (TransportException) {
                    ($this->sleep)(min(30.0, 2 ** $failures++));
                    continue;
                }

                foreach (is_array($updates) ? $updates : [] as $update) {
                    if (!is_array($update) || !is_int($update['update_id'] ?? null)) {
                        continue;
                    }
                    $offset = max($offset, $update['update_id'] + 1);
                    /** @var array<string, mixed> $update */
                    $this->handleSafely($update);
                    if (!$this->running) {
                        break;
                    }
                }
            }
        } finally {
            $this->running = false;
            $restoreSignals();
            if ($offset > 0) {
                // Confirm handled updates so a restart does not process them again.
                try {
                    $this->api->call('getUpdates', ['offset' => $offset, 'limit' => 1, 'timeout' => 0]);
                } catch (\Throwable) {
                }
            }
        }
    }

    public function stop(): void
    {
        $this->running = false;
    }

    /** Bot username, from the constructor or getMe (fetched once). */
    public function username(): string
    {
        if ($this->username === null) {
            $me = $this->api->call('getMe');
            $this->username = is_array($me) && is_string($me['username'] ?? null) ? $me['username'] : '';
        }

        return $this->username;
    }

    /**
     * @internal Use Context::enter().
     *
     * @param array<string, mixed> $data
     */
    public function enterScene(Context $ctx, string $name, array $data): void
    {
        if (!isset($this->scenes[$name])) {
            throw new \InvalidArgumentException("Scene {$name} is not registered.");
        }
        if ($this->sessions === null || ($this->sessionKey)($ctx) === null) {
            throw new \LogicException('Scenes need sessions and an update with a chat.');
        }
        $state = ['id' => bin2hex(random_bytes(6)), 'name' => $name, 'step' => 0, 'data' => $data, 'expires' => 0.0];
        $ctx->session[self::SCENE_KEY] = $state;
        $this->runStep($ctx, $state);
    }

    /** True when the update was consumed by a scene step. */
    private function runScene(Context $ctx): bool
    {
        $state = $ctx->session[self::SCENE_KEY] ?? null;
        if (!is_array($state)) {
            return false;
        }
        if (
            !is_string($state['id'] ?? null)
            || !is_string($state['name'] ?? null)
            || !is_int($state['step'] ?? null)
            || !is_array($state['data'] ?? null)
            || !is_float($state['expires'] ?? null) && !is_int($state['expires'] ?? null)
            || $state['expires'] < microtime(true)
            || !isset($this->scenes[$state['name']][$state['step']])
        ) {
            unset($ctx->session[self::SCENE_KEY]);

            return false;
        }
        $command = $ctx->command();
        if ($command !== null && in_array($command['name'], $this->cancelCommands, true)) {
            unset($ctx->session[self::SCENE_KEY]);

            return false;
        }
        /** @var array{id: string, name: string, step: int, data: array<string, mixed>, expires: float|int} $state */
        $this->runStep($ctx, $state);

        return true;
    }

    /** @param array{id: string, name: string, step: int, data: array<string, mixed>, expires: float|int} $state */
    private function runStep(Context $ctx, array $state): void
    {
        $steps = $this->scenes[$state['name']];
        $scene = new Scene($state['name'], $state['step'], $state['data'], count($steps));
        $previous = $ctx->scene;
        $ctx->scene = $scene;
        try {
            $steps[$state['step']]($ctx, $scene);
        } finally {
            $ctx->scene = $previous;
            $current = $ctx->session[self::SCENE_KEY] ?? null;
            // The step may have entered another scene or left this one: keep that.
            if (is_array($current) && ($current['id'] ?? null) === $state['id']) {
                $next = $scene->nextStep();
                if ($next === null) {
                    unset($ctx->session[self::SCENE_KEY]);
                } else {
                    $ctx->session[self::SCENE_KEY] = [
                        'step' => $next,
                        'data' => $scene->data,
                        'expires' => microtime(true) + $this->sceneTtl,
                    ] + $state;
                }
            }
        }
    }

    private function runChain(Context $ctx, int $index): mixed
    {
        $middleware = $this->middleware[$index] ?? null;
        if ($middleware === null) {
            return null;
        }
        $called = false;

        return $middleware($ctx, function () use ($ctx, $index, &$called): mixed {
            if ($called) {
                throw new \LogicException('next() was called more than once.');
            }
            $called = true;

            return $this->runChain($ctx, $index + 1);
        });
    }

    /** @param \Closure(Context, \Closure(): mixed): mixed|callable $handler */
    private function matching(string $pattern, callable $handler, \Closure $subject): self
    {
        $regex = self::isRegex($pattern);
        $handler = \Closure::fromCallable($handler);

        return $this->use(static function (Context $ctx, \Closure $next) use ($pattern, $regex, $handler, $subject): mixed {
            $value = $subject($ctx);
            if (!is_string($value)) {
                return $next();
            }
            if ($regex) {
                if (preg_match($pattern, $value, $groups) !== 1) {
                    return $next();
                }
                $ctx->match = $groups;
            } elseif ($value === $pattern) {
                $ctx->match = $value;
            } else {
                return $next();
            }

            return $handler($ctx, $next);
        });
    }

    private function addressedToMe(?string $mention): bool
    {
        return $mention === null || strcasecmp($mention, $this->username()) === 0;
    }

    /** @param array<string, mixed> $update */
    private function handleSafely(array $update): void
    {
        try {
            $this->handle($update);
        } catch (\Throwable $error) {
            // One bad update must not stop the bot. Add catch() to handle errors yourself.
            error_log(sprintf(
                '[pam-telegram] update %s failed: %s: %s',
                is_int($update['update_id'] ?? null) ? (string) $update['update_id'] : '?',
                $error::class,
                $error->getMessage(),
            ));
        }
    }

    /** @return \Closure(): void */
    private function trapSignals(): \Closure
    {
        if (PHP_SAPI !== 'cli' || !\function_exists('pcntl_signal') || !\function_exists('pcntl_async_signals')) {
            return static function (): void {
            };
        }
        $async = pcntl_async_signals(true);
        $previous = [SIGINT => pcntl_signal_get_handler(SIGINT), SIGTERM => pcntl_signal_get_handler(SIGTERM)];
        $stop = function (): void {
            $this->stop();
        };
        pcntl_signal(SIGINT, $stop);
        pcntl_signal(SIGTERM, $stop);

        return static function () use ($previous, $async): void {
            foreach ($previous as $signal => $handler) {
                pcntl_signal($signal, $handler);
            }
            pcntl_async_signals($async);
        };
    }

    private static function isRegex(string $pattern): bool
    {
        if (strlen($pattern) < 3 || !in_array($pattern[0], ['/', '#', '~'], true)) {
            return false;
        }
        set_error_handler(static fn (): bool => true);
        try {
            return preg_match($pattern, '') !== false;
        } finally {
            restore_error_handler();
        }
    }
}
