<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\communication\telegram;

/**
 * HTTP calls of the Telegram Bot API (https://core.telegram.org/bots/api).
 * The protocol puts the token into the address (`/bot<token>/<method>`,
 * files `/file/bot<token>/<path>`), so an address is never written to a log,
 * an exception or a message; transport errors are cleared of the token.
 *
 * The transport is replaceable for tests: a callable
 * fn(string $method, string $url, array $headers, $body, array $options): array{status: int, body: string, headers: array}
 * where $body is a JSON string, a multipart array (CURLFile values) or null,
 * and $options may hold `sink` — a path the response body is written to.
 */
class TelegramApi
{
    public const DEFAULT_URL = 'https://api.telegram.org';

    private string $token;
    private string $baseUrl;
    private ?string $proxy;
    /** @var callable|null */
    private $transport;

    public function __construct(string $token, ?string $baseUrl = null, ?string $proxy = null, ?callable $transport = null)
    {
        $this->token = $token;
        $this->baseUrl = rtrim($baseUrl !== null && trim($baseUrl) !== '' ? trim($baseUrl) : self::DEFAULT_URL, '/');
        $this->proxy = $proxy !== null && trim($proxy) !== '' ? trim($proxy) : null;
        $this->transport = $transport;
    }

    /**
     * A method of the API with JSON parameters, or multipart ones when a
     * value is a CURLFile (sending a file). Gives `result` of the answer.
     *
     * @throws TelegramApiException the API answered ok=false
     * @throws \RuntimeException the network failed (the outcome is unknown)
     */
    public function call(string $method, array $params = [], int $timeout = 30)
    {
        $params = array_filter($params, static fn($v) => $v !== null);
        $multipart = false;
        foreach ($params as $value) {
            $multipart = $multipart || $value instanceof \CURLFile;
        }
        $headers = ['Accept: application/json'];
        if ($multipart) {
            // Nested values of a multipart request are JSON strings (reply_parameters, reply_markup).
            $body = array_map(static fn($v) => is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $v, $params);
        } else {
            $headers[] = 'Content-Type: application/json; charset=utf-8';
            $body = json_encode((object)$params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $response = $this->send('POST', $this->baseUrl.'/bot'.$this->token.'/'.$method, $headers, $body, ['timeout' => $timeout]);
        $data = json_decode((string)$response['body'], true);
        if (!is_array($data) || !array_key_exists('ok', $data)) {
            if ($response['status'] >= 400) {
                throw new TelegramApiException((int)$response['status'], 'Telegram ответил HTTP '.$response['status'].'.');
            }
            throw new \RuntimeException('Telegram дал непонятный ответ на '.$method.'.');
        }
        if (!$data['ok']) {
            $parameters = is_array($data['parameters'] ?? null) ? $data['parameters'] : [];
            throw new TelegramApiException((int)($data['error_code'] ?? $response['status']), $this->clean((string)($data['description'] ?? '')),
                isset($parameters['retry_after']) ? (int)$parameters['retry_after'] : null,
                isset($parameters['migrate_to_chat_id']) ? (string)$parameters['migrate_to_chat_id'] : null);
        }

        return $data['result'] ?? null;
    }

    /**
     * Downloads a file by the `file_path` getFile gave into $path.
     *
     * @return array{type: string|null}
     */
    public function download(string $filePath, string $path, int $maxBytes): array
    {
        $url = $this->baseUrl.'/file/bot'.$this->token.'/'.implode('/', array_map('rawurlencode', explode('/', $filePath)));
        $response = $this->send('GET', $url, [], null, ['timeout' => 300, 'sink' => $path, 'maxBytes' => $maxBytes]);
        if ($response['status'] >= 400) {
            throw new TelegramApiException((int)$response['status'], 'Файл недоступен в Telegram: HTTP '.$response['status'].'.');
        }
        $headers = array_change_key_case($response['headers'] ?? [], CASE_LOWER);
        $type = isset($headers['content-type']) ? trim(explode(';', (string)$headers['content-type'])[0]) : null;

        // The file server answers application/octet-stream for everything: no type is better than that one.
        return ['type' => $type && $type !== 'application/octet-stream' ? $type : null];
    }

    /** A text from the network or the API without the token and the proxy password. */
    private function clean(string $text): string
    {
        $secrets = array_filter([$this->token, $this->proxy ? (string)parse_url($this->proxy, PHP_URL_PASS) : '', $this->proxy ? rawurldecode((string)parse_url($this->proxy, PHP_URL_PASS)) : '']);

        return $secrets ? str_replace($secrets, '***', $text) : $text;
    }

    private function send(string $method, string $url, array $headers, $body, array $options): array
    {
        if ($this->transport) {
            return ($this->transport)($method, $url, $headers, $body, $options);
        }

        $curl = curl_init($url);
        $responseHeaders = [];
        $sink = null;
        $curlOptions = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => (int)($options['timeout'] ?? 30),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => static function ($ch, $line) use (&$responseHeaders) {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[trim($parts[0])] = trim($parts[1]);
                }
                return strlen($line);
            },
        ];
        if ($body !== null) {
            $curlOptions[CURLOPT_POSTFIELDS] = $body;
        }
        if ($this->proxy) {
            $curlOptions[CURLOPT_PROXY] = $this->proxy;
        }
        if (isset($options['sink'])) {
            $sink = fopen((string)$options['sink'], 'wb');
            $curlOptions[CURLOPT_FILE] = $sink;
            if (!empty($options['maxBytes'])) {
                $max = (int)$options['maxBytes'];
                $curlOptions[CURLOPT_NOPROGRESS] = false;
                $curlOptions[CURLOPT_PROGRESSFUNCTION] = static fn($ch, $total, $done) => ($total > $max || $done > $max) ? 1 : 0;
            }
        } else {
            $curlOptions[CURLOPT_RETURNTRANSFER] = true;
        }
        curl_setopt_array($curl, $curlOptions);
        $result = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($curl);
        $error = curl_error($curl);
        curl_close($curl);
        if ($sink) {
            fclose($sink);
        }
        if ($errno === CURLE_ABORTED_BY_CALLBACK) {
            throw new TelegramApiException(413, 'Файл больше допустимого размера.');
        }
        if ($result === false || $errno) {
            if ($this->proxy && in_array($errno, [CURLE_COULDNT_RESOLVE_PROXY, CURLE_COULDNT_CONNECT, 97 /* CURLE_PROXY */], true)) {
                throw new \RuntimeException('Прокси не отвечает: проверьте адрес, порт, логин и пароль в настройке бота.');
            }
            throw new \RuntimeException('Нет ответа Telegram'.($this->proxy ? ' через прокси' : '').': '.$this->clean($error));
        }

        return ['status' => $status, 'body' => $sink ? '' : (string)$result, 'headers' => $responseHeaders];
    }
}
