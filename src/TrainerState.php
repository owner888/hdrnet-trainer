<?php
declare(strict_types=1);

use MyPHP\{App, Clipboard, Dialog, OpenDialogOptions, PathName, Shell, Window};
use MyPHP\UI\Image as UIImage;

/**
 * Observable application state and actions for HDRnet Trainer.
 * Drives the 4-tab desktop UI (Workspace, Previews, Console, Environment)
 * and streams live training progress from train_hdrnet_ncnn.py.
 */
final class TrainerState
{
    public string $tab = 'workspace';
    public ?Window $window = null;

    // Dataset & output paths
    public string $trainDir = '';
    public string $valDir = '';
    public string $outputDir = '';
    public string $modelName = 'hdrnet_bilateral';
    public int $trainCount = 0;
    public int $valCount = 0;

    // Hyperparameters
    public int $epochs = 45;
    public int $batchSize = 32;
    public string $lrChoice = '0.0015';
    public int $valEvery = 5;
    public bool $savePreviews = true;

    // Environment & device status
    public string $customPython = '';
    public string $uvPath = '';
    public string $resolvedPython = '';
    public string $envStatus = 'Checking'; // Checking | Ready | NeedsSetup | Installing | Error
    public string $deviceType = 'unknown'; // mps | cuda | cpu | unknown
    public string $deviceName = 'Detecting backend...';
    public string $pythonVersion = '-';
    public string $torchVersion = '-';
    public bool $nvidiaDetected = false;
    public string $engineMessage = '';

    // Live training metrics
    public bool $isTraining = false;
    public bool $isInstalling = false;
    public string $statusText = 'Ready to train a GCamAGC neural bilateral grid (.hdrnet).';
    public int $currentEpoch = 0;
    public float $progress = 0.0;
    public float $lastLoss = 0.0;
    public float $bestPsnr = 0.0;
    public float $lastMae = 0.0;
    public float $elapsedSec = 0.0;
    public float $etaSec = 0.0;

    /** @var list<array{epoch: int, loss: float}> */
    public array $lossHistory = [];
    /** @var list<array{epoch: int, psnr: float}> */
    public array $psnrHistory = [];
    /** @var list<array{hdr_ratio: float, mean_out: float, chroma_cast: float}> */
    public array $grayChecks = [];

    // Outputs & preview images
    public string $exportedParam = '';
    public string $exportedBin = '';
    public string $exportedHdrnet = '';
    public int $exportedBytes = 0;

    /** @var list<array{id: string, index: int, comparePath: string, image: ?UIImage}> */
    public array $previews = [];

    // Console log ring buffer
    /** @var list<array{id: int, text: string, isErr: bool}> */
    public array $logs = [];
    private int $nextLogId = 1;
    private const int MAX_LOGS = 600;

    // Active child process
    private ?StreamProcess $activeProc = null;
    /** @var list<list<string>> */
    private array $installQueue = [];

    public string $notice = '';
    public ?string $consoleToast = null;

    public function __construct(private bool $persist = true)
    {
        $this->outputDir = $this->defaultOutputDir();
        if ($this->persist) {
            $this->loadConfig();
        }
        $this->refreshLocalEnvInfo();
    }

    private function defaultOutputDir(): string
    {
        $home = getenv('HOME') ?: (getenv('USERPROFILE') ?: sys_get_temp_dir());
        return rtrim($home, '\\/') . DIRECTORY_SEPARATOR . 'HDRnetOutputs';
    }

    private function configPath(): string
    {
        return PythonEnvManager::runtimeDir() . DIRECTORY_SEPARATOR . 'trainer_config.json';
    }

    private function loadConfig(): void
    {
        $p = $this->configPath();
        if (!is_file($p)) {
            return;
        }
        $raw = @file_get_contents($p);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            return;
        }
        if (is_string($data['trainDir'] ?? null)) {
            $this->trainDir = $data['trainDir'];
            $this->trainCount = self::countPhotos($this->trainDir);
        }
        if (is_string($data['valDir'] ?? null)) {
            $this->valDir = $data['valDir'];
            $this->valCount = self::countPhotos($this->valDir);
        }
        if (is_string($data['outputDir'] ?? null) && $data['outputDir'] !== '') {
            $this->outputDir = $data['outputDir'];
        }
        if (is_string($data['modelName'] ?? null) && $data['modelName'] !== '') {
            $this->modelName = $data['modelName'];
        }
        if (is_int($data['epochs'] ?? null)) {
            $this->epochs = max(1, min(300, $data['epochs']));
        }
        if (is_int($data['batchSize'] ?? null)) {
            $this->batchSize = $data['batchSize'];
        }
        if (is_string($data['lrChoice'] ?? null)) {
            $this->lrChoice = $data['lrChoice'];
        }
        if (is_string($data['customPython'] ?? null)) {
            $this->customPython = $data['customPython'];
        }
    }

    public function saveConfig(): void
    {
        if (!$this->persist) {
            return;
        }
        $dir = dirname($this->configPath());
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $payload = [
            'trainDir' => $this->trainDir,
            'valDir' => $this->valDir,
            'outputDir' => $this->outputDir,
            'modelName' => $this->modelName,
            'epochs' => $this->epochs,
            'batchSize' => $this->batchSize,
            'lrChoice' => $this->lrChoice,
            'customPython' => $this->customPython,
        ];
        @file_put_contents($this->configPath(), json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    public function refreshLocalEnvInfo(): void
    {
        $this->uvPath = PythonEnvManager::findUvBinary() ?? '';
        $this->resolvedPython = PythonEnvManager::resolvePython($this->customPython) ?? '';
        $this->nvidiaDetected = PythonEnvManager::hasNvidiaGpu();
    }

    public function probeEnvironment(): void
    {
        $this->refreshLocalEnvInfo();
        $this->engineMessage = '';
        if ($this->resolvedPython === '') {
            $this->envStatus = 'NeedsSetup';
            $this->deviceType = 'unknown';
            $this->deviceName = 'Python runtime not initialized';
            $this->pythonVersion = '-';
            $this->torchVersion = '-';
            $this->statusText = 'Open the Environment tab to initialize the local PyTorch runtime.';
            return;
        }

        $script = PythonEnvManager::trainerScriptPath();
        if (!is_file($script)) {
            $this->envStatus = 'Error';
            $this->deviceName = 'Missing train_hdrnet_ncnn.py';
            $this->appendLog('Trainer script not found at: ' . $script, true);
            return;
        }

        $this->envStatus = 'Checking';
        $this->engineMessage = 'Checking training engine…';
        $this->deviceName = 'Probing PyTorch backend...';
        $probeLines = [];
        $missingPackage = null;
        try {
            StreamProcess::start(
                [$this->resolvedPython, $script, '--probe-only'],
                function (string $line, bool $isErr) use (&$probeLines, &$missingPackage): void {
                    if (!$isErr) {
                        $probeLines[] = $line;
                    } else {
                        if (preg_match("/^ModuleNotFoundError: No module named '(numpy|PIL|torch)'/", $line, $match)) {
                            $missingPackage = match ($match[1]) { 'numpy' => 'NumPy', 'PIL' => 'Pillow', 'torch' => 'PyTorch' };
                        }
                        $this->appendLog($line, true);
                    }
                },
                function (int $code) use (&$probeLines, &$missingPackage): void {
                    if ($code === 0) {
                        foreach (array_reverse($probeLines) as $ln) {
                            $json = json_decode($ln, true);
                            if (is_array($json) && ($json['event'] ?? '') === 'probe') {
                                $this->envStatus = 'Ready';
                                $this->engineMessage = 'Training engine is ready.';
                                $this->pythonVersion = (string)($json['python'] ?? '-');
                                $this->torchVersion = (string)($json['torch'] ?? '-');
                                $this->deviceType = (string)($json['device'] ?? 'cpu');
                                $this->deviceName = (string)($json['device_name'] ?? 'CPU');
                                $this->statusText = "Engine ready on {$this->deviceName} (PyTorch {$this->torchVersion}).";
                                $this->appendLog("Environment ready: Python {$this->pythonVersion}, PyTorch {$this->torchVersion}, device={$this->deviceType} ({$this->deviceName})", false);
                                return;
                            }
                        }
                    }
                    $this->envStatus = $missingPackage !== null ? 'NeedsSetup' : 'Error';
                    $this->engineMessage = $missingPackage !== null
                        ? "$missingPackage could not be imported. Choose Initialize / Repair Engine."
                        : 'Could not check the training engine. See Console for details.';
                    $this->deviceType = 'unknown';
                    $this->deviceName = $missingPackage !== null ? "$missingPackage is missing from the selected Python" : 'Could not check the training engine';
                    $this->pythonVersion = '-';
                    $this->torchVersion = '-';
                    $this->statusText = $missingPackage !== null
                        ? 'Open Environment and choose Initialize / Repair Engine.'
                        : 'Check Console for details.';
                },
                env: ['PYTHONUNBUFFERED' => '1'],
            );
        } catch (Throwable $e) {
            $this->envStatus = 'Error';
            $this->deviceName = $e->getMessage();
            $this->engineMessage = 'Could not check the training engine. See Console for details.';
            $this->appendLog('Probe failed: ' . $e->getMessage(), true);
        }
    }

    public function installRuntime(): void
    {
        if ($this->isInstalling || $this->isTraining) {
            return;
        }
        $this->refreshLocalEnvInfo();
        if ($this->uvPath === '') {
            $this->envStatus = 'Error';
            $this->notice = 'uv binary not found. Run scripts/fetch-uv.sh or install uv.';
            $this->engineMessage = 'Setup is unavailable because uv was not found.';
            $this->appendLog('Cannot initialize runtime: `uv` binary was not found in app resources or PATH.', true);
            return;
        }

        $runtimeDir = PythonEnvManager::runtimeDir();
        if (!is_dir($runtimeDir)) {
            @mkdir($runtimeDir, 0755, true);
        }

        $this->isInstalling = true;
        $this->envStatus = 'Installing';
        $this->statusText = 'Installing isolated Python 3.12 + PyTorch runtime via uv...';
        $this->notice = '';
        $this->installQueue = PythonEnvManager::buildInstallSteps($this->uvPath, $this->nvidiaDetected);
        $this->appendLog('=== Initializing managed Python runtime in ' . PythonEnvManager::managedVenvDir() . ' ===', false);
        $this->runNextInstallStep();
    }

    private function runNextInstallStep(): void
    {
        if ($this->installQueue === []) {
            $this->isInstalling = false;
            $this->customPython = '';
            $this->saveConfig();
            $this->appendLog('=== Packages installed. Checking the training engine. ===', false);
            $this->probeEnvironment();
            return;
        }

        $cmd = array_shift($this->installQueue);
        $this->engineMessage = $cmd[1] === 'venv' ? 'Preparing Python 3.12…' : 'Installing dependencies…';
        $this->appendLog('$ ' . implode(' ', $cmd), false);
        try {
            $this->activeProc = StreamProcess::start(
                $cmd,
                function (string $line, bool $isErr): void {
                    $this->appendLog($line, $isErr);
                },
                function (int $code, bool $killed): void {
                    $this->activeProc = null;
                    if ($killed) {
                        $this->isInstalling = false;
                        $this->installQueue = [];
                        $this->envStatus = 'NeedsSetup';
                        $this->statusText = 'Runtime installation cancelled.';
                        $this->engineMessage = $this->statusText;
                        return;
                    }
                    if ($code !== 0) {
                        $this->isInstalling = false;
                        $this->installQueue = [];
                        $this->envStatus = 'Error';
                        $this->statusText = "Runtime installation failed (exit code {$code}). See Console.";
                        $this->notice = 'Installation failed. Check the Console tab for details.';
                        $this->engineMessage = $this->notice;
                        return;
                    }
                    $this->runNextInstallStep();
                },
                env: ['UV_NO_PROGRESS' => '1'],
            );
        } catch (Throwable $e) {
            $this->isInstalling = false;
            $this->installQueue = [];
            $this->envStatus = 'Error';
            $this->engineMessage = 'Could not start installation. See Console for details.';
            $this->appendLog('Install error: ' . $e->getMessage(), true);
        }
    }

    public function pickTrainDir(): void
    {
        $paths = Dialog::open(new OpenDialogOptions(
            parent: $this->window,
            title: 'Select Training Photos Directory',
            defaultPath: $this->trainDir,
            directory: true,
        ));
        if ($paths !== []) {
            $this->setTrainDir($paths[0]);
        }
    }

    public function setTrainDir(string $dir): void
    {
        $this->trainDir = trim($dir);
        $this->trainCount = self::countPhotos($this->trainDir);
        $this->saveConfig();
    }

    public function pickValDir(): void
    {
        $paths = Dialog::open(new OpenDialogOptions(
            parent: $this->window,
            title: 'Select Validation Photos Directory',
            defaultPath: $this->valDir,
            directory: true,
        ));
        if ($paths !== []) {
            $this->setValDir($paths[0]);
        }
    }

    public function setValDir(string $dir): void
    {
        $this->valDir = trim($dir);
        $this->valCount = self::countPhotos($this->valDir);
        $this->saveConfig();
    }

    public function pickOutputDir(): void
    {
        $paths = Dialog::open(new OpenDialogOptions(
            parent: $this->window,
            title: 'Select Model Output Directory',
            defaultPath: $this->outputDir,
            directory: true,
            createDirectories: true,
        ));
        if ($paths !== []) {
            $this->outputDir = $paths[0];
            $this->saveConfig();
        }
    }

    public function applyPreset(string $preset): void
    {
        match ($preset) {
            'fast' => [$this->epochs, $this->batchSize, $this->lrChoice, $this->valEvery] = [15, 32, '0.002', 5],
            'balanced' => [$this->epochs, $this->batchSize, $this->lrChoice, $this->valEvery] = [45, 32, '0.0015', 5],
            'quality' => [$this->epochs, $this->batchSize, $this->lrChoice, $this->valEvery] = [80, 32, '0.001', 5],
            default => null,
        };
        $this->saveConfig();
    }

    public function canStartTraining(): bool
    {
        return !$this->isTraining
            && !$this->isInstalling
            && $this->envStatus === 'Ready'
            && $this->trainDir !== ''
            && $this->valDir !== ''
            && is_dir($this->trainDir)
            && is_dir($this->valDir);
    }

    public function startTraining(): void
    {
        if ($this->isTraining || $this->isInstalling) {
            return;
        }
        $this->trainCount = self::countPhotos($this->trainDir);
        $this->valCount = self::countPhotos($this->valDir);
        if ($this->envStatus !== 'Ready' || $this->resolvedPython === '') {
            $this->notice = 'Python/PyTorch runtime is not ready. Open the Environment tab first.';
            $this->tab = 'env';
            return;
        }
        if ($this->trainCount <= 0 || $this->valCount <= 0) {
            $this->notice = 'Both Training and Validation folders must contain PNG/JPG photos.';
            return;
        }

        $safeStem = preg_replace('/[^A-Za-z0-9._-]/', '_', trim($this->modelName)) ?: 'hdrnet_bilateral';
        $this->modelName = $safeStem;
        if ($this->outputDir === '') {
            $this->outputDir = $this->defaultOutputDir();
        }
        if (!is_dir($this->outputDir)) {
            @mkdir($this->outputDir, 0755, true);
        }
        $this->saveConfig();

        // Reset run metrics
        $this->isTraining = true;
        $this->currentEpoch = 0;
        $this->progress = 0.0;
        $this->lastLoss = 0.0;
        $this->bestPsnr = 0.0;
        $this->lastMae = 0.0;
        $this->elapsedSec = 0.0;
        $this->etaSec = 0.0;
        $this->lossHistory = [];
        $this->psnrHistory = [];
        $this->grayChecks = [];
        $this->previews = [];
        $this->exportedParam = '';
        $this->exportedBin = '';
        $this->exportedHdrnet = '';
        $this->exportedBytes = 0;
        $this->notice = '';
        $this->statusText = 'Loading dataset and initializing neural bilateral grid...';

        $script = PythonEnvManager::trainerScriptPath();
        $argv = [
            $this->resolvedPython,
            $script,
            '--train-dir', $this->trainDir,
            '--val-dir', $this->valDir,
            '--epochs', (string)$this->epochs,
            '--batch-size', (string)$this->batchSize,
            '--lr', $this->lrChoice,
            '--val-every', (string)max(1, $this->valEvery),
            '--out', $this->outputDir,
            '--model-name', $safeStem,
            '--exporter', 'native',
            '--json-progress',
        ];
        if ($this->savePreviews) {
            $argv[] = '--save-previews';
        }

        $this->appendLog('=== Starting HDRnet Training ===', false);
        $this->appendLog('$ ' . implode(' ', $argv), false);

        try {
            $this->activeProc = StreamProcess::start(
                $argv,
                function (string $line, bool $isErr): void {
                    $this->handleProcessLine($line, $isErr);
                },
                function (int $code, bool $killed): void {
                    $this->activeProc = null;
                    $this->isTraining = false;
                    if ($killed) {
                        $this->statusText = 'Training stopped by user.';
                        $this->notice = 'Training stopped.';
                        $this->appendLog('=== Training cancelled by user ===', true);
                    } elseif ($code !== 0) {
                        $this->statusText = "Training exited with error code {$code}. Check Console.";
                        $this->notice = "Training failed (exit {$code}).";
                        $this->appendLog("=== Training failed with exit code {$code} ===", true);
                    } else {
                        $this->progress = 1.0;
                        $this->statusText = sprintf(
                            'Completed! Best PSNR %.2f dB · Exported %s.hdrnet (%.1f KB)',
                            $this->bestPsnr,
                            $this->modelName,
                            $this->exportedBytes / 1024.0,
                        );
                        $this->notice = 'Training finished and .hdrnet model exported.';
                        $this->appendLog('=== Training finished successfully ===', false);
                    }
                },
                env: ['PYTHONUNBUFFERED' => '1'],
            );
        } catch (Throwable $e) {
            $this->isTraining = false;
            $this->statusText = 'Failed to start training process.';
            $this->notice = $e->getMessage();
            $this->appendLog('Start error: ' . $e->getMessage(), true);
        }
    }

    public function stopActiveTask(): void
    {
        if ($this->activeProc !== null) {
            $this->activeProc->kill();
            $this->activeProc = null;
        }
    }

    /**
     * Parse a stdout/stderr line from train_hdrnet_ncnn.py.
     * Public so headless unit tests can drive exact training telemetry deterministically.
     */
    public function handleProcessLine(string $line, bool $isErr = false): void
    {
        if (!$isErr && str_starts_with($line, '@@JSON ')) {
            $json = json_decode(substr($line, 7), true);
            if (is_array($json)) {
                $this->applyJsonEvent($json);
                return;
            }
        }
        $this->appendLog($line, $isErr);
    }

    /** @param array<string, mixed> $ev */
    private function applyJsonEvent(array $ev): void
    {
        $type = (string)($ev['event'] ?? '');
        switch ($type) {
            case 'dataset':
                $this->trainCount = (int)($ev['train_count'] ?? $this->trainCount);
                $this->valCount = (int)($ev['val_count'] ?? $this->valCount);
                $this->statusText = "Loaded {$this->trainCount} train & {$this->valCount} val photos. Training...";
                break;

            case 'device':
                $this->deviceType = (string)($ev['device'] ?? $this->deviceType);
                $this->deviceName = (string)($ev['device_name'] ?? $this->deviceName);
                break;

            case 'epoch':
                $ep = (int)($ev['epoch'] ?? 0);
                $total = max(1, (int)($ev['epochs'] ?? $this->epochs));
                $loss = (float)($ev['train_loss'] ?? 0.0);
                $this->currentEpoch = $ep;
                $this->progress = min(1.0, max(0.0, $ep / $total));
                $this->lastLoss = $loss;
                $this->elapsedSec = (float)($ev['elapsed_sec'] ?? 0.0);
                $this->etaSec = (float)($ev['eta_sec'] ?? 0.0);
                $this->lossHistory[] = ['epoch' => $ep, 'loss' => $loss];

                if (isset($ev['val_psnr']) && is_numeric($ev['val_psnr'])) {
                    $psnr = (float)$ev['val_psnr'];
                    $this->psnrHistory[] = ['epoch' => $ep, 'psnr' => $psnr];
                    $this->bestPsnr = max($this->bestPsnr, (float)($ev['best_psnr'] ?? $psnr));
                }
                if (isset($ev['val_mae']) && is_numeric($ev['val_mae'])) {
                    $this->lastMae = (float)$ev['val_mae'];
                }
                $this->statusText = sprintf(
                    'Epoch %d/%d · Loss %.4f%s · ETA %s',
                    $ep,
                    $total,
                    $loss,
                    $this->bestPsnr > 0 ? sprintf(' · Best %.2f dB', $this->bestPsnr) : '',
                    self::formatDuration($this->etaSec),
                );
                break;

            case 'gray_check':
                $this->grayChecks[] = [
                    'hdr_ratio' => (float)($ev['hdr_ratio'] ?? 1.0),
                    'mean_out' => (float)($ev['mean_out'] ?? 0.0),
                    'chroma_cast' => (float)($ev['chroma_cast'] ?? 0.0),
                ];
                break;

            case 'preview':
                $idx = (int)($ev['index'] ?? count($this->previews));
                $compare = (string)($ev['compare'] ?? '');
                $decoded = null;
                if ($compare !== '' && is_file($compare) && App::running()) {
                    try {
                        $bytes = file_get_contents($compare);
                        if (is_string($bytes) && $bytes !== '') {
                            $decoded = UIImage::fromBytes($bytes, 1024);
                        }
                    } catch (Throwable $e) {
                        $this->appendLog('Preview decode skipped: ' . $e->getMessage(), true);
                    }
                }
                $this->previews[] = [
                    'id' => 'sample_' . $idx,
                    'index' => $idx,
                    'comparePath' => $compare,
                    'image' => $decoded,
                ];
                break;

            case 'exported':
                $this->exportedParam = (string)($ev['param_path'] ?? '');
                $this->exportedBin = (string)($ev['bin_path'] ?? '');
                $this->exportedHdrnet = (string)($ev['hdrnet_path'] ?? '');
                $this->exportedBytes = (int)($ev['bin_bytes'] ?? 0);
                break;

            case 'error':
                $msg = (string)($ev['message'] ?? 'Unknown error');
                $this->notice = $msg;
                $this->appendLog($msg, true);
                break;
        }
    }

    public function openOutputFolder(): void
    {
        if (!App::running()) {
            return;
        }
        if ($this->exportedHdrnet !== '' && is_file($this->exportedHdrnet)) {
            Shell::showItemInFolder($this->exportedHdrnet);
        } elseif ($this->outputDir !== '' && is_dir($this->outputDir)) {
            Shell::openPath($this->outputDir);
        }
    }

    public function copyHdrnetPath(): void
    {
        if ($this->exportedHdrnet === '' || !App::running()) {
            return;
        }
        Clipboard::writeText($this->exportedHdrnet);
        $this->notice = 'Copied .hdrnet path to clipboard.';
    }

    public function copyLogs(): void
    {
        if (!App::running() || $this->logs === []) {
            return;
        }
        $text = implode("\n", array_map(static fn(array $l): string => $l['text'], $this->logs));
        try {
            Clipboard::writeText($text);
            $this->consoleToast = 'Logs copied to clipboard.';
        } catch (Throwable $e) {
            $this->appendLog('Clipboard: ' . $e->getMessage(), true);
            $this->consoleToast = 'Could not copy logs.';
        }
    }

    public function clearLogs(): void
    {
        $this->logs = [];
    }

    public function appendLog(string $text, bool $isErr = false): void
    {
        $this->logs[] = ['id' => $this->nextLogId++, 'text' => $text, 'isErr' => $isErr];
        if (count($this->logs) > self::MAX_LOGS) {
            $this->logs = array_slice($this->logs, -self::MAX_LOGS);
        }
    }

    public static function formatDuration(float $seconds): string
    {
        $s = max(0, (int)round($seconds));
        $m = intdiv($s, 60);
        $r = $s % 60;
        if ($m >= 60) {
            $h = intdiv($m, 60);
            $m = $m % 60;
            return sprintf('%dh %02dm', $h, $m);
        }
        return sprintf('%dm %02ds', $m, $r);
    }

    public static function countPhotos(string $dir): int
    {
        if ($dir === '' || !is_dir($dir)) {
            return 0;
        }
        $count = 0;
        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            );
            foreach ($it as $file) {
                if (!$file->isFile()) {
                    continue;
                }
                $ext = strtolower($file->getExtension());
                if ($ext === 'png' || $ext === 'jpg' || $ext === 'jpeg') {
                    $count++;
                }
            }
        } catch (Throwable) {
            return 0;
        }
        return $count;
    }
}