<?php
declare(strict_types=1);

set_time_limit(0);

// === 設定 ===
const API_URL            = 'http://127.0.0.1:9931/v1/chat/completions';
const SYSTEM_PROMPT_FILE = __DIR__ . '/system_prompt_t2i.txt';
const SEED_DIR           = __DIR__ . '/seeds';
const OUTPUT_DIR         = __DIR__ . '/output';
const PROMPT_COUNT       = 10;
const MAX_TOKENS         = 2048;
const MAX_RETRIES        = 2;

/**
 * 外部テキストファイルを読み込み、除外ルールと重複除去を適用して配列で返す
 */
function loadFilteredList(
    string $filename,
    array $exactExcludes = [],
    array $partialExcludes = [],
    ?string $stopMarker = null
): array {
    $path = SEED_DIR . DIRECTORY_SEPARATOR . $filename;
    if (!is_readable($path)) {
        throw new RuntimeException("シードファイルが読み込めません: {$path}");
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        throw new RuntimeException("シードファイルの読み込みに失敗しました: {$path}");
    }

    $exactMap = array_flip($exactExcludes);
    $uniqueItems = [];

    foreach ($lines as $line) {
        $item = trim($line);
        if ($item === '') {
            continue;
        }

        $lower = mb_strtolower($item, 'UTF-8');

        if ($stopMarker !== null && $lower === $stopMarker) {
            break;
        }

        if (isset($exactMap[$lower])) {
            continue;
        }

        $skip = false;
        foreach ($partialExcludes as $pattern) {
            if (str_contains($lower, $pattern)) {
                $skip = true;
                break;
            }
        }
        if ($skip) {
            continue;
        }

        if (!isset($uniqueItems[$lower])) {
            $uniqueItems[$lower] = $item;
        }
    }

    return array_values($uniqueItems);
}

/**
 * 全シードリストを読み込む
 */
function loadAllSeeds(): array
{
    return [
        'locations' => [
            'city' => loadFilteredList('city.txt', [
                'iwate', 'goa', 'granma', 'bahrain', 'zanzibar',
                'kiev', 'palerme', 'delhi',
            ]),
            'region' => loadFilteredList('region.txt', [
                'ottoman empire', 'east pakistan', 'european union',
                'east timor', 'orissa', 'stockholm', 'montevideo', 'mecca',
            ]),
            'country' => loadFilteredList('country.txt'),
        ],
        'subject' => loadFilteredList('subject.txt', [
            'abyssal plains', 'mid-ocean ridges', 'trenches', 'seamounts',
            'guyots', 'submarine volcanoes', 'hydrothermal vents',
            'continental shelves', 'aquifers', 'whale',
        ]),
        'lighting' => loadFilteredList('lighting.txt', [
            'subsurface scattering on translucent skin',
            'ambient occlusion in crevices',
            'studio softbox diffusion',
            'under-cabinet glow',
            'rgb color cycling',
            'fluorescent hum',
        ]),
        'media' => loadFilteredList(
            'media.txt',
            [],
            [
                'pixel art', 'vector', '3d render', 'cgi', 'painting', 'artwork',
                'watercolor', 'charcoal', 'pencil', 'ink wash', 'pastel drawing',
                'collage', 'assemblage', 'photomontage', 'graphic novel', 'comic',
                'manga', 'anime', 'surreal', 'fantasy', 'sci-fi', 'cyberpunk',
                'steampunk', 'retro futurism', 'abstract', 'stylized', 'woodcut',
                'linocut', 'etching', 'aquatint', 'drypoint', 'engraving', 'carving',
                'screen printing', 'block printing', 'stencil', 'foil', 'embossed',
                'debossed', 'holographic', 'iridescent', 'pearlescent', 'thermochromic',
                'photochromic', 'electrochromic', 'magazine cover', 'album',
                'poster print', 'handmade craft', 'artisanal', 'portrait session',
                'studio lighting', 'microscopic', 'cosmic', 'aquatic',
            ],
            'interdimensional beyond boundaries'
        ),
        'texture' => loadFilteredList('texture.txt', [
            'velvet nap', 'velvet fabric', 'woven linen', 'leather grain',
            'worn denim', 'silk sheen', 'frosted acrylic', 'matte ceramic',
            'sandpaper grit', 'polished obsidian', 'glossy varnish', 'matte finish',
        ]),
    ];
}

