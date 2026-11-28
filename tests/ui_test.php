<?php
// Headless UI & telemetry test for HDRnet Trainer: myphp test
declare(strict_types=1);

require (getenv('MYPHP_HOME') ?: throw new RuntimeException('run the tests with: myphp test')) . '/tests/Headless.php';
require __DIR__ . '/../src/StreamProcess.php';
require __DIR__ . '/../src/PythonEnvManager.php';
require __DIR__ . '/../src/TrainerState.php';

use MyPHP\Tests\Headless;
use MyPHP\UI\Content;
use function MyPHP\Tests\{check, same};

$state = new TrainerState(persist: false);
$state->envStatus = 'Ready';
$state->deviceType = 'mps';
$state->deviceName = 'Apple Silicon GPU (MPS)';
$state->pythonVersion = '3.12.9';
$state->torchVersion = '2.6.0';

$h = new Headless(Content::file(__DIR__ . '/../view.php', $state)->view, 960, 680);
$h->frame();

// 1. Workspace renders native navigation title, device summary, dataset & parameter sections
check($h->byText('HDRnet Trainer') !== null, 'navigation title visible');
check($h->byText('MPS · Apple Silicon GPU (MPS)') !== null, 'device summary visible');

// 2. Preset segmented picker updates hyperparameters
$h->clickText('Fast (15)');
$h->frame();
same(15, $state->epochs, 'Fast preset sets 15 epochs');
same('0.002', $state->lrChoice, 'Fast preset sets 2e-3 learning rate');
check($h->byText('2e-3') !== null, 'Learning Rate picker shows 2e-3 for Fast preset');

$h->clickText('Quality (80)');
$h->frame();
same(80, $state->epochs, 'Quality preset sets 80 epochs');

// 3. Simulate structured @@JSON training stream from train_hdrnet_ncnn.py
$state->isTraining = true;
$state->handleProcessLine('@@JSON {"event":"dataset","train_count":420,"val_count":60}');
$state->handleProcessLine('@@JSON {"event":"epoch","epoch":1,"epochs":80,"train_loss":0.1425,"val_psnr":null,"val_mae":null,"best_psnr":0.0,"elapsed_sec":2.5,"eta_sec":197.5}');
$state->handleProcessLine('@@JSON {"event":"epoch","epoch":5,"epochs":80,"train_loss":0.0712,"val_psnr":29.45,"val_mae":0.021,"best_psnr":29.45,"elapsed_sec":12.0,"eta_sec":180.0}');
$state->handleProcessLine('@@JSON {"event":"gray_check","hdr_ratio":1.0,"mean_out":0.501,"chroma_cast":0.0021}');
$state->handleProcessLine('@@JSON {"event":"exported","param_path":"/tmp/m.ncnn.param","bin_path":"/tmp/m.ncnn.bin","hdrnet_path":"/tmp/m.hdrnet","bin_bytes":965840}');
$state->isTraining = false;
$h->frame();

same(420, $state->trainCount, 'dataset event updates train count');
same(2, count($state->lossHistory), 'loss history recorded');
same(1, count($state->psnrHistory), 'psnr history recorded');
same(965840, $state->exportedBytes, 'exported FP16 bytes recorded');
check($h->byText('29.45 dB') !== null, 'best PSNR row updated');
check($h->byText('Open Output Folder') !== null, 'export action button appears');

// 4. Switch tabs cleanly
$h->clickText('Previews');
$h->frame();
same('previews', $state->tab, 'switched to Previews tab');
check($h->byText('No Previews Yet') !== null, 'empty previews placeholder visible');

$h->clickText('Console');
$h->frame();
same('console', $state->tab, 'switched to Console tab');
$state->appendLog('Epoch 5/80 | val_PSNR=29.45 dB');
$h->frame();
check($h->byText('Epoch 5/80 | val_PSNR=29.45 dB') !== null, 'console displays streamed log');

$h->clickText('Environment');
$h->frame();
same('env', $state->tab, 'switched to Environment tab');
check($h->byText('Initialize / Repair Engine') !== null, 'environment bootstrap action visible');

$state->isInstalling = true;
$state->envStatus = 'Installing';
foreach (['Preparing Python 3.12…', 'Installing dependencies…'] as $stage) {
    $state->engineMessage = $stage;
    $h->frame(2);
    check($h->byText($stage) !== null, "Environment shows $stage");
    check($h->byText('Cancel Installation') !== null, 'Installation can be cancelled');
}
$state->isInstalling = false;
$state->envStatus = 'Checking';
$state->engineMessage = 'Checking training engine…';
$h->frame(2);
check($h->byText('Checking training engine…') !== null, 'Environment shows verification after installation');
$state->envStatus = 'Ready';
$state->engineMessage = 'Training engine is ready.';
$h->frame(2);
check($h->byText('Training engine is ready.') !== null, 'Environment shows completion after verification');

exit(empty($GLOBALS['failures']) ? 0 : 1);