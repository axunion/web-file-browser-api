<?php

declare(strict_types=1);

/**
 * Helper functions for API testing
 *
 * @phpstan-type ApiResponse array{code: int, headers: array<string, string|list<string>>, body: string, json: mixed}
 */
final class ApiTestHelpers
{
    /**
     * Base URL for API tests. Can be overridden with setBaseUrl() or the
     * environment variable API_TEST_BASE_URL.
     */
    private static string $baseUrl;
    /**
     * Keep track of temp files created during tests so we can remove them
     * at the end of the test run.
     *
     * @var string[]
     */
    private static array $tempFiles = [];

    private static bool $shutdownRegistered = false;

    /** Default timeout (seconds) for HTTP requests. */
    private static int $defaultTimeout = 5;

    // Initialize configurable defaults
    private static function ensureInitialized(): void
    {
        if (isset(self::$baseUrl)) {
            return;
        }

        $env = getenv('API_TEST_BASE_URL');
        self::$baseUrl = $env !== false ? $env : 'http://127.0.0.1:8000';
    }

    /**
     * Send a JSON POST signed with the test Worker secret, as the Cloudflare
     * Worker would. An empty payload is sent as {}.
     *
     * @param array<string, mixed> $payload
     * @return ApiResponse
     */
    public static function signedPost(string $endpoint, array $payload = [], ?int $timestamp = null, ?string $secret = null): array
    {
        $body = json_encode($payload === [] ? new stdClass() : $payload, JSON_THROW_ON_ERROR);

        return self::request('POST', $endpoint, $body, self::signatureHeaders($endpoint, $body, $timestamp, $secret));
    }

    /**
     * Headers a Worker sends with a signed request (docs/architecture.md,
     * "Request signing"); tests tamper with them to check rejection.
     *
     * @return array<string, string>
     */
    public static function signatureHeaders(string $endpoint, string $body, ?int $timestamp = null, ?string $secret = null): array
    {
        $ts = (string) ($timestamp ?? time());
        $path = '/' . trim((string) parse_url($endpoint, PHP_URL_PATH), '/');
        $canonical = "POST\n{$path}\n{$ts}\n" . hash('sha256', $body);

        return [
            'Content-Type' => 'application/json',
            'X-Timestamp' => $ts,
            'X-Signature' => hash_hmac('sha256', $canonical, $secret ?? self::configValue('worker_secret')),
        ];
    }