function pickRandom(array $items): string
{
    if (count($items) === 0) {
        return '';
    }
    return $items[random_int(0, count($items) - 1)];
}

function buildSeedDescription(array $seeds): string
{
    $locationTypes = array_keys($seeds['locations']);
    $chosenType = pickRandom($locationTypes);
    $location = pickRandom($seeds['locations'][$chosenType]);

    $subject  = pickRandom($seeds['subject']);
    $lighting = pickRandom($seeds['lighting']);
    $media    = pickRandom($seeds['media']);
    $texture  = pickRandom($seeds['texture']);

    return sprintf(
        'A photorealistic landscape or candid snapshot photograph in %s, featuring %s, %s, %s, with subtle details of %s.',
        $location,
        $subject,
        $lighting,
        $media,
        $texture
    );
}

function callLlamaServer(string $systemPrompt, string $seedDescription): array
{
    $payload = [
        'model' => 'Qwen-Image-2.1-PE-T2I-Q8_0',
        'messages' => [
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user',   'content' => $seedDescription],
        ],
        'temperature'          => 0.85,
        'top_p'                => 0.9,
        'max_tokens'           => MAX_TOKENS,
        'cache_prompt'         => true,
        'chat_template_kwargs' => [
            'enable_thinking' => false,
        ],
    ];

    $ch = curl_init(API_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_TIMEOUT        => 240,
        CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
        CURLOPT_NOPROXY        => '127.0.0.1',
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);

    if ($response === false || $httpCode !== 200) {
        throw new RuntimeException("API Error (HTTP {$httpCode}): {$curlErr} {$response}");
    }

    $data = json_decode($response, true);
    if (!is_array($data)) {
        throw new RuntimeException('API レスポンスの JSON デコードに失敗しました。');
    }

    $timings = is_array($data['timings'] ?? null) ? $data['timings'] : [];

    return [
        'content'              => (string)($data['choices'][0]['message']['content'] ?? ''),
        'finish_reason'        => (string)($data['choices'][0]['finish_reason'] ?? ''),
        'predicted_n'          => (int)($timings['predicted_n'] ?? 0),
        'predicted_per_second' => (float)($timings['predicted_per_second'] ?? 0.0),
    ];
}

function parseModelJson(string $content): ?array
{
    $cleaned = preg_replace('/<think>.*?<\/think>/s', '', $content);
    $cleaned = trim((string)$cleaned);

    $start = strpos($cleaned, '{');
    $end   = strrpos($cleaned, '}');
    if ($start === false || $end === false || $end <= $start) {
        return null;
    }

    $jsonStr = substr($cleaned, $start, $end - $start + 1);
    $parsed = json_decode($jsonStr, true);

    if (json_last_error() !== JSON_ERROR_NONE || !is_array($parsed)) {
        return null;
    }

    $prompt = preg_replace('/\s+/', ' ', trim((string)($parsed['rewritten_prompt'] ?? '')));
    if ($prompt === '') {
        return null;
    }

    return [
        'rewritten_prompt' => $prompt,
        'wh_ratio'         => trim((string)($parsed['wh_ratio'] ?? '3:2')),
    ];
}

