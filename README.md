# HDRnet Trainer

Native desktop trainer and FP16 NCNN exporter for **GCamAGC** neural bilateral grid models (`.hdrnet` / `.ncnn.param` + `.ncnn.bin`), built with [MyPHP](https://github.com/owner888/myphp) for **macOS (Metal)** and **Windows (Direct3D 11)**.

## Features

- **Zero external `pnnx` dependency**: Built-in pure-Python FP16 NCNN exporter writes exact 19-layer `hdrnet_bilateral.ncnn.param` + `965,840`-byte `.ncnn.bin` and single-file `.hdrnet` look weights directly from PyTorch.
- **One-click isolated Python runtime (`uv`)**: Bootstraps Python 3.12 + PyTorch into user Application Support without polluting system Python — auto-selects **Apple Silicon MPS** on macOS and **NVIDIA CUDA 12.4** (or CPU fallback) on Windows.
- **Live training dashboard**: Non-blocking streamed metrics (`@@JSON`), real-time Training Loss & Validation PSNR charts, neutral-gray invariance check, and before/after validation preview images.
- **Native macOS & Windows packaging**: Ships as a signed `.app` / `.dmg` on macOS and standalone `.exe` / installer on Windows via `myphp build`.

## Prerequisites

- [MyPHP](https://github.com/owner888/myphp) CLI (`myphp`) with PHP 8.4+ / 8.5 (`ext-ffi`)
- [`uv`](https://github.com/astral-sh/uv) (installed locally or bundled via `./scripts/fetch-uv.sh`)

## Quick Start

```bash
# Run headless UI & telemetry tests
myphp test

# Run with live reload
myphp dev
```

1. Open the **Environment** tab and click **Initialize / Repair Engine** (first run downloads Python 3.12 + PyTorch into your user data folder; or point to an existing Python environment).
2. In **Workspace**, select folders of PNG/JPG **Training Photos** and **Validation Photos**, choose an output folder and model name, and click **Start Training**.
3. Inspect the **Previews** tab and neutral-gray metrics, then import the exported `<model_name>.hdrnet` file into GCamAGC.

## Packaging for macOS & Windows

```bash
# 1. Fetch standalone uv binaries for macOS arm64 & Windows amd64 into resources/<platform>/bin/
./scripts/fetch-uv.sh all

# 2. Build macOS .app & .dmg (on macOS)
myphp build -platform darwin/arm64

# 3. Build Windows .exe & installer (on Windows with PHP 8.4/8.5 + ext-ffi)
myphp.cmd build
```

## License

MIT
