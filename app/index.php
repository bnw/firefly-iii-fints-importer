<?php
declare(strict_types=1);

use App\Step;
use App\StepFunction;

// Load environment variables
$envFile = __DIR__ . '/../.env';
if (file_exists($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        if (trim($line) === '' || strpos(trim($line), '#') === 0) {
            continue;
        }
        $parts = explode('=', $line, 2);
        if (count($parts) === 2) {
            $_ENV[trim($parts[0])] = trim($parts[1]);
        }
    }
}

$projectRoot = __DIR__ . '/../';

// ---------------------------------------------------------------------------
// API routes
// ---------------------------------------------------------------------------

function list_config_files(string $projectRoot): array
{
    $configDirs = [
        $projectRoot . 'data/configurations',
        $projectRoot . 'app/configurations',
    ];

    $files = [];
    foreach ($configDirs as $dir) {
        if (!is_dir($dir)) {
            continue;
        }
        foreach (scandir($dir) as $file) {
            if ($file === '.' || $file === '..' || !str_ends_with($file, '.json')) {
                continue;
            }
            $filePath = $dir . DIRECTORY_SEPARATOR . $file;
            if (is_file($filePath)) {
                $files[] = [
                    'name' => $file,
                    'path' => $filePath,
                    'relative' => str_replace($projectRoot, '', $filePath),
                ];
            }
        }
    }
    usort($files, fn($a, $b) => strcasecmp($a['name'], $b['name']));
    return $files;
}

function resolve_config_path(string $relativePath, string $projectRoot): ?string
{
    $relativePath = rawurldecode($relativePath);
    if (strpos($relativePath, '..') !== false || str_starts_with($relativePath, '/')) {
        return null;
    }
    $real = realpath($projectRoot . $relativePath);
    $rootReal = realpath($projectRoot);
    if ($real === false || $rootReal === false || strpos($real, $rootReal) !== 0) {
        return null;
    }
    return $real;
}

// GET /api/config-files
$requestPath = strtok($_SERVER['REQUEST_URI'] ?? '', '?');  // strip query string
if ($requestPath === '/api/config-files' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    header('Content-Type: application/json');
    echo json_encode(['files' => list_config_files($projectRoot)]);
    exit;
}

// GET /api/config-file?name=example.json
// The frontend sends the config *filename* as a query param (not a URL path segment).
// Using a query param avoids the %2F-encoded-slash routing headaches: Apache's
// mod_rewrite + PHP REQUEST_URI disagree on how to handle /api/config/data%2F...%2Ffile.json,
// which is what caused the "Unexpected token '<'" JSON parse error.
if ($requestPath === '/api/config-file' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    header('Content-Type: application/json');
    $name = basename(rawurldecode($_GET['name'] ?? ''));
    if ($name === '' || $name === '.' || $name === '..') {
        http_response_code(400);
        echo json_encode(['error' => 'Missing name parameter']);
        exit;
    }
    // Search both config dirs for the basename
    $rootReal = realpath($projectRoot);
    $found = null;
    foreach (['data/configurations', 'app/configurations'] as $dir) {
        $real = realpath($projectRoot . $dir . '/' . $name);
        if ($real && strpos($real, $rootReal) === 0 && is_file($real)) {
            $found = $real;
            break;
        }
    }
    if ($found === null) {
        http_response_code(404);
        echo json_encode(['error' => 'File not found: ' . $name]);
        exit;
    }
    $config = json_decode(file_get_contents($found), true);
    if ($config === null) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid JSON']);
        exit;
    }
    echo json_encode(['config' => $config, 'path' => str_replace($projectRoot, '', $found)]);
    exit;
}

// GET /api/config/{path} (legacy — kept for compat, but now returns JSON on failure
// so a client never sees the main-app HTML fall through).
if (preg_match('~^/api/config/(.+)$~', $requestPath, $matches) && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    header('Content-Type: application/json');
    $relativePath = rawurldecode($matches[1]);
    $real = null;
    // Try as a relative path first
    $candidate = resolve_config_path($matches[1], $projectRoot);
    if ($candidate !== null && is_file($candidate)) {
        $real = $candidate;
    } else {
        // Fall back: treat as basename and search config dirs
        $name = basename($relativePath);
        $rootReal = realpath($projectRoot);
        foreach (['data/configurations', 'app/configurations'] as $dir) {
            $rp = realpath($projectRoot . $dir . '/' . $name);
            if ($rp && strpos($rp, $rootReal) === 0 && is_file($rp)) { $real = $rp; break; }
        }
    }
    if ($real === null) {
        http_response_code(404);
        echo json_encode(['error' => 'File not found']);
        exit;
    }
    $config = json_decode(file_get_contents($real), true);
    if ($config === null) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid JSON']);
        exit;
    }
    echo json_encode(['config' => $config, 'path' => str_replace($projectRoot, '', $real)]);
    exit;
}

// POST /save-config  (saves a named configuration JSON file)
// The frontend POSTs config_file_path (e.g. "data/configurations/my-config.json")
// and config_json (the JSON string). Writes to the host-mounted data/ dir.
if ($requestPath === '/save-config' && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['POST', 'GET'])) {
    header('Content-Type: application/json');
    $configFilePath = $_POST['config_file_path'] ?? '';
    $configJson = $_POST['config_json'] ?? '';
    if ($configFilePath === '' || $configJson === '') {
        echo json_encode(['success' => false, 'error' => 'Missing parameters']);
        exit;
    }
    // Sanitize: only allow writes under the two known config dirs (no traversal).
    $name = basename(rawurldecode($configFilePath));
    if ($name === '' || $name === '.' || $name === '..' || !str_ends_with($name, '.json')) {
        echo json_encode(['success' => false, 'error' => 'Invalid config file name']);
        exit;
    }
    if (json_decode($configJson, true) === null) {
        echo json_encode(['success' => false, 'error' => 'Invalid JSON']);
        exit;
    }
    // Write to data/configurations/ (the host-mounted, persistent dir)
    $target = $projectRoot . 'data/configurations/' . $name;
    $rootReal = realpath($projectRoot);
    $targetReal = realpath(dirname($target));
    if ($rootReal === false || $targetReal === false || strpos($targetReal, $rootReal) !== 0) {
        echo json_encode(['success' => false, 'error' => 'Access denied']);
        exit;
    }
    if (!is_dir(dirname($target))) {
        @mkdir(dirname($target), 0755, true);
    }
    $normalized = json_encode(json_decode($configJson, true), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    if (file_put_contents($target, $normalized) === false) {
        error_log('save-config: failed to write ' . $target);
        echo json_encode(['success' => false, 'error' => 'Failed to save file (directory not writable?)']);
        exit;
    }
    error_log('save-config: wrote ' . $target);
    echo json_encode(['success' => true, 'path' => 'data/configurations/' . $name]);
    exit;
}

// GET /health
if ($requestPath === '/health') {
    header('Content-Type: application/json');
    echo json_encode(['status' => 'ok', 'php' => PHP_VERSION]);
    exit;
}

// ---------------------------------------------------------------------------
// Main application
// ---------------------------------------------------------------------------
require_once __DIR__ . '/../vendor/autoload.php';

// Step functions are plain PHP functions in the App\StepFunction namespace.
// PSR-4 autoloading only loads *class* files, so we require each step file
// explicitly to register its top-level function into that namespace.
foreach ([
    'Setup',
    'CollectData',
    'Choose2FADevice',
    'Login',
    'ChooseAccount',
    'GetImportData',
    'RunImportBatched',
] as $stepFile) {
    require_once __DIR__ . '/' . $stepFile . '.php';
}

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorageFactory;

$loader = new \Twig\Loader\FilesystemLoader(__DIR__ . '/../app/public/html');
$twig = new \Twig\Environment($loader, [
    'cache' => __DIR__ . '/../var/twig',
    'auto_reload' => true,
    'debug' => getenv('APP_DEBUG') === '1',
]);

// Map a step name to the step indicator group it belongs to.
$stepGroups = [
    Step::STEP0_SETUP => 0,
    Step::STEP1_COLLECTING_DATA => 1,
    Step::STEP1p5_CHOOSE_2FA_DEVICE => 1,
    Step::STEP2_LOGIN => 1,
    Step::STEP3_CHOOSE_ACCOUNT => 2,
    Step::STEP4_GET_IMPORT_DATA => 3,
    Step::STEP5_RUN_IMPORT_BATCHED => 4,
];

// The step indicator highlight. The global 'current_step_group' is set right
// before each step function runs (see below), so 'step_class()' always knows
// which step is active.
$twig->addGlobal('current_step_group', 0);
$twig->addFunction(new \Twig\TwigFunction('step_class', function (string $group): string {
    $current = (int) ($GLOBALS['current_step_group'] ?? 0);
    $map = ['setup' => 0, 'bank' => 1, 'account' => 2, 'review' => 3, 'import' => 4];
    $index = $map[$group] ?? -1;
    if ($index < $current) {
        return 'done';
    }
    if ($index === $current) {
        return 'current';
    }
    return 'future';
}));

$request = Request::createFromGlobals();

// Create the Symfony session object the step functions rely on, backed by a
// NativeSessionStorageFactory (the clean, non-deprecated path on PHP 8.4+).
// NativeSessionStorage internally wraps the save handler in a
// SessionHandlerProxy + StrictSessionHandler, so no create_sid()/validateId()
// deprecation notices are emitted.
$sessionStorage = (new NativeSessionStorageFactory())->createStorage($request);
$session = new Session($sessionStorage);
$session->start();

$current_step = new Step($request->request->get('step', Step::STEP0_SETUP));

$automate_without_js = filter_var($_GET['automate'] ?? '', FILTER_VALIDATE_BOOLEAN);

$GLOBALS['current_step_group'] = 0;
do {
    $GLOBALS['current_step_group'] = $stepGroups[(string) $current_step] ?? 0;
    switch ((string) $current_step) {
        case Step::STEP0_SETUP:
            $current_step = StepFunction\Setup();
            break;
        case Step::STEP1_COLLECTING_DATA:
            $current_step = StepFunction\CollectData();
            break;
        case Step::STEP1p5_CHOOSE_2FA_DEVICE:
            $current_step = StepFunction\Choose2FADevice();
            break;
        case Step::STEP2_LOGIN:
            $current_step = StepFunction\Login();
            break;
        case Step::STEP3_CHOOSE_ACCOUNT:
            $current_step = StepFunction\ChooseAccount();
            break;
        case Step::STEP4_GET_IMPORT_DATA:
            $current_step = StepFunction\GetImportData();
            break;
        case Step::STEP5_RUN_IMPORT_BATCHED:
            $current_step = StepFunction\RunImportBatched();
            break;
        default:
            $current_step = Step::DONE;
            break;
    }
} while ($current_step != Step::DONE);