function requestPromptWithRetry(string $systemPrompt, string $seedDescription): array
{
    $lastReason = '';

    for ($attempt = 0; $attempt <= MAX_RETRIES; $attempt++) {
        $raw = callLlamaServer($systemPrompt, $seedDescription);

        if ($raw['finish_reason'] === 'length') {
            $lastReason = 'トークン上限（max_tokens=' . MAX_TOKENS . '）で出力が途中切断されました。';
            continue;
        }

        $parsed = parseModelJson($raw['content']);
        if ($parsed !== null) {
            return [
                'success'              => true,
                'rewritten_prompt'     => $parsed['rewritten_prompt'],
                'wh_ratio'             => $parsed['wh_ratio'],
                'retries'              => $attempt,
                'predicted_n'          => $raw['predicted_n'],
                'predicted_per_second' => $raw['predicted_per_second'],
                'fail_reason'          => '',
            ];
        }

        $lastReason = 'JSON パースに失敗しました（出力形式不正または途中切断）。';
    }

    return [
        'success'              => false,
        'rewritten_prompt'     => '',
        'wh_ratio'             => '',
        'retries'              => MAX_RETRIES,
        'predicted_n'          => 0,
        'predicted_per_second' => 0.0,
        'fail_reason'          => $lastReason,
    ];
}

