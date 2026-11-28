<?php
declare(strict_types=1);

use MyPHP\{App, Device, Window, WindowOptions};
use MyPHP\UI\Content;

require __DIR__ . '/boot.php';
require __DIR__ . '/src/StreamProcess.php';
require __DIR__ . '/src/PythonEnvManager.php';
require __DIR__ . '/src/TrainerState.php';

$state = new TrainerState();

App::setName('HDRnet Trainer');
App::whenReady(function () use ($state): void {
    [$w, $h] = Device::isDesktop() ? [960, 680] : [420, 844];
    $state->window = new Window(new WindowOptions(
        title: 'HDRnet Trainer',
        width: $w,
        height: $h,
        minWidth: 680,
        minHeight: 500,
        vibrancy: 'sidebar',
        stateKey: 'main',
        titleBarStyle: 'hiddenInset',
        content: Content::file(__DIR__ . '/view.php', $state),
    ));
    App::after(0.15, fn() => $state->probeEnvironment());
});
App::run();