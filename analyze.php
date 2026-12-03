<?php
declare(strict_types=1);

// ============================================================================
// Quotex Chart Pattern & Next-Candle Analyzer - Backend Gemini Vision Proxy
// ============================================================================
// Replace the placeholder below with your Google Gemini API key before
// uploading to https://www.irfanfarooq.com/tools/quotex-bot/analyze.php
// ============================================================================
$GEMINI_API_KEY = "YOUR_GEMINI_API_KEY";

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

/**
 * Emit a JSON error response and terminate execution.
 */
function sendJsonError(int $statusCode, string $message, array $extra = []): never
{
    http_response_code($statusCode);
    echo json_encode(
        array_merge(['error' => $message], $extra),
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );
    exit;
}

/**
 * Verify that the request originates from an authorized host to prevent
 * external hotlinking from draining API quota.
 */
function verifyRequestOrigin(): void
{
    $allowedProductionHosts = ['www.irfanfarooq.com', 'irfanfarooq.com'];
    $allowedLocalHosts = ['localhost', '127.0.0.1', '::1'];

    $origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
    $referer = trim((string)($_SERVER['HTTP_REFERER'] ?? ''));

    $checkUrl = $origin !== '' ? $origin : $referer;
    if ($checkUrl === '') {
        sendJsonError(403, 'Forbidden: Missing Origin or Referer header.');
    }

    $parsed = parse_url($checkUrl);
    if (!is_array($parsed) || empty($parsed['host'])) {
        sendJsonError(403, 'Forbidden: Malformed Origin or Referer header.');
    }

    $host = strtolower((string)$parsed['host']);
    $scheme = strtolower((string)($parsed['scheme'] ?? ''));

    $isProdHost = in_array($host, $allowedProductionHosts, true) && $scheme === 'https';
    $isLocalHost = in_array($host, $allowedLocalHosts, true) && in_array($scheme, ['http', 'https'], true);

    if (!$isProdHost && !$isLocalHost) {
        sendJsonError(403, 'Forbidden: Unauthorized origin.');
    }

    if ($origin !== '') {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
        header('Access-Control-Allow-Methods: POST, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type');
    }
}

verifyRequestOrigin();

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($method !== 'POST') {
    sendJsonError(405, 'Method Not Allowed. Use POST with a JSON body.');
}

if ($GEMINI_API_KEY === '' || $GEMINI_API_KEY === 'YOUR_GEMINI_API_KEY') {
    sendJsonError(
        500,
        'Server configuration error: Set $GEMINI_API_KEY at the top of analyze.php.'
    );
}

if (!function_exists('curl_init')) {
    sendJsonError(500, 'Server configuration error: PHP cURL extension is not enabled.');
}

$rawBody = file_get_contents('php://input');
if ($rawBody === false || trim($rawBody) === '') {
    sendJsonError(400, 'Bad Request: Empty request body.');
}

if (strlen($rawBody) > 10 * 1024 * 1024) {
    sendJsonError(413, 'Payload Too Large: Snapshot exceeds 10 MB limit.');
}

$payload = json_decode($rawBody, true);
if (!is_array($payload) || json_last_error() !== JSON_ERROR_NONE) {
    sendJsonError(400, 'Bad Request: Invalid JSON payload.');
}

$rawImage = trim((string)($payload['image_base64'] ?? ''));
$timeframe = trim((string)($payload['timeframe'] ?? '1m'));

$allowedTimeframes = ['5s', '15s', '30s', '1m', '5m'];
if (!in_array($timeframe, $allowedTimeframes, true)) {
    sendJsonError(400, 'Bad Request: Unsupported timeframe value.');
}

if ($rawImage === '') {
    sendJsonError(400, 'Bad Request: Missing image_base64 field.');
}

// Strip optional data URI prefix if present
$mimeType = 'image/jpeg';
if (preg_match('/^data:(image\/(?:jpeg|jpg|png|webp));base64,(.+)$/is', $rawImage, $matches)) {
    $mimeType = strtolower($matches[1]) === 'image/jpg' ? 'image/jpeg' : strtolower($matches[1]);
    $rawImage = $matches[2];
}

// Normalize whitespace and validate strict base64 encoding
$cleanBase64 = preg_replace('/\s+/', '', $rawImage);
if ($cleanBase64 === null || $cleanBase64 === '') {
    sendJsonError(400, 'Bad Request: Empty image_base64 data.');
}

$decodedImage = base64_decode($cleanBase64, true);
if ($decodedImage === false || strlen($decodedImage) < 100) {
    sendJsonError(400, 'Bad Request: Invalid base64 image encoding.');
}

@set_time_limit(60);

$systemPrompt = <<<'PROMPT'
You are an institutional quantitative technical analyst specializing in short-expiry binary and candlestick price action.
Analyze the visible candlestick chart in the provided screenshot with high precision:
1. Focus primarily on the last 5 to 10 candles on the right edge of the chart.
2. Inspect candle body size relative to prior candles, upper/lower rejection wicks, exhaustion gaps, and consecutive momentum sequences.
3. Identify immediate horizontal support/resistance zones, round-number levels, trendlines, or visible moving average / oscillator confluences if shown on screen.
4. Evaluate the most probable directional bias for the NEXT single candle at the specified timeframe.

Decision rules:
- Output "CALL" when bullish momentum, lower-wick buying rejection at support, or a bullish reversal/continuation structure clearly favors an upward next candle.
- Output "PUT" when bearish momentum, upper-wick selling rejection at resistance, or a bearish reversal/continuation structure clearly favors a downward next candle.
- Output "WAIT" if the chart is choppy, inside tight doji consolidation, ambiguous, or if no candlestick chart is clearly visible.
- Keep "reasoning" strictly to 2 concise, actionable sentences referencing observable candle structure and price levels.
PROMPT;

$userPrompt = sprintf(
    'Analyze this %s timeframe candlestick chart snapshot and predict the most probable direction for the next closing candle. Return strict JSON matching the schema.',
    $timeframe
);

/**
 * Execute a single Gemini generateContent cURL request for a given model.
 *
 * @return array{httpCode: int, curlErrNo: int, curlError: string, data: array|null}
 */
function invokeGeminiModel(
    string $model,
    string $apiKey,
    string $systemPrompt,
    string $userPrompt,
    string $mimeType,
    string $cleanBase64,
    bool $useThinkingConfig
): array {
    $generationConfig = [
        'responseMimeType' => 'application/json',
        'responseSchema' => [
            'type' => 'OBJECT',
            'properties' => [
                'signal' => [
                    'type' => 'STRING',
                    'enum' => ['CALL', 'PUT', 'WAIT'],
                    'description' => 'Predicted direction for the next candle: CALL (up), PUT (down), or WAIT (indecisive/choppy).',
                ],
                'confidence' => [
                    'type' => 'INTEGER',
                    'description' => 'Confidence percentage from 0 to 100.',
                ],
                'pattern' => [
                    'type' => 'STRING',
                    'description' => 'Primary detected candlestick pattern or price action structure.',
                ],
                'trend' => [
                    'type' => 'STRING',
                    'description' => 'Micro-trend and momentum state (e.g., Uptrend, Downtrend, Ranging/Consolidation).',
                ],
                'key_level' => [
                    'type' => 'STRING',
                    'description' => 'Nearest support/resistance level and wick rejection observation.',
                ],
                'reasoning' => [
                    'type' => 'STRING',
                    'description' => 'Concise 2-sentence technical reasoning based on the last 5-10 candles.',
                ],
            ],
            'required' => ['signal', 'confidence', 'pattern', 'trend', 'key_level', 'reasoning'],
            'propertyOrdering' => ['signal', 'confidence', 'pattern', 'trend', 'key_level', 'reasoning'],
        ],
    ];

    if ($useThinkingConfig) {
        $generationConfig['thinkingConfig'] = [
            'thinkingLevel' => 'low',
        ];
    }

    $requestBody = [
        'systemInstruction' => [
            'parts' => [
                ['text' => $systemPrompt],
            ],
        ],
        'contents' => [
            [
                'role' => 'user',
                'parts' => [
                    [
                        'inlineData' => [
                            'mimeType' => $mimeType,
                            'data' => $cleanBase64,
                        ],
                    ],
                    [
                        'text' => $userPrompt,
                    ],
                ],
            ],
        ],
        'generationConfig' => $generationConfig,
    ];

    $encodedRequest = json_encode($requestBody, JSON_UNESCAPED_SLASHES);
    if ($encodedRequest === false) {
        sendJsonError(500, 'Failed to encode Gemini API request payload.');
    }

    $endpoint = sprintf(
        'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent?key=%s',
        rawurlencode($model),
        urlencode($apiKey)
    );

    $ch = curl_init($endpoint);
    if ($ch === false) {
        sendJsonError(500, 'Failed to initialize cURL session.');
    }

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Accept: application/json',
        ],
        CURLOPT_POSTFIELDS => $encodedRequest,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);

    $responseBody = curl_exec($ch);
    $curlErrNo = curl_errno($ch);
    $curlError = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $decoded = is_string($responseBody) ? json_decode($responseBody, true) : null;

    return [
        'httpCode' => $httpCode,
        'curlErrNo' => $curlErrNo,
        'curlError' => $curlError,
        'data' => is_array($decoded) ? $decoded : null,
    ];
}

// Primary model with up to 2 automatic retries on HTTP 503 (1s, then 2s + jitter)
$primaryModel = 'gemini-3.8-flash';
$retryDelaysMs = [1000, 2000];
$modelUsed = $primaryModel;
$lastResult = null;

for ($attempt = 0; $attempt <= count($retryDelaysMs); $attempt++) {
    $lastResult = invokeGeminiModel(
        $primaryModel,
        $GEMINI_API_KEY,
        $systemPrompt,
        $userPrompt,
        $mimeType,
        $cleanBase64,
        true
    );

    if ($lastResult['curlErrNo'] === 0 && $lastResult['httpCode'] !== 503) {
        break;
    }

    // Retry only on HTTP 503 when retry attempts remain
    if ($lastResult['httpCode'] === 503 && $attempt < count($retryDelaysMs)) {
        $jitterMs = random_int(50, 300);
        usleep(($retryDelaysMs[$attempt] + $jitterMs) * 1000);
        continue;
    }

    break;
}

// Fallback chain if primary model remains congested with HTTP 503
if ($lastResult !== null && $lastResult['httpCode'] === 503) {
    $fallbackModels = [
        ['model' => 'gemini-3.5-flash-lite', 'thinking' => true],
        ['model' => 'gemini-2.5-flash-lite', 'thinking' => false],
    ];

    foreach ($fallbackModels as $fallback) {
        $fallbackResult = invokeGeminiModel(
            $fallback['model'],
            $GEMINI_API_KEY,
            $systemPrompt,
            $userPrompt,
            $mimeType,
            $cleanBase64,
            $fallback['thinking']
        );

        $lastResult = $fallbackResult;
        $modelUsed = $fallback['model'];

        if ($fallbackResult['curlErrNo'] === 0 && $fallbackResult['httpCode'] >= 200 && $fallbackResult['httpCode'] < 300) {
            break;
        }

        // Continue to next fallback only on 503 or 404/400 model-compatibility issues
        if (!in_array($fallbackResult['httpCode'], [503, 404, 400], true)) {
            break;
        }
    }
}

if ($lastResult === null || $lastResult['curlErrNo'] !== 0) {
    $curlMsg = $lastResult['curlError'] ?? 'Unknown cURL error';
    sendJsonError(
        502,
        'Upstream connection error while contacting Gemini API: ' . ($curlMsg !== '' ? $curlMsg : 'Unknown cURL error')
    );
}

$httpCode = $lastResult['httpCode'];
$geminiData = $lastResult['data'];

if (!is_array($geminiData)) {
    sendJsonError(502, 'Invalid JSON response received from Gemini API.', ['upstream_status' => $httpCode]);
}

if ($httpCode === 503) {
    $upstreamMessage = (string)($geminiData['error']['message'] ?? '');
    sendJsonError(
        503,
        'Temporary Google server load (HTTP 503): Gemini models are experiencing high demand. Please retry in a few seconds.',
        $upstreamMessage !== '' ? ['details' => $upstreamMessage] : []
    );
}

if ($httpCode === 429) {
    $upstreamMessage = (string)($geminiData['error']['message'] ?? '');
    sendJsonError(
        429,
        'Gemini API rate limit exceeded (HTTP 429). Wait for the cooldown before capturing again.',
        $upstreamMessage !== '' ? ['details' => $upstreamMessage] : []
    );
}

if ($httpCode < 200 || $httpCode >= 300) {
    $upstreamMessage = (string)($geminiData['error']['message'] ?? 'Gemini API returned an error.');
    $mappedStatus = ($httpCode >= 400 && $httpCode < 500) ? $httpCode : 502;
    sendJsonError($mappedStatus, $upstreamMessage, ['upstream_status' => $httpCode]);
}

$candidateText = $geminiData['candidates'][0]['content']['parts'][0]['text'] ?? null;
if (!is_string($candidateText) || trim($candidateText) === '') {
    $finishReason = (string)($geminiData['candidates'][0]['finishReason'] ?? 'UNKNOWN');
    sendJsonError(
        502,
        'Gemini API returned an empty analysis candidate.',
        ['finish_reason' => $finishReason]
    );
}

// Strip accidental markdown fences if present
$cleanJsonText = trim($candidateText);
$cleanJsonText = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $cleanJsonText) ?? $cleanJsonText;

$analysis = json_decode($cleanJsonText, true);
if (!is_array($analysis) || json_last_error() !== JSON_ERROR_NONE) {
    sendJsonError(502, 'Gemini API returned malformed JSON output.');
}

$signal = strtoupper(trim((string)($analysis['signal'] ?? 'WAIT')));
if (!in_array($signal, ['CALL', 'PUT', 'WAIT'], true)) {
    $signal = 'WAIT';
}

$confidence = (int)round((float)($analysis['confidence'] ?? 50));
$confidence = max(0, min(100, $confidence));

$pattern = trim((string)($analysis['pattern'] ?? 'Unclassified Price Action'));
$trend = trim((string)($analysis['trend'] ?? 'Neutral / Ranging'));
$keyLevel = trim((string)($analysis['key_level'] ?? 'No clear level identified'));
$reasoning = trim((string)($analysis['reasoning'] ?? 'Insufficient visual clarity for directional conviction.'));

http_response_code(200);
echo json_encode([
    'signal' => $signal,
    'confidence' => $confidence,
    'pattern' => $pattern !== '' ? $pattern : 'Unclassified Price Action',
    'trend' => $trend !== '' ? $trend : 'Neutral / Ranging',
    'key_level' => $keyLevel !== '' ? $keyLevel : 'No clear level identified',
    'reasoning' => $reasoning !== '' ? $reasoning : 'Insufficient visual clarity for directional conviction.',
    'model_used' => $modelUsed,
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