// === 非同期 API エンドポイント ===
if (isset($_GET['action']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=UTF-8');

    try {
        $action = (string)$_GET['action'];

        // 1. セッション初期化（出力ファイル名の発行）
        if ($action === 'init') {
            if (!is_readable(SYSTEM_PROMPT_FILE)) {
                throw new RuntimeException('システムプロンプトファイルが読み込めません: ' . SYSTEM_PROMPT_FILE);
            }
            if (!is_dir(OUTPUT_DIR) && !mkdir(OUTPUT_DIR, 0777, true)) {
                throw new RuntimeException('出力ディレクトリの作成に失敗しました: ' . OUTPUT_DIR);
            }

            $filename = 'prompts_' . date('Ymd_His') . '.txt';
            $fullPath = OUTPUT_DIR . DIRECTORY_SEPARATOR . $filename;

            echo json_encode([
                'ok'       => true,
                'filename' => $filename,
                'filepath' => $fullPath,
                'total'    => PROMPT_COUNT,
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // 2. プロンプトを1件生成してファイルへ追記
        if ($action === 'generate_one') {
            $input = json_decode((string)file_get_contents('php://input'), true);
            $filename = basename((string)($input['filename'] ?? ''));

            if (!preg_match('/^prompts_\d{8}_\d{6}\.txt$/', $filename)) {
                throw new RuntimeException('不正なファイル名が指定されました。');
            }

            $systemPrompt = trim((string)file_get_contents(SYSTEM_PROMPT_FILE));
            $seeds = loadAllSeeds();
            $seedDesc = buildSeedDescription($seeds);
            $generated = requestPromptWithRetry($systemPrompt, $seedDesc);

            if ($generated['success']) {
                $fullPath = OUTPUT_DIR . DIRECTORY_SEPARATOR . $filename;
                file_put_contents(
                    $fullPath,
                    $generated['rewritten_prompt'] . PHP_EOL,
                    FILE_APPEND | LOCK_EX
                );
            }

            echo json_encode([
                'ok'                   => true,
                'success'              => $generated['success'],
                'seed'                 => $seedDesc,
                'wh_ratio'             => $generated['wh_ratio'],
                'prompt'               => $generated['rewritten_prompt'],
                'retries'              => $generated['retries'],
                'predicted_n'          => $generated['predicted_n'],
                'predicted_per_second' => round($generated['predicted_per_second'], 1),
                'fail_reason'          => $generated['fail_reason'],
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        throw new RuntimeException('不明なアクションです。');
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode([
            'ok'    => false,
            'error' => $e->getMessage(),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="ja">
<head>
    <meta charset="UTF-8">
    <title>Photorealistic Prompt Generator (Qwen-Image 2.1)</title>
    <style>
        body { font-family: sans-serif; max-width: 960px; margin: 2rem auto; padding: 0 1rem; line-height: 1.6; color: #222; }
        .controls { display: flex; gap: 0.75rem; align-items: center; margin-bottom: 1.25rem; }
        button { padding: 0.75rem 1.5rem; font-size: 1rem; cursor: pointer; border: 1px solid #444; background: #fff; border-radius: 4px; }
        button:hover:not(:disabled) { background: #f0f0f0; }
        button:disabled { opacity: 0.5; cursor: not-allowed; }
        #btn-stop { border-color: #b00020; color: #b00020; display: none; }
        .progress-box { display: none; background: #f5f7fa; border: 1px solid #d0d7de; padding: 1rem; border-radius: 4px; margin-bottom: 1.25rem; }
        .progress-header { display: flex; justify-content: space-between; font-size: 0.95rem; margin-bottom: 0.5rem; font-weight: bold; }
        .progress-bar-bg { width: 100%; height: 14px; background: #e1e4e8; border-radius: 7px; overflow: hidden; }
        .progress-bar-fill { width: 0%; height: 100%; background: #2e7d32; transition: width 0.3s ease; }
        .filepath { font-size: 0.85rem; color: #555; margin-top: 0.5rem; word-break: break-all; }
        .error { display: none; color: #b00020; background: #fdecea; padding: 1rem; margin: 1rem 0; border-radius: 4px; }
        .warning { display: none; color: #8a5300; background: #fff4e5; padding: 1rem; margin: 1rem 0; border-radius: 4px; }
        ol { padding-left: 1.5rem; }
        li { margin-bottom: 1.25rem; background: #f9f9f9; padding: 0.85rem; border-left: 3px solid #666; }
        .meta { font-size: 0.85rem; color: #555; margin-bottom: 0.5rem; }
        .badge { display: inline-block; padding: 0.1rem 0.45rem; border-radius: 3px; font-weight: bold; margin-right: 0.5rem; font-size: 0.8rem; }
        .ratio { background: #e0e0e0; color: #222; }
        .speed { background: #e3f2fd; color: #0d47a1; }
        .retry { background: #ffe0b2; color: #7a4100; }
    </style>
</head>
<body>
    <h1>フォトリアル景観・スナップショット プロンプト生成</h1>

    <div class="controls">
        <button type="button" id="btn-start">プロンプトを<?= PROMPT_COUNT ?>個生成してファイル出力</button>
        <button type="button" id="btn-stop">中止</button>
    </div>

    <div id="progress-box" class="progress-box">
        <div class="progress-header">
            <span id="status-text">準備中...</span>
            <span id="elapsed-text">経過: 0秒</span>
        </div>
        <div class="progress-bar-bg">
            <div id="progress-fill" class="progress-bar-fill"></div>
        </div>
        <div id="filepath-text" class="filepath"></div>
    </div>

    <div id="error-box" class="error"></div>

    <div id="warning-box" class="warning">
        <strong>スキップされた生成（リトライ上限到達）:</strong>
        <ul id="warning-list"></ul>
    </div>

    <ol id="result-list"></ol>

    <script>
    (() => {
        const btnStart     = document.getElementById('btn-start');
        const btnStop      = document.getElementById('btn-stop');
        const progressBox  = document.getElementById('progress-box');
        const statusText   = document.getElementById('status-text');
        const elapsedText  = document.getElementById('elapsed-text');
        const progressFill = document.getElementById('progress-fill');
        const filepathText = document.getElementById('filepath-text');
        const errorBox     = document.getElementById('error-box');
        const warningBox   = document.getElementById('warning-box');
        const warningList  = document.getElementById('warning-list');
        const resultList   = document.getElementById('result-list');

        let abortController = null;
        let stopRequested = false;
        let timerId = null;

        function startTimer() {
            const startTime = Date.now();
            elapsedText.textContent = '経過: 0秒';
            timerId = setInterval(() => {
                const sec = Math.floor((Date.now() - startTime) / 1000);
                elapsedText.textContent = `経過: ${sec}秒`;
            }, 1000);
        }

        function stopTimer() {
            if (timerId !== null) {
                clearInterval(timerId);
                timerId = null;
            }
        }

        function showError(msg) {
            errorBox.textContent = `エラー: ${msg}`;
            errorBox.style.display = 'block';
        }

        function appendResult(data) {
            const li = document.createElement('li');

            const meta = document.createElement('div');
            meta.className = 'meta';

            const ratioBadge = document.createElement('span');
            ratioBadge.className = 'badge ratio';
            ratioBadge.textContent = data.wh_ratio;
            meta.appendChild(ratioBadge);

            if (data.predicted_per_second > 0) {
                const speedBadge = document.createElement('span');
                speedBadge.className = 'badge speed';
                speedBadge.textContent = `${data.predicted_per_second} tok/s (${data.predicted_n} tok)`;
                meta.appendChild(speedBadge);
            }

            if (data.retries > 0) {
                const retryBadge = document.createElement('span');
                retryBadge.className = 'badge retry';
                retryBadge.textContent = `リトライ ${data.retries}回`;
                meta.appendChild(retryBadge);
            }

            const seedLabel = document.createElement('strong');
            seedLabel.textContent = 'Seed: ';
            meta.appendChild(seedLabel);
            meta.appendChild(document.createTextNode(data.seed));

            const body = document.createElement('div');
            body.textContent = data.prompt;

            li.appendChild(meta);
            li.appendChild(body);
            resultList.appendChild(li);
        }

        function appendWarning(index, data) {
            warningBox.style.display = 'block';
            const li = document.createElement('li');
            li.textContent = `#${index} (${data.seed}) — ${data.fail_reason}`;
            warningList.appendChild(li);
        }

        btnStop.addEventListener('click', () => {
            stopRequested = true;
            if (abortController) {
                abortController.abort();
            }
            btnStop.disabled = true;
            statusText.textContent = '中止しています...';
        });

        btnStart.addEventListener('click', async () => {
            stopRequested = false;
            btnStart.disabled = true;
            btnStop.style.display = 'inline-block';
            btnStop.disabled = false;
            errorBox.style.display = 'none';
            warningBox.style.display = 'none';
            warningList.innerHTML = '';
            resultList.innerHTML = '';
            progressBox.style.display = 'block';
            progressFill.style.width = '0%';
            statusText.textContent = '初期化中...';
            filepathText.textContent = '';

            startTimer();

            try {
                const initRes = await fetch('?action=init', { method: 'POST' });
                const initData = await initRes.json();
                if (!initRes.ok || !initData.ok) {
                    throw new Error(initData.error || '初期化に失敗しました。');
                }

                const total = initData.total;
                const filename = initData.filename;
                filepathText.textContent = `出力先: ${initData.filepath}`;

                let successCount = 0;

                for (let i = 1; i <= total; i++) {
                    if (stopRequested) {
                        break;
                    }

                    statusText.textContent = `${i} / ${total} 件目を生成中...`;
                    abortController = new AbortController();

                    const res = await fetch('?action=generate_one', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ filename }),
                        signal: abortController.signal,
                    });

                    const data = await res.json();
                    if (!res.ok || !data.ok) {
                        throw new Error(data.error || `${i}件目の生成でエラーが発生しました。`);
                    }

                    if (data.success) {
                        successCount++;
                        appendResult(data);
                    } else {
                        appendWarning(i, data);
                    }

                    const percent = Math.round((i / total) * 100);
                    progressFill.style.width = `${percent}%`;
                }

                if (stopRequested) {
                    statusText.textContent = `中止しました（${successCount}件を保存済み）`;
                } else {
                    statusText.textContent = `完了しました（成功: ${successCount} / ${total} 件）`;
                }
            } catch (err) {
                if (err.name === 'AbortError') {
                    statusText.textContent = 'ユーザーにより中止されました。';
                } else {
                    showError(err.message);
                    statusText.textContent = 'エラーにより中断しました。';
                }
            } finally {
                stopTimer();
                abortController = null;
                btnStart.disabled = false;
                btnStop.style.display = 'none';
            }
        });
    })();
    </script>
</body>
</html>