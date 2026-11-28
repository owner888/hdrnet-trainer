<?php
// Pure declarative SwiftUI view for HDRnet Trainer ($this is TrainerState).
declare(strict_types=1);

$card = fn(string $title, ?View $trailing, View|array|null ...$body) => VStack(alignment: HorizontalAlignment::leading, spacing: 10)(
    HStack(alignment: VerticalAlignment::center, spacing: 8)(
        Text($title)->font(Font::headline),
        Spacer(),
        $trailing,
    ),
    ...$body,
)
    ->padding(16)
    ->frame(maxWidth: INF, alignment: Alignment::topLeading)
    ->background(Color::secondarySystemGroupedBackground)
    ->cornerRadius(12)
    ->border(Color::separator);

$badgeColor = fn(): Color => match ($this->envStatus) {
    'Ready' => match ($this->deviceType) {
        'mps', 'cuda' => Color::green,
        default => Color::orange,
    },
    'Installing', 'Checking' => Color::blue,
    'NeedsSetup' => Color::orange,
    default => Color::red,
};

$envBadge = fn() => HStack(spacing: 6)(
    Circle()->fill($badgeColor())->frame(width: 8, height: 8),
    Text(verbatim: $this->envStatus === 'Ready'
        ? strtoupper($this->deviceType) . ' · ' . $this->deviceName
        : $this->envStatus . ' · ' . $this->deviceName)
        ->font(Font::caption)
        ->foregroundStyle(Color::primary),
)
    ->padding(Edge::horizontal, 10)
    ->padding(Edge::vertical, 5)
    ->background($badgeColor()->opacity(0.14))
    ->clipShape(Capsule());

$dirRow = fn(string $label, string $value, string $placeholder, int $count, Closure $onBrowse, Closure $onChanged) =>
    HStack(alignment: VerticalAlignment::center, spacing: 10)(
        VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
            Text($label)->font(Font::subheadline),
            Text(verbatim: $count > 0 ? "{$count} photos" : 'No photos scanned')
                ->font(Font::caption)
                ->foregroundStyle($count > 0 ? Color::green : Color::secondary),
        )->frame(width: 150, alignment: Alignment::leading),
        Text(verbatim: $value !== '' ? $value : $placeholder)
            ->font(Font::caption)
            ->monospaced()
            ->foregroundStyle($value !== '' ? Color::primary : Color::secondary)
            ->lineLimit(1)
            ->padding(Edge::horizontal, 10)
            ->padding(Edge::vertical, 7)
            ->frame(maxWidth: INF, alignment: Alignment::leading)
            ->background(Color::tertiarySystemGroupedBackground)
            ->cornerRadius(8),
        Button('Browse…', action: $onBrowse)
            ->buttonStyle(ButtonStyle::bordered)
            ->disabled($this->isTraining || $this->isInstalling),
    );

$metricTile = fn(string $label, string $value, Color $accent) => VStack(alignment: HorizontalAlignment::leading, spacing: 4)(
    Text($label)->font(Font::caption)->foregroundStyle(Color::secondary),
    Text(verbatim: $value)->font(Font::title3)->fontWeight(Weight::semibold)->foregroundStyle($accent),
)
    ->padding(12)
    ->frame(maxWidth: INF, alignment: Alignment::leading)
    ->background(Color::tertiarySystemGroupedBackground)
    ->cornerRadius(10);

$lossChart = function () {
    $vals = array_column($this->lossHistory, 'loss');
    $maxY = $vals !== [] ? max(0.05, max($vals) * 1.15) : 0.2;
    $single = count($this->lossHistory) === 1;
    return VStack(alignment: HorizontalAlignment::leading, spacing: 6)(
        Text('Training Loss')->font(Font::subheadline)->foregroundStyle(Color::secondary),
        $this->lossHistory === []
            ? VStack(spacing: 4)(
                Text('Waiting for epochs…')->font(Font::caption)->foregroundStyle(Color::secondary),
            )->frame(maxWidth: INF, height: 150)->background(Color::tertiarySystemGroupedBackground)->cornerRadius(8)
            : Chart()(array_map(fn(array $pt) => $single
                ? [PointMark(
                    x: PlottableValue::value('Epoch', $pt['epoch']),
                    y: PlottableValue::value('Loss', $pt['loss']),
                )->foregroundStyle(Color::blue)->symbolSize(64)]
                : [
                    AreaMark(
                        x: PlottableValue::value('Epoch', $pt['epoch']),
                        y: PlottableValue::value('Loss', $pt['loss']),
                        stacking: MarkStackingMethod::unstacked,
                    )->foregroundStyle(Color::blue->opacity(0.14))->interpolationMethod(InterpolationMethod::monotone),
                    LineMark(
                        x: PlottableValue::value('Epoch', $pt['epoch']),
                        y: PlottableValue::value('Loss', $pt['loss']),
                    )->foregroundStyle(Color::blue)->interpolationMethod(InterpolationMethod::monotone),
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
        Text('Validation PSNR (dB)')->font(Font::subheadline)->foregroundStyle(Color::secondary),
        $this->psnrHistory === []
            ? VStack(spacing: 4)(
                Text('Evaluates every ' . $this->valEvery . ' epochs')->font(Font::caption)->foregroundStyle(Color::secondary),
            )->frame(maxWidth: INF, height: 150)->background(Color::tertiarySystemGroupedBackground)->cornerRadius(8)
            : Chart()(array_map(fn(array $pt) => $single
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

$workspaceTab = fn() => ScrollView()(VStack(alignment: HorizontalAlignment::leading, spacing: 14)(
    // Header bar
    HStack(alignment: VerticalAlignment::center, spacing: 12)(
        VStack(alignment: HorizontalAlignment::leading, spacing: 4)(
            Text('GCamAGC HDRnet Neural Trainer')->font(Font::title2)->fontWeight(Weight::bold),
            Text(verbatim: $this->statusText)->font(Font::subheadline)->foregroundStyle(Color::secondary),
        ),
        Spacer(),
        $envBadge(),
        $this->isTraining
            ? Button('Stop Training', action: fn() => $this->stopActiveTask(), role: ButtonRole::destructive)
                ->buttonStyle(ButtonStyle::borderedProminent)
            : Button('Start Training', action: fn() => $this->startTraining())
                ->buttonStyle(ButtonStyle::borderedProminent)
                ->disabled(!$this->canStartTraining()),
    ),

    $this->notice !== ''
        ? HStack(spacing: 8)(
            Text(verbatim: $this->notice)->font(Font::subheadline)->foregroundStyle(Color::primary),
            Spacer(),
            Button('Dismiss', action: function (): void { $this->notice = ''; })->buttonStyle(ButtonStyle::borderless),
        )->padding(Edge::horizontal, 12)->padding(Edge::vertical, 8)->background(Color::blue->opacity(0.12))->cornerRadius(8)
        : null,

    // Progress bar when training or completed
    ($this->isTraining || $this->progress > 0.0)
        ? ProgressView(
            title: sprintf('Progress · Epoch %d / %d (%.0f%%)', $this->currentEpoch, $this->epochs, $this->progress * 100.0),
            value: $this->progress,
            total: 1.0,
        )
        : null,

    // Dataset & Export Card
    $card('Dataset & Export', null,
        $dirRow('Training Photos', $this->trainDir, 'Select folder of PNG/JPG photos…', $this->trainCount,
            fn() => $this->pickTrainDir(), fn(string $v) => $this->setTrainDir($v)),
        $dirRow('Validation Photos', $this->valDir, 'Select folder of validation photos…', $this->valCount,
            fn() => $this->pickValDir(), fn(string $v) => $this->setValDir($v)),
        HStack(alignment: VerticalAlignment::center, spacing: 10)(
            Text('Output Folder')->font(Font::subheadline)->frame(width: 150, alignment: Alignment::leading),
            Text(verbatim: $this->outputDir)
                ->font(Font::caption)->monospaced()->lineLimit(1)
                ->padding(Edge::horizontal, 10)->padding(Edge::vertical, 7)
                ->frame(maxWidth: INF, alignment: Alignment::leading)
                ->background(Color::tertiarySystemGroupedBackground)->cornerRadius(8),
            Button('Choose…', action: fn() => $this->pickOutputDir())
                ->buttonStyle(ButtonStyle::bordered)
                ->disabled($this->isTraining),
        ),
        HStack(alignment: VerticalAlignment::center, spacing: 10)(
            Text('Model Name')->font(Font::subheadline)->frame(width: 150, alignment: Alignment::leading),
            TextField('hdrnet_bilateral', text: $this->modelName)->frame(width: 240)->disabled($this->isTraining),
            Text('Exports .ncnn.param + .ncnn.bin + single-file .hdrnet (965 KB FP16)')
                ->font(Font::caption)->foregroundStyle(Color::secondary),
        ),
    ),

    // Hyperparameters Card
    $card('Training Settings',
        HStack(spacing: 6)(
            Button('Fast (15)', action: fn() => $this->applyPreset('fast'))->buttonStyle(ButtonStyle::bordered)->disabled($this->isTraining),
            Button('Balanced (45)', action: fn() => $this->applyPreset('balanced'))->buttonStyle(ButtonStyle::bordered)->disabled($this->isTraining),
            Button('Quality (80)', action: fn() => $this->applyPreset('quality'))->buttonStyle(ButtonStyle::bordered)->disabled($this->isTraining),
        ),
        HStack(alignment: VerticalAlignment::center, spacing: 16)(
            Stepper("Epochs: {$this->epochs}", value: $this->epochs, in: [5, 200], step: 5)->disabled($this->isTraining),
            HStack(spacing: 6)(
                Text('Batch')->font(Font::subheadline)->foregroundStyle(Color::secondary),
                Picker('Batch Size', selection: $this->batchSize)(
                    Text('8')->tag(8),
                    Text('16')->tag(16),
                    Text('32')->tag(32),
                    Text('64')->tag(64),
                )->pickerStyle(PickerStyle::segmented)->disabled($this->isTraining),
            ),
            HStack(spacing: 6)(
                Text('LR')->font(Font::subheadline)->foregroundStyle(Color::secondary),
                Picker('Learning Rate', selection: $this->lrChoice)(
                    Text('5e-4')->tag('0.0005'),
                    Text('1e-3')->tag('0.001'),
                    Text('1.5e-3')->tag('0.0015'),
                    Text('3e-3')->tag('0.003'),
                )->pickerStyle(PickerStyle::segmented)->disabled($this->isTraining),
            ),
        ),
        HStack(alignment: VerticalAlignment::center, spacing: 18)(
            Stepper("Validate Every: {$this->valEvery} ep", value: $this->valEvery, in: [1, 20], step: 1)->disabled($this->isTraining),
            Toggle('Save validation before/after preview images', isOn: $this->savePreviews)->disabled($this->isTraining),
            Spacer(),
        ),
    ),

    // Live Metrics & Charts Card
    $card('Live Training Metrics',
        $this->exportedHdrnet !== ''
            ? HStack(spacing: 8)(
                Button('Copy .hdrnet Path', action: fn() => $this->copyHdrnetPath())->buttonStyle(ButtonStyle::bordered),
                Button('Open Output Folder', action: fn() => $this->openOutputFolder())->buttonStyle(ButtonStyle::borderedProminent),
            )
            : null,
        HStack(spacing: 10)(
            $metricTile('Epoch', "{$this->currentEpoch} / {$this->epochs}", Color::primary),
            $metricTile('Latest Loss', $this->lastLoss > 0 ? sprintf('%.4f', $this->lastLoss) : '—', Color::blue),
            $metricTile('Best Val PSNR', $this->bestPsnr > 0 ? sprintf('%.2f dB', $this->bestPsnr) : '—', Color::green),
            $metricTile('Elapsed / ETA', $this->elapsedSec > 0
                ? TrainerState::formatDuration($this->elapsedSec) . ' / ' . TrainerState::formatDuration($this->etaSec)
                : '—', Color::secondary),
        ),
        HStack(alignment: VerticalAlignment::top, spacing: 14)(
            $lossChart(),
            $psnrChart(),
        ),
        $this->grayChecks !== []
            ? HStack(spacing: 12)(
                Text('Neutral Gray Invariance:')->font(Font::caption)->foregroundStyle(Color::secondary),
                ...array_map(fn(array $g) => Text(verbatim: sprintf(
                    'HDR %.1fx → mean %.3f, chroma cast %.4f',
                    $g['hdr_ratio'],
                    $g['mean_out'],
                    $g['chroma_cast'],
                ))->font(Font::caption)->monospaced()->foregroundStyle($g['chroma_cast'] < 0.015 ? Color::green : Color::orange), $this->grayChecks),
            )
            : null,
    ),
)->padding(20));

$previewsTab = fn() => ScrollView()(VStack(alignment: HorizontalAlignment::leading, spacing: 14)(
    HStack()(
        VStack(alignment: HorizontalAlignment::leading, spacing: 4)(
            Text('Validation Previews')->font(Font::title2)->fontWeight(Weight::bold),
            Text('Left: Underexposed Input · Center: HDRnet Predicted · Right: Multi-Scale HDR+ Teacher')
                ->font(Font::subheadline)->foregroundStyle(Color::secondary),
        ),
        Spacer(),
        $this->exportedHdrnet !== ''
            ? Button('Open Output Folder', action: fn() => $this->openOutputFolder())->buttonStyle(ButtonStyle::bordered)
            : null,
    ),
    $this->previews === []
        ? ContentUnavailableView(
            'No Previews Yet',
            systemImage: 'photo.on.rectangle.angled',
            description: 'Enable "Save validation before/after preview images" and run a training session to inspect visual results here.',
        )->frame(minHeight: 380)
        : VStack(alignment: HorizontalAlignment::leading, spacing: 14)(
            Each($this->previews, id: 'id')(fn(array $item) => $card(
                'Sample #' . ($item['index'] + 1),
                Text(verbatim: basename($item['comparePath']))->font(Font::caption)->monospaced()->foregroundStyle(Color::secondary),
                $item['image'] !== null
                    ? Image($item['image'])->resizable()->scaledToFit()->frame(maxWidth: INF, height: 220)->cornerRadius(8)
                    : Text(verbatim: 'Saved to ' . $item['comparePath'])->font(Font::caption)->monospaced()->foregroundStyle(Color::secondary),
            )),
        ),
)->padding(20));

$consoleTab = fn() => VStack(alignment: HorizontalAlignment::leading, spacing: 12)(
    HStack()(
        VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
            Text('Training Console')->font(Font::title2)->fontWeight(Weight::bold),
            Text(verbatim: count($this->logs) . ' lines')->font(Font::caption)->foregroundStyle(Color::secondary),
        ),
        Spacer(),
        Button('Copy Logs', action: fn() => $this->copyLogs())->buttonStyle(ButtonStyle::bordered)->disabled($this->logs === []),
        Button('Clear', action: fn() => $this->clearLogs())->buttonStyle(ButtonStyle::bordered)->disabled($this->logs === []),
    ),
    $this->logs === []
        ? ContentUnavailableView(
            'Console is Empty',
            systemImage: 'terminal',
            description: 'Environment probe, uv package installation, and PyTorch training logs appear here in real time.',
        )
        : ScrollView()(VStack(alignment: HorizontalAlignment::leading, spacing: 3)(
            Each($this->logs, id: 'id')(fn(array $line) => Text(verbatim: $line['text'])
                ->font(Font::caption)
                ->monospaced()
                ->foregroundStyle($line['isErr'] ? Color::orange : Color::primary)
                ->frame(maxWidth: INF, alignment: Alignment::leading)),
        )->padding(12))
            ->frame(maxWidth: INF, maxHeight: INF)
            ->background(Color::secondarySystemGroupedBackground)
            ->cornerRadius(10)
            ->border(Color::separator),
)->padding(20);

$envTab = fn() => ScrollView()(VStack(alignment: HorizontalAlignment::leading, spacing: 14)(
    HStack()(
        VStack(alignment: HorizontalAlignment::leading, spacing: 4)(
            Text('Python & GPU Environment')->font(Font::title2)->fontWeight(Weight::bold),
            Text('Managed via uv in user Application Support (zero system Python pollution, macOS MPS & Windows CUDA auto-detected).')
                ->font(Font::subheadline)->foregroundStyle(Color::secondary),
        ),
        Spacer(),
        $envBadge(),
    ),

    $card('Detected Hardware & Runtime',
        Button('Re-probe', action: fn() => $this->probeEnvironment())
            ->buttonStyle(ButtonStyle::bordered)
            ->disabled($this->isInstalling || $this->isTraining),
        LabeledContent('Host Platform', PythonEnvManager::platformLabel()),
        LabeledContent('Compute Backend', $this->deviceName),
        LabeledContent('Python Version', $this->pythonVersion),
        LabeledContent('PyTorch Version', $this->torchVersion),
        LabeledContent('uv Binary', $this->uvPath !== '' ? $this->uvPath : 'Not found'),
        LabeledContent('Active Python', $this->resolvedPython !== '' ? $this->resolvedPython : 'Not installed'),
        LabeledContent('Managed Venv', PythonEnvManager::managedVenvDir()),
    ),

    $card('One-Click Runtime Bootstrap (uv)', null,
        Text(verbatim: PythonEnvManager::isWindows()
            ? ($this->nvidiaDetected
                ? 'NVIDIA GPU detected on Windows: will install PyTorch with CUDA 12.4 acceleration.'
                : 'No NVIDIA GPU detected: will install standard CPU PyTorch on Windows.')
            : 'Apple macOS detected: will install Python 3.12 + PyTorch with Apple Silicon MPS GPU acceleration.')
            ->font(Font::subheadline)->foregroundStyle(Color::secondary),
        HStack(spacing: 10)(
            $this->isInstalling
                ? Button('Cancel Install', action: fn() => $this->stopActiveTask(), role: ButtonRole::destructive)
                    ->buttonStyle(ButtonStyle::borderedProminent)
                : Button('Initialize / Repair Engine', action: fn() => $this->installRuntime())
                    ->buttonStyle(ButtonStyle::borderedProminent)
                    ->disabled($this->isTraining || $this->uvPath === ''),
            $this->isInstalling ? ProgressView('Installing packages via uv…') : null,
            Spacer(),
        ),
    ),

    $card('Advanced: Custom Python Executable', null,
        Text('Optional: point directly to an existing conda/venv python binary with torch, numpy, and pillow installed.')
            ->font(Font::caption)->foregroundStyle(Color::secondary),
        HStack(spacing: 10)(
            TextField('/path/to/python3 (leave empty for managed venv)', text: $this->customPython)
                ->frame(maxWidth: INF),
            Button('Apply & Probe', action: function (): void {
                $this->saveConfig();
                $this->probeEnvironment();
            })->buttonStyle(ButtonStyle::bordered)->disabled($this->isTraining || $this->isInstalling),
        ),
    ),
)->padding(20));

return fn() => TabView(selection: $this->tab)(
    Tab('Workspace', systemImage: 'slider.horizontal.3', value: 'workspace')($workspaceTab()),
    Tab('Previews', systemImage: 'photo.stack', value: 'previews')($previewsTab()),
    Tab('Console', systemImage: 'terminal', value: 'console')($consoleTab()),
    Tab('Environment', systemImage: 'cpu', value: 'env')($envTab()),
)->tabViewStyle(TabViewStyle::sidebarAdaptable);