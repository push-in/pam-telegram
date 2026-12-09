<?php

declare(strict_types=1);

namespace Pam\Telegram;

use Pam\Telegram\Exception\TelegramException;
use Pam\Telegram\Exception\TransportException;
use Pam\Telegram\Transport\AutoTransport;
use Pam\Telegram\Transport\Response;
use Pam\Telegram\Transport\RuntimeCancellation;
use Pam\Telegram\Transport\Transport;

/**
 * Bot API client. Every Bot API method works, typed or not:
 *
 *     $api->sendMessage(chat_id: 42, text: 'Hi');
 *     $api->sendMessage(['chat_id' => 42, 'text' => 'Hi']);
 *     $api->call('sendMessage', ['chat_id' => 42, 'text' => 'Hi']);
 *
 * @method mixed getMe()
 * @method mixed logOut()
 * @method mixed close()
 * @method mixed getUpdates(mixed ...$params)
 * @method mixed setWebhook(mixed ...$params)
 * @method mixed deleteWebhook(mixed ...$params)
 * @method mixed getWebhookInfo()
 * @method mixed sendMessage(mixed ...$params)
 * @method mixed forwardMessage(mixed ...$params)
 * @method mixed copyMessage(mixed ...$params)
 * @method mixed sendPhoto(mixed ...$params)
 * @method mixed sendAudio(mixed ...$params)
 * @method mixed sendDocument(mixed ...$params)
 * @method mixed sendVideo(mixed ...$params)
 * @method mixed sendAnimation(mixed ...$params)
 * @method mixed sendVoice(mixed ...$params)
 * @method mixed sendMediaGroup(mixed ...$params)
 * @method mixed sendLocation(mixed ...$params)
 * @method mixed sendContact(mixed ...$params)
 * @method mixed sendPoll(mixed ...$params)
 * @method mixed sendChatAction(mixed ...$params)
 * @method mixed sendInvoice(mixed ...$params)
 * @method mixed getFile(mixed ...$params)
 * @method mixed getChat(mixed ...$params)
 * @method mixed getChatMember(mixed ...$params)
 * @method mixed banChatMember(mixed ...$params)
 * @method mixed unbanChatMember(mixed ...$params)
 * @method mixed answerCallbackQuery(mixed ...$params)
 * @method mixed answerInlineQuery(mixed ...$params)
 * @method mixed answerPreCheckoutQuery(mixed ...$params)
 * @method mixed setMyCommands(mixed ...$params)
 * @method mixed editMessageText(mixed ...$params)
 * @method mixed editMessageCaption(mixed ...$params)
 * @method mixed editMessageMedia(mixed ...$params)
 * @method mixed editMessageReplyMarkup(mixed ...$params)
 * @method mixed deleteMessage(mixed ...$params)
 * @method mixed deleteMessages(mixed ...$params)
 * @method mixed setMessageReaction(mixed ...$params)
 */
final class Api
{
    private const MAX_RESPONSE_BYTES = 64 * 1024 * 1024;

    private readonly Transport $transport;
    private readonly string $baseUrl;
    private readonly \Closure $sleep;

    public function __construct(
        #[\SensitiveParameter] private readonly string $token,
        ?Transport $transport = null,
        string $baseUrl = 'https://api.telegram.org',
        private readonly float $timeout = 15.0,
        private readonly int $maxRetries = 3,
        private readonly float $maxRetryAfter = 60.0,
        private readonly ?RateLimiter $rateLimiter = null,
        ?\Closure $sleep = null,
    ) {
        if (preg_match('/^\d{1,20}:[A-Za-z0-9_-]{20,128}$/D', $token) !== 1) {
            throw new \InvalidArgumentException('Telegram bot token is invalid.');
        }
        $scheme = parse_url($baseUrl, PHP_URL_SCHEME);
        if (!in_array($scheme, ['https', 'http'], true) || parse_url($baseUrl, PHP_URL_HOST) === null) {
            throw new \InvalidArgumentException('Bot API base URL must be an http(s) URL.');
        }
        if ($timeout <= 0 || $maxRetries < 0 || $maxRetryAfter < 0) {
            throw new \InvalidArgumentException('Bot API limits must be positive.');
        }
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->transport = $transport ?? new AutoTransport();
        $this->sleep = $sleep ?? Sleep::default();
    }

    /**
     * Calls any Bot API method. Waits and retries when Telegram answers 429
     * (flood control). Network errors are not retried, so a send is never duplicated.
     *
     * @param array<string, mixed> $params
     *
     * @throws TelegramException|TransportException
     */
    public function call(string $method, array $params = [], ?float $timeout = null): mixed
    {
        if (preg_match('/^[a-zA-Z][a-zA-Z0-9]{0,63}$/D', $method) !== 1) {
            throw new \InvalidArgumentException('Bot API method name is invalid.');
        }
        $this->rateLimiter?->throttle($method, $params);
        [$body, $headers] = Payload::encode($params);
        $url = $this->baseUrl . '/bot' . $this->token . '/' . $method;

        for ($attempt = 0; ; ++$attempt) {
            $response = $this->send('POST', $url, $headers, $body, $timeout ?? $this->timeout);
            $data = json_decode($response->body, true);
            if (!is_array($data) || !is_bool($data['ok'] ?? null)) {
                throw new TransportException("Bot API returned an invalid response (HTTP {$response->status}).");
            }
            if ($data['ok']) {
                return $data['result'] ?? null;
            }
            $error = TelegramException::fromResponse($method, $data, $response->status);
            $retryAfter = $error->retryAfter();
            if ($retryAfter === null || $attempt >= $this->maxRetries || $retryAfter > $this->maxRetryAfter) {
                throw $error;
            }
            ($this->sleep)((float) $retryAfter);
        }
    }

    /**
     * Downloads a file by file_id. The public Bot API serves files up to 20 MB.
     *
     * @throws TelegramException|TransportException
     */
    public function download(string $fileId, int $maxBytes = 20 * 1024 * 1024): string
    {
        $file = $this->call('getFile', ['file_id' => $fileId]);
        $path = is_array($file) ? ($file['file_path'] ?? null) : null;
        if (!is_string($path) || $path === '' || str_contains($path, '..')) {
            throw new TransportException('Bot API did not return a downloadable file path.');
        }
        $url = $this->baseUrl . '/file/bot' . $this->token . '/'
            . str_replace('%2F', '/', rawurlencode(ltrim($path, '/')));
        $response = $this->send('GET', $url, [], '', max($this->timeout, 60.0), $maxBytes);
        if ($response->status !== 200) {
            throw new TransportException("File download failed (HTTP {$response->status}).");
        }

        return $response->body;
    }

    /**
     * @param array<mixed> $arguments
     */
    public function __call(string $name, array $arguments): mixed
    {
        if (count($arguments) === 1 && array_key_first($arguments) === 0 && is_array($arguments[0])) {
            $params = $arguments[0];
        } else {
            $params = [];
            foreach ($arguments as $key => $value) {
                if (!is_string($key)) {
                    throw new \InvalidArgumentException('Pass Bot API parameters as named arguments or as one array.');
                }
                $params[$key] = $value;
            }
        }
        /** @var array<string, mixed> $params */
        return $this->call($name, $params);
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['baseUrl' => $this->baseUrl, 'token' => '***'];
    }

    /** @param array<string, string> $headers */
    private function send(
        string $method,
        #[\SensitiveParameter] string $url,
        array $headers,
        string $body,
        float $timeout,
        int $maxBytes = self::MAX_RESPONSE_BYTES,
    ): Response {
        try {
            return $this->transport->request($method, $url, $headers, $body, $timeout, $maxBytes);
        } catch (\Throwable $error) {
            if (RuntimeCancellation::matches($error)) {
                throw $error; // the client left: PAM unwinds the request with it
            }
            // A new exception without the previous one: a transport might have put the URL (and
            // so the token) in its message, its trace arguments or an exception it wrapped.
            $message = str_replace($this->token, '***', $error->getMessage());
            throw new TransportException(
                $error instanceof TransportException ? $message : 'Bot API request failed (' . $error::class . '): ' . $message,
            );
        }
    }
}
