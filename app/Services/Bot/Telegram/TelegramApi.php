<?php

declare(strict_types=1);

namespace App\Services\Bot\Telegram;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class TelegramApi
{
    public function __construct(private readonly string $token) {}

    public function __invoke(string $method, array $data = [], int $timeout = 8): mixed
    {
        $file = $data['_file'] ?? null;
        if (is_array($file)) {
            unset($data['_file']);

            return $this->postMultipart(
                $this,
                $method,
                $file['field'],
                $file['bytes'],
                $file['name'],
                $file['mime'] ?? 'application/octet-stream',
                $data,
                max($timeout, 20),
                $method.': Telegram временно недоступен.',
            );
        }
        try {
            $response = Http::connectTimeout(3)->timeout($timeout)->withoutRedirecting()
                ->withBody(json_encode((object) $data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'application/json')
                ->post($this->url($method));
        } catch (ConnectionException) {
            throw new TelegramError($method.': Telegram временно недоступен.');
        }

        return $this->result($method, $response);
    }

    private function url(string $method): string
    {
        return "https://api.telegram.org/bot{$this->token}/{$method}";
    }

    /** Build a bold entity covering the leading title line when text starts with "Title\n\nBody". */
    public static function boldHeadingEntities(string $text): array
    {
        if (! preg_match('/^([^\n]+)\n\n/u', $text, $match)) {
            return [];
        }

        $length = self::utf16Length($match[1]);

        return $length > 0 ? [['type' => 'bold', 'offset' => 0, 'length' => $length]] : [];
    }

    /** Build a bold entity for the first occurrence of a single-line heading within text. */
    public static function boldLineEntity(string $text, string $line): ?array
    {
        return self::inlineEntity($text, $line);
    }

    /** Build an inline entity (bold, text_link, code) for the N-th occurrence of a substring within text. */
    public static function inlineEntity(
        string $text,
        string $substring,
        string $type = 'bold',
        ?string $url = null,
        int $occurrence = 1,
    ): ?array {
        if ($substring === '' || $occurrence < 1) {
            return null;
        }
        $offset = 0;
        $pos = false;
        for ($i = 0; $i < $occurrence; $i++) {
            $pos = strpos($text, $substring, $offset);
            if ($pos === false) {
                return null;
            }
            $offset = $pos + strlen($substring);
        }
        $entity = [
            'type' => $type,
            'offset' => self::utf16Length(substr($text, 0, $pos)),
            'length' => self::utf16Length($substring),
        ];
        if ($type === 'text_link' && $url !== null && $url !== '') {
            $entity['url'] = $url;
        }

        return $entity;
    }

    public static function utf16Length(string $text): int
    {
        return (int) (strlen(mb_convert_encoding($text, 'UTF-16BE', 'UTF-8')) / 2);
    }

    private function result(string $method, Response $response): mixed
    {
        $data = $response->json();
        if (! ($data['ok'] ?? false)) {
            throw new TelegramError(
                $method.': '.($data['description'] ?? 'некорректный ответ Telegram'),
                (int) ($data['error_code'] ?? $response->status()),
            );
        }

        return $data['result'];
    }

    /** Transfer a Telegram file to the target bot and remove the temporary upload message from the author's chat. */
    public function transfer(TelegramApi $target, int $user, string $kind, string $id, ?string $fileName = null): string
    {
        [$bytes, $uploadName, $mime] = $this->downloadMedia($id, $fileName);
        $method = 'send'.str_replace('_', '', ucwords($kind, '_'));
        $result = $this->postMultipart(
            $target,
            $method,
            $kind,
            $bytes,
            $uploadName,
            $mime,
            ['chat_id' => $user, 'disable_notification' => true],
            20,
            'Не удалось отправить материал в бот проекта.',
        );
        $media = $kind === 'photo' ? end($result['photo']) : ($result[$kind] ?? []);
        if (! isset($media['file_id'])) {
            throw new TelegramError('Бот проекта не получил материал.', 400);
        }
        if (isset($result['message_id'])) {
            try {
                $target('deleteMessage', ['chat_id' => $user, 'message_id' => $result['message_id']]);
            } catch (TelegramError) {
            }
        }

        return $media['file_id'];
    }

    /** Copy a Telegram file stored in this bot and send it directly via the target bot with caption and buttons. */
    public function deliverCopy(
        TelegramApi $target,
        int $user,
        string $kind,
        string $id,
        string $body = '',
        array $buttons = [],
        ?string $fileName = null,
        ?array $entities = null,
    ): void {
        [$bytes, $uploadName, $mime] = $this->downloadMedia($id, $fileName);
        $method = 'send'.str_replace('_', '', ucwords($kind, '_'));
        $params = ['chat_id' => $user];
        if ($body !== '' && $kind !== 'video_note') {
            $params['caption'] = $body;
            if ($entities !== null && $entities !== []) {
                $params['caption_entities'] = $entities;
            }
        }
        if ($buttons !== []) {
            $params['reply_markup'] = ['inline_keyboard' => $buttons];
        }
        $this->postMultipart(
            $target,
            $method,
            $kind,
            $bytes,
            $uploadName,
            $mime,
            $params,
            20,
            'Не удалось отправить материал для предпросмотра.',
        );
    }

    /** Send a multipart/form-data file upload request to the target bot API and return the decoded result. */
    private function postMultipart(
        TelegramApi $target,
        string $method,
        string $field,
        string $bytes,
        string $fileName,
        string $mime,
        array $params,
        int $timeout,
        string $connectionError,
    ): mixed {
        $encoded = [];
        foreach ($params as $key => $value) {
            $encoded[$key] = is_array($value)
                ? json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
                : (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value);
        }
        try {
            $response = Http::connectTimeout(3)->timeout($timeout)->withoutRedirecting()
                ->attach($field, $bytes, $fileName, ['Content-Type' => $mime])
                ->post($target->url($method), $encoded);
        } catch (ConnectionException) {
            throw new TelegramError($connectionError);
        }

        return $target->result($method, $response);
    }

    /**
     * Download a Telegram file (up to 20 MB) into memory.
     *
     * @return array{0: string, 1: string, 2: string} bytes, file name, detected mime type
     */
    public function downloadMedia(string $id, ?string $fileName = null): array
    {
        $file = ($this)('getFile', ['file_id' => $id]);
        $path = $file['file_path'] ?? '';
        if ($path === '' || ($file['file_size'] ?? 0) > 20 * 1024 * 1024) {
            throw new TelegramError('Telegram не предоставил файл для переноса.', 400);
        }
        $stream = tmpfile();
        if ($stream === false) {
            throw new RuntimeException('Не удалось создать временный файл для переноса.');
        }
        try {
            $encodedPath = implode('/', array_map('rawurlencode', explode('/', $path)));
            $temporary = stream_get_meta_data($stream)['uri'];
            try {
                $download = Http::connectTimeout(3)->timeout(15)->withoutRedirecting()
                    ->sink($temporary)
                    ->get("https://api.telegram.org/file/bot{$this->token}/{$encodedPath}");
            } catch (ConnectionException) {
                throw new TelegramError('Не удалось загрузить материал для переноса.');
            }
            if (! $download->successful()) {
                throw new TelegramError('Не удалось загрузить материал для переноса.');
            }
            if (filesize($temporary) > 20 * 1024 * 1024) {
                throw new TelegramError('Telegram не предоставил файл для переноса.', 400);
            }
            $bytes = file_get_contents($temporary);
            if ($bytes === false) {
                throw new RuntimeException('Не удалось прочитать временный файл для переноса.');
            }
            $uploadName = ($fileName !== null && $fileName !== '' && $fileName !== '.' && $fileName !== '..')
                ? $fileName
                : basename($path);
            $mime = mime_content_type($temporary) ?: 'application/octet-stream';

            return [$bytes, $uploadName, $mime];
        } finally {
            fclose($stream);
        }
    }
}
