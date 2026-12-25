<?php

declare(strict_types=1);

namespace G\Akismet;

use CurlHandle;
use SensitiveParameter;

/**
 * Akismet spam detection service implementation.
 *
 * This class provides a PHP implementation for the Akismet REST API v1.1.
 * It handles communication with Akismet servers for spam detection.
 *
 * @see https://akismet.com/developers/
 */
class Akismet implements AkismetInterface
{
    /**
     * Akismet API base URL.
     */
    private const API_BASE_URL = 'https://rest.akismet.com/1.1/';

    /**
     * Answers of the API to a key verification.
     */
    private const RESPONSE_VALID = 'valid';
    private const RESPONSE_INVALID = 'invalid';

    /**
     * Answers of the API to a comment check.
     */
    private const RESPONSE_SPAM = 'true';
    private const RESPONSE_HAM = 'false';
    /**
     * Expected API response when a submission (spam or ham) is accepted.
     */
    private const RESPONSE_THANKS = 'Thanks for making the web a better place.';

    /**
     * Longest answer read, headers included, and longest extract of it in a message.
     */
    private const MAX_RESPONSE_LENGTH = 65536;
    private const MAX_EXTRACT_LENGTH = 200;
    private const TIMEOUT = 30;
    private const CONNECT_TIMEOUT = 10;

    /**
     * Expected HTTP status code for a successful API response.
     */
    private const HTTP_OK = 200;

    /**
     * API key for Akismet service.
     *
     * @var string
     */
    private string $api_key;

    /**
     * Blog URL for API requests.
     *
     * @var string
     */
    private string $blog_url;

    /**
     * User agent string for API requests.
     *
     * @var non-empty-string
     */
    private string $user_agent;

    /**
     * Create a new Akismet instance.
     *
     * @param string $apiKey Your Akismet API key
     * @param string $blogUrl The front page URL of your site (must include http://)
     * @param non-empty-string $userAgent User agent string for your application
     */
    public function __construct(
        #[SensitiveParameter] string $apiKey,
        string $blogUrl,
        string $userAgent = 'PHP Akismet Client'
    ) {
        $this->api_key = $apiKey;
        $this->blog_url = $blogUrl;
        $this->user_agent = $userAgent;
    }

    /**
     * Keeps the API key out of var_dump() and print_r().
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['blog_url' => $this->blog_url, 'user_agent' => $this->user_agent];
    }

    /**
     * {@inheritdoc}
     */
    public function verifyKey(): bool
    {
        $data = [
            'api_key' => $this->api_key,
            'blog' => $this->blog_url,
        ];

        $response = $this->makeRequest('verify-key', $data, [self::RESPONSE_VALID, self::RESPONSE_INVALID]);

        return trim($response['body']) === self::RESPONSE_VALID;
    }

    /**
     * {@inheritdoc}
     *
     * @param array<string, mixed> $commentData
     */
    public function checkComment(array $commentData): AkismetResult
    {
        // Add required API parameters
        $data = array_merge($commentData, [
            'api_key' => $this->api_key,
            'blog' => $this->blog_url,
        ]);

        $response = $this->makeRequest('comment-check', $data, [self::RESPONSE_SPAM, self::RESPONSE_HAM]);

        $isSpam = trim($response['body']) === self::RESPONSE_SPAM;

        return new AkismetResult($isSpam, $response['body'], $response['headers']);
    }

    /**
     * {@inheritdoc}
     *
     * @param array<string, mixed> $commentData
     */
    public function submitSpam(array $commentData): bool
    {
        // Add required API parameters
        $data = array_merge($commentData, [
            'api_key' => $this->api_key,
            'blog' => $this->blog_url,
        ]);

        $response = $this->makeRequest('submit-spam', $data, [self::RESPONSE_THANKS]);

        return trim($response['body']) === self::RESPONSE_THANKS;
    }

    /**
     * {@inheritdoc}
     *
     * @param array<string, mixed> $commentData
     */
    public function submitHam(array $commentData): bool
    {
        // Add required API parameters
        $data = array_merge($commentData, [
            'api_key' => $this->api_key,
            'blog' => $this->blog_url,
        ]);

        $response = $this->makeRequest('submit-ham', $data, [self::RESPONSE_THANKS]);

        return trim($response['body']) === self::RESPONSE_THANKS;
    }

    /**
     * Call an Akismet endpoint and check its answer.
     *
     * The API key travels in the request body (`api_key`), as documented by Akismet.
     *
     * @param string $endpoint API endpoint
     * @param array<string, mixed> $data POST data
     * @param list<string> $expected Answers this endpoint gives when it did its job
     * @return array{body: string, headers: array<string, string>} Response with 'body' and 'headers' keys
     * @throws AkismetException When the request fails, or for any other answer
     */
    protected function makeRequest(string $endpoint, #[SensitiveParameter] array $data, array $expected): array
    {
        $response = $this->send(self::API_BASE_URL . $endpoint, http_build_query($data, '', '&'));

        $httpCode = $response['status'];
        $body = $response['body'];
        $headers = $this->parseHeaders($response['headers']);

        // Subscription alert headers may accompany any response
        $alertCode = isset($headers['x-akismet-alert-code']) ? (int) $headers['x-akismet-alert-code'] : null;
        $alertMsg = $headers['x-akismet-alert-msg'] ?? null;
        $debugHelp = $headers['x-akismet-debug-help'] ?? null;

        if ($httpCode !== self::HTTP_OK) {
            throw new AkismetException(
                'API request failed with HTTP ' . $httpCode,
                $httpCode,
                null,
                $debugHelp,
                $httpCode,
                $alertCode,
                $alertMsg
            );
        }

        // Akismet reports its own errors with a 200 status: only the body tells.
        // "invalid" to a comment check must not pass for "not spam".
        if (!in_array(trim($body), $expected, true)) {
            throw new AkismetException(
                'Invalid API response: ' . substr($body, 0, self::MAX_EXTRACT_LENGTH),
                0,
                null,
                $debugHelp,
                $httpCode,
                $alertCode,
                $alertMsg
            );
        }

        return [
            'body' => $body,
            'headers' => $headers,
        ];
    }

    /**
     * Send the HTTP POST request (the only method touching the network).
     *
     * @param non-empty-string $url
     * @param string $postData URL-encoded body
     * @return array{status: int, headers: string, body: string} Status code, raw header block and body
     * @throws AkismetException When the request cannot be completed
     */
    protected function send(string $url, #[SensitiveParameter] string $postData): array
    {
        $ch = curl_init();

        if ($ch === false) {
            throw new AkismetException('Failed to initialize cURL');
        }

        $response = '';

        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $postData,
            CURLOPT_WRITEFUNCTION => static function (CurlHandle $ch, string $chunk) use (&$response): int {
                $response .= $chunk;

                // Fewer bytes than received: cURL gives up
                return strlen($response) > self::MAX_RESPONSE_LENGTH ? 0 : strlen($chunk);
            },
            CURLOPT_HEADER => true,
            CURLOPT_USERAGENT => $this->user_agent,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        if (curl_exec($ch) === false) {
            throw new AkismetException('cURL error: ' . curl_error($ch));
        }

        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);

        return [
            'status' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'headers' => substr($response, 0, $headerSize),
            'body' => substr($response, $headerSize),
        ];
    }

    /**
     * Parse HTTP headers from response string.
     *
     * @param string $headerString Raw header string
     * @return array<string, string> Parsed headers as key-value pairs
     */
    private function parseHeaders(string $headerString): array
    {
        $headers = [];
        $lines = explode("\r\n", $headerString);

        foreach ($lines as $line) {
            if (strpos($line, ':') !== false) {
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower(trim($name))] = trim($value);
            }
        }

        return $headers;
    }
}