    /**
     * Send a request with an exact body and headers.
     *
     * @param non-empty-string $method
     * @param array<string, string> $headers
     * @return ApiResponse
     */
    public static function request(string $method, string $endpoint, string $body = '', array $headers = []): array
    {
        self::ensureInitialized();

        $ch = curl_init(self::$baseUrl . $endpoint);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        if ($body !== '') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, array_map(
            fn(string $name, string $value): string => "{$name}: {$value}",
            array_keys($headers),
            $headers
        ));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HEADER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, self::$defaultTimeout);

        $response = curl_exec($ch);

        if (!is_string($response)) {
            throw new RuntimeException("cURL {$method} error: " . curl_error($ch));
        }

        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $responseBody = substr($response, $headerSize);

        return [
            'code' => curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'headers' => self::parseHeaders(substr($response, 0, $headerSize)),
            'body' => $responseBody,
            'json' => self::safeJsonDecode($responseBody),
        ];
    }

    /**
     * Build a signed URL (path and query) for /file or /upload, as the Worker
     * would, signed with the test URL secret unless another is given.
     *
     * @param array<string, string> $fields Signed query fields in canonical order
     */
    public static function signedUrl(string $method, string $name, array $fields, ?string $secret = null): string
    {
        $canonical = implode("\n", [$method, '/' . $name, ...array_values($fields)]);
        $sig = hash_hmac('sha256', $canonical, $secret ?? self::configValue('url_secret'));

        return '/' . $name . '?' . http_build_query($fields + ['sig' => $sig], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * POST one file as multipart/form-data, as a browser FormData upload would.
     *
     * @return ApiResponse
     */
    public static function postFile(string $url, string $filePath, string $uploadName, string $field = 'file'): array
    {
        self::ensureInitialized();

        $ch = curl_init(self::$baseUrl . $url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, [$field => new CURLFile($filePath, '', $uploadName)]);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HEADER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, self::$defaultTimeout);

        $response = curl_exec($ch);

        if (!is_string($response)) {
            throw new RuntimeException('cURL upload error: ' . curl_error($ch));
        }

        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $responseBody = substr($response, $headerSize);

        return [
            'code' => curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'headers' => self::parseHeaders(substr($response, 0, $headerSize)),
            'body' => $responseBody,
            'json' => self::safeJsonDecode($responseBody),
        ];
    }

    private static function configValue(string $key): string
    {
        $config = require __DIR__ . '/config.php';

        return $config[$key];
    }

    /**
     * Parse HTTP headers into associative array
     *
     * @return array<string, string|list<string>>
     */
    private static function parseHeaders(string $headerString): array
    {
        $headers = [];
        $lines = preg_split('/\r?\n/', $headerString) ?: [];

        foreach ($lines as $line) {
            if ($line === '' || strpos($line, ':') === false) {
                continue;
            }

            [$key, $value] = explode(':', $line, 2);
            $key = trim($key);
            $value = trim($value);

            // Support duplicate header names by collecting values in an array
            if (isset($headers[$key])) {
                if (is_array($headers[$key])) {
                    $headers[$key][] = $value;
                } else {
                    $headers[$key] = [$headers[$key], $value];
                }
            } else {
                $headers[$key] = $value;
            }
        }

        return $headers;
    }

    /**
     * Assert that response is successful
     *
     * @param ApiResponse $response
     */
    public static function assertSuccess(array $response, string $message = ''): void
    {
        $prefix = $message ? "$message: " : '';

        if ($response['code'] !== 200) {
            echo "FAIL: {$prefix}Expected HTTP 200, got {$response['code']}\n";
            exit(1);
        }

        // Be defensive: json may be null if response body wasn't valid JSON
        if (!is_array($response['json']) || !array_key_exists('status', $response['json'])) {
            echo "FAIL: {$prefix}Response JSON missing or invalid; cannot assert 'status'\n";
            exit(1);
        }

        if ($response['json']['status'] !== 'success') {
            echo "FAIL: {$prefix}Expected status 'success', got '{$response['json']['status']}'\n";
            exit(1);
        }
    }

    /**
     * Assert that response is an error
     *
     * @param ApiResponse $response
     */
    public static function assertError(array $response, int $expectedCode = 400, string $message = ''): void
    {
        $prefix = $message ? "$message: " : '';

        if ($response['code'] !== $expectedCode) {
            echo "FAIL: {$prefix}Expected HTTP {$expectedCode}, got {$response['code']}\n";
            exit(1);
        }

        if (!is_array($response['json']) || !array_key_exists('status', $response['json'])) {
            echo "FAIL: {$prefix}Response JSON missing or invalid; cannot assert 'status'\n";
            exit(1);
        }

        if ($response['json']['status'] !== 'error') {
            echo "FAIL: {$prefix}Expected status 'error', got '{$response['json']['status']}'\n";
            exit(1);
        }
    }

    /**
     * Assert that value equals expected
     */
    public static function assertEquals(mixed $expected, mixed $actual, string $message = ''): void
    {
        $prefix = $message ? "$message: " : '';
        if ($expected !== $actual) {
            echo "FAIL: {$prefix}Expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n";
            exit(1);
        }
        echo "PASS: $message\n";
    }

    /**
     * Assert that array contains key
     *
     * @param array<mixed> $array
     */
    public static function assertArrayHasKey(string $key, array $array, string $message = ''): void
    {
        $prefix = $message ? "$message: " : '';
        if (!array_key_exists($key, $array)) {
            echo "FAIL: {$prefix}Expected array to have key '$key'\n";
            exit(1);
        }
        echo "PASS: $message\n";
    }

    /**
     * Assert that a boolean condition is true.
     * Silent on success (no PASS echo) — use as a drop-in for raw assert().
     */
    public static function assertTrue(bool $condition, string $message = ''): void
    {
        if (!$condition) {
            echo "FAIL: $message\n";
            exit(1);
        }
    }

    /**
     * Create a temporary test file
     */
    public static function createTempFile(string $content, string $extension = 'txt'): string
    {
        // Use uniqid to avoid leaving the extra file that tempnam() creates
        $tmpFile = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR
            . 'api_test_' . uniqid('', true) . '.' . $extension;

        file_put_contents($tmpFile, $content);
        self::registerTempFile($tmpFile);

        return $tmpFile;
    }

    private static function ensureShutdownRegistered(): void
    {
        if (!self::$shutdownRegistered) {
            register_shutdown_function([self::class, 'cleanupAll']);
            self::$shutdownRegistered = true;
        }
    }

    /**
     * Register a temp file so it can be removed later.
     */
    private static function registerTempFile(string $path): void
    {
        if (!in_array($path, self::$tempFiles, true)) {
            self::$tempFiles[] = $path;
            self::ensureShutdownRegistered();
        }
    }

    /**
     * Remove all registered temp files. Safe to call multiple times.
     */
    public static function cleanupAll(): void
    {
        // Clean temp files
        foreach (self::$tempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        self::$tempFiles = [];
    }

    /**
     * Remove all registered temp files. Safe to call multiple times.
     * @deprecated Use cleanupAll() instead
     */
    public static function cleanupTempFiles(): void
    {
        self::cleanupAll();
    }

    /**
     * Clean up test files in data directory
     */
    public static function cleanupTestFiles(string $dataDir, string $pattern): void
    {
        // Basic safety checks to avoid accidental deletion
        if (empty($dataDir) || !is_dir($dataDir)) {
            throw new InvalidArgumentException("dataDir must be an existing directory");
        }

        // Prevent patterns that try to escape the dataDir
        if (strpos($pattern, '..') !== false) {
            throw new InvalidArgumentException('Pattern contains invalid traversal');
        }

        $glob = $dataDir . DIRECTORY_SEPARATOR . $pattern;
        $files = glob($glob);
        if ($files === false) {
            return;
        }

        foreach ($files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    /**
     * Set the base URL for API requests (useful for tests that run on different ports)
     */
    public static function setBaseUrl(string $url): void
    {
        self::$baseUrl = rtrim($url, '/');
    }

    /**
     * Set default timeout (seconds) for HTTP requests.
     */
    public static function setTimeout(int $seconds): void
    {
        if ($seconds <= 0) {
            throw new InvalidArgumentException('Timeout must be positive');
        }

        self::$defaultTimeout = $seconds;
    }

    /**
     * Decode JSON safely and return null on failure.
     * Also preserves the behavior of returning associative arrays.
     *
     * @return mixed|null
     */
    private static function safeJsonDecode(string $body)
    {
        $decoded = json_decode($body, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return null;
        }
        return $decoded;
    }

    /**
     * Return list of registered temp files (useful for debugging)
     *
     * @return string[]
     */
    public static function listTempFiles(): array
    {
        return self::$tempFiles;
    }
}
