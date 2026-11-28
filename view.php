<?php
// Pure SwiftUI-style declarative view for HDRnet Trainer ($this is TrainerState).
declare(strict_types=1);

$statusColor = fn(): Color => match ($this->envStatus) {
    'Ready' => in_array($this->deviceType, ['mps', 'cuda'], true) ? Color::green : Color::orange,
    'Installing', 'Checking' => Color::blue,
    'NeedsSetup' => Color::orange,
    default => Color::red,
};

$statusSummary = fn(): string => match ($this->envStatus) {
    'Ready' => strtoupper($this->deviceType) . ' · ' . $this->deviceName,
    default => $this->deviceName,
};

$folderRow = fn(string $label, string $path, string $placeholder, ?int $count, Closure $onChoose) =>
    HStack(spacing: 10)(
        VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
            Text($label),
            ($count !== null && $count > 0)
                ? Text(verbatim: "{$count} photos")->font(Font::caption)->foregroundStyle(Color::green)
                : null,
        ),
        Spacer(),
        Text(verbatim: $path !== '' ? $path : $placeholder)
            ->font(Font::subheadline)
            ->foregroundStyle(Color::secondary)
            ->lineLimit(1),
        Button('Choose…', action: $onChoose)->disabled($this->isTraining || $this->isInstalling),
    );

$presetBinding = new Binding(
    get: fn(): string => match (true) {
        $this->epochs <= 20 => 'fast',
        $this->epochs >= 70 => 'quality',
        default => 'balanced',
    },
    set: fn(string $p) => $this->applyPreset($p),
);

$lossChart = function () {
    $vals = array_column($this->lossHistory, 'loss');
    $maxY = $vals !== [] ? max(0.05, max($vals) * 1.15) : 0.2;
    $single = count($this->lossHistory) === 1;
    return VStack(alignment: HorizontalAlignment::leading, spacing: 6)(
        Text('Training Loss')->font(Font::caption)->foregroundStyle(Color::secondary),
        Chart()(array_map(fn(array $pt) => $single
            ? [PointMark(
                x: PlottableValue::value('Epoch', $pt['epoch']),
                y: PlottableValue::value('Loss', $pt['loss']),
            )->foregroundStyle(Color::accentColor)->symbolSize(64)]
            : [
                AreaMark(
                    x: PlottableValue::value('Epoch', $pt['epoch']),
                    y: PlottableValue::value('Loss', $pt['loss']),
                    stacking: MarkStackingMethod::unstacked,
                )->foregroundStyle(Color::accentColor->opacity(0.14))->interpolationMethod(InterpolationMethod::monotone),
                LineMark(
                    x: PlottableValue::value('Epoch', $pt['epoch']),
                    y: PlottableValue::value('Loss', $pt['loss']),
                )->foregroundStyle(Color::accentColor)->interpolationMethod(InterpolationMethod::monotone),
            ], $this->lossHistory))
            ->chartXScale(domain: [1, max(2, $this->epochs)])
            ->chartYScale(domain: [0.0, $maxY])
            ->chartYAxis(new AxisMarks(format: fn(float $v) => sprintf('%.3f', $v)))
            ->frame(height: 150),
    )->frame(maxWidth: INF, alignment: Alignment::leading);
};

$psnrChart = function () {
    $vals = array_column($this->psnrHistory, 'psnr');
    $minY = $vals !== [] ? max(0.0, floor(min($vals) - 2.0)) : 20.0;
    $maxY = $vals !== [] ? max($minY + 4.0, ceil(max($vals) + 2.0)) : 35.0;
    $single = count($this->psnrHistory) === 1;
    return VStack(alignment: HorizontalAlignment::leading, spacing: 6)(
        Text('Validation PSNR (dB)')->font(Font::caption)->foregroundStyle(Color::secondary),
        Chart()(array_map(fn(array $pt) => $single
            ? [PointMark(
                x: PlottableValue::value('Epoch', $pt['epoch']),
                y: PlottableValue::value('PSNR', $pt['psnr']),
            )->foregroundStyle(Color::green)->symbolSize(64)]
            : [
                AreaMark(
                    x: PlottableValue::value('Epoch', $pt['epoch']),
                    y: PlottableValue::value('PSNR', $pt['psnr']),
                    stacking: MarkStackingMethod::unstacked,
                )->foregroundStyle(Color::green->opacity(0.14))->interpolationMethod(InterpolationMethod::monotone),
                LineMark(
                    x: PlottableValue::value('Epoch', $pt['epoch']),
                    y: PlottableValue::value('PSNR', $pt['psnr']),
                )->foregroundStyle(Color::green)->interpolationMethod(InterpolationMethod::monotone),
            ], $this->psnrHistory))
            ->chartXScale(domain: [1, max(2, $this->epochs)])
            ->chartYScale(domain: [$minY, $maxY])
            ->chartYAxis(new AxisMarks(format: fn(float $v) => sprintf('%.1f', $v)))
            ->frame(height: 150),
    )->frame(maxWidth: INF, alignment: Alignment::leading);
};

$workspaceTab = fn() => Form()(
    // Compact engine & live status banner
    Section()(
        HStack(spacing: 10)(
            Circle()->fill($statusColor())->frame(width: 8, height: 8),
            VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                Text(verbatim: $statusSummary())->font(Font::headline),
                Text(verbatim: $this->notice !== '' ? $this->notice : $this->statusText)
                    ->font(Font::caption)
                    ->foregroundStyle(Color::secondary),
            ),
            Spacer(),
            in_array($this->envStatus, ['NeedsSetup', 'Error'], true) && !$this->isInstalling
                ? Button('Set Up Engine…', action: function (): void { $this->tab = 'env'; })
                : null,
            $this->exportedHdrnet !== ''
                ? Button('Reveal Model', action: fn() => $this->openOutputFolder())
                : null,
        ),
        ($this->isTraining || $this->progress > 0.0)
            ? ProgressView(
                title: sprintf('Epoch %d / %d (%.0f%%)', $this->currentEpoch, $this->epochs, $this->progress * 100.0),
                value: $this->progress,
                total: 1.0,
            )
            : null,
    ),

    Section(header: 'Dataset & Output', footer: 'Exports 19-layer .ncnn.param, 965 KB FP16 .ncnn.bin, and single-file .hdrnet for GCamAGC.')(
        $folderRow('Training Photos', $this->trainDir, 'Not selected', $this->trainCount, fn() => $this->pickTrainDir()),
        $folderRow('Validation Photos', $this->valDir, 'Not selected', $this->valCount, fn() => $this->pickValDir()),
        $folderRow('Output Folder', $this->outputDir, 'Default output folder', null, fn() => $this->pickOutputDir()),
        HStack(spacing: 10)(
            Text('Model Name'),
            Spacer(),
            TextField('hdrnet_bilateral', text: $this->modelName)->frame(width: 220)->disabled($this->isTraining),
        ),
    ),

    Section(header: 'Training Parameters')(
        HStack(spacing: 10)(
            Text('Preset'),
            Spacer(),
            Picker('Preset', selection: $presetBinding)(
                Text('Fast (15)')->tag('fast'),
                Text('Balanced (45)')->tag('balanced'),
                Text('Quality (80)')->tag('quality'),
            )->pickerStyle(PickerStyle::segmented)->labelsHidden()->disabled($this->isTraining),
        ),
        Stepper("Epochs: {$this->epochs}", value: $this->epochs, in: [5, 200], step: 5)->disabled($this->isTraining),
        Picker('Batch Size', selection: $this->batchSize)(
            Text('8')->tag(8),
            Text('16')->tag(16),
            Text('32')->tag(32),
            Text('64')->tag(64),
        )->disabled($this->isTraining),
        Picker('Learning Rate', selection: $this->lrChoice)(
            Text('5e-4')->tag('0.0005'),
            Text('1e-3')->tag('0.001'),
            Text('1.5e-3 (Default)')->tag('0.0015'),
            Text('3e-3')->tag('0.003'),
        )->disabled($this->isTraining),
        Stepper("Validate Every: {$this->valEvery} epochs", value: $this->valEvery, in: [1, 20], step: 1)->disabled($this->isTraining),
        Toggle('Save Validation Previews', isOn: $this->savePreviews)->toggleStyle(ToggleStyle::switch)->disabled($this->isTraining),
    ),

    ($this->isTraining || $this->lossHistory !== [] || $this->exportedHdrnet !== '')
        ? Section(header: 'Metrics')(
            LabeledContent('Epoch', "{$this->currentEpoch} / {$this->epochs}"),
            LabeledContent('Latest Loss', $this->lastLoss > 0 ? sprintf('%.4f', $this->lastLoss) : '—'),
            LabeledContent('Best Validation PSNR', $this->bestPsnr > 0 ? sprintf('%.2f dB', $this->bestPsnr) : '—'),
            $this->elapsedSec > 0
                ? LabeledContent('Elapsed / ETA', TrainerState::formatDuration($this->elapsedSec) . ' / ' . TrainerState::formatDuration($this->etaSec))
                : null,
            ($this->lossHistory !== [] || $this->psnrHistory !== [])
                ? HStack(alignment: VerticalAlignment::top, spacing: 16)(
                    $this->lossHistory !== [] ? $lossChart() : null,
                    $this->psnrHistory !== [] ? $psnrChart() : null,
                )
                : null,
            array_map(fn(array $g) => LabeledContent(
                sprintf('Neutral Gray (%.1fx)', $g['hdr_ratio']),
                sprintf('mean %.3f · cast %.4f', $g['mean_out'], $g['chroma_cast']),
            ), $this->grayChecks),
            $this->exportedHdrnet !== ''
                ? HStack(spacing: 10)(
                    Button('Copy .hdrnet Path', action: fn() => $this->copyHdrnetPath()),
                    Button('Open Output Folder', action: fn() => $this->openOutputFolder())->buttonStyle(ButtonStyle::borderedProminent),
                )
                : null,
        )
        : null,
)
    ->navigationTitle('HDRnet Trainer')
    ->toolbar(
        $this->isTraining
            ? Button('Stop Training', action: fn() => $this->stopActiveTask(), role: ButtonRole::destructive)
                ->buttonStyle(ButtonStyle::borderedProminent)
            : Button('Start Training', action: fn() => $this->startTraining())
                ->buttonStyle(ButtonStyle::borderedProminent)
                ->disabled(!$this->canStartTraining()),
    );

$previewsTab = fn() => ($this->previews === []
    ? ContentUnavailableView(
        'No Previews Yet',
        systemImage: 'photo.on.rectangle.angled',
        description: 'Run a training session with Save Validation Previews enabled to compare Input, HDRnet Predicted, and HDR+ Teacher.',
    )
    : Form()(
        Each($this->previews, id: 'id')(fn(array $item) => Section(
            header: 'Sample #' . ($item['index'] + 1),
            footer: 'Left: Underexposed Input · Center: HDRnet Predicted · Right: Multi-Scale HDR+ Teacher',
        )(
            $item['image'] !== null
                ? Image($item['image'])->resizable()->scaledToFit()->frame(maxWidth: INF, height: 220)->cornerRadius(8)
                : LabeledContent('File', basename($item['comparePath'])),
        )),
    ))
    ->navigationTitle('Previews')
    ->toolbar(
        $this->exportedHdrnet !== ''
            ? Button('Open Output Folder', action: fn() => $this->openOutputFolder())
            : null,
    );

$consoleTab = fn() => ($this->logs === []
    ? ContentUnavailableView(
        'Console is Empty',
        systemImage: 'terminal',
        description: 'Environment probe, uv installation, and PyTorch training logs appear here.',
    )
    : ListView($this->logs, id: 'id')(fn(array $line) => Text(verbatim: $line['text'])
        ->font(Font::caption)
        ->monospaced()
        ->foregroundStyle($line['isErr'] ? Color::orange : Color::primary))
        ->listStyle(ListStyle::plain))
    ->navigationTitle('Console')
    ->toolbar(
        Text(verbatim: count($this->logs) . ' lines')->foregroundStyle(Color::secondary),
        Button('Copy', action: fn() => $this->copyLogs())->disabled($this->logs === []),
        Button('Clear', action: fn() => $this->clearLogs())->disabled($this->logs === []),
    );

$envTab = fn() => Form()(
    Section(header: 'Runtime')(
        LabeledContent('Status', $statusSummary()),
        LabeledContent('Host Platform', PythonEnvManager::platformLabel()),
        LabeledContent('Python', $this->pythonVersion),
        LabeledContent('PyTorch', $this->torchVersion),
        LabeledContent('uv Binary', $this->uvPath !== '' ? $this->uvPath : 'Not found'),
        LabeledContent('Active Python', $this->resolvedPython !== '' ? $this->resolvedPython : 'Not installed'),
    ),

    Section(
        header: 'Managed Engine (uv)',
        footer: PythonEnvManager::isWindows()
            ? ($this->nvidiaDetected
                ? 'NVIDIA GPU detected: installs PyTorch with CUDA 12.4 in your Application Support folder.'
                : 'No NVIDIA GPU detected: installs standard CPU PyTorch in your Application Support folder.')
            : 'Installs isolated Python 3.12 + PyTorch (Apple Silicon MPS) in your Application Support folder.',
    )(
        $this->isInstalling
            ? ProgressView('Installing Python 3.12 & PyTorch via uv…')
            : null,
        $this->isInstalling
            ? Button('Cancel Installation', action: fn() => $this->stopActiveTask(), role: ButtonRole::destructive)
            : Button('Initialize / Repair Engine', action: fn() => $this->installRuntime())
                ->buttonStyle(ButtonStyle::borderedProminent)
                ->disabled($this->isTraining || $this->uvPath === ''),
    ),

    Section(header: 'Custom Python', footer: 'Optional path to an existing venv or conda python with torch, numpy, and pillow.')(
        HStack(spacing: 10)(
            Text('Executable'),
            Spacer(),
            TextField('/path/to/python3', text: $this->customPython)->frame(width: 280),
        ),
        Button('Apply & Re-probe', action: function (): void {
            $this->saveConfig();
            $this->probeEnvironment();
        })->disabled($this->isTraining || $this->isInstalling),
    ),
)
    ->navigationTitle('Environment')
    ->toolbar(
        Button('Re-probe', action: fn() => $this->probeEnvironment())->disabled($this->isInstalling || $this->isTraining),
    );

return fn() => TabView(selection: $this->tab)(
    Tab('Workspace', systemImage: 'slider.horizontal.3', value: 'workspace')($workspaceTab()),
    Tab('Previews', systemImage: 'photo.stack', value: 'previews')($previewsTab()),
    Tab('Console', systemImage: 'terminal', value: 'console')($consoleTab())->badge(count($this->logs)),
    Tab('Environment', systemImage: 'cpu', value: 'env')($envTab()),
)->tabViewStyle(TabViewStyle::sidebarAdaptable);