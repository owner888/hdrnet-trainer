<?php
declare(strict_types=1);

use MyPHP\{App, PathName};

/**
 * Cross-platform (macOS + Windows) Python/PyTorch runtime locator and bootstrapper.
 * Uses bundled or system `uv` to manage an isolated venv inside UserData/runtime,
 * keeping app bundles small (~25 MB) while auto-selecting MPS (macOS) or CUDA/CPU (Windows).
 */
final class PythonEnvManager
{
    public static function isWindows(): bool
    {
        return PHP_OS_FAMILY === 'Windows';
    }

    public static function platformLabel(): string
    {
        return PHP_OS_FAMILY . ' (' . php_uname('m') . ')';
    }

    public static function trainerScriptPath(): string
    {
        $candidates = [];
        if (App::running()) {
            try {
                $candidates[] = App::path(PathName::Resources) . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'train_hdrnet_ncnn.py';
            } catch (Throwable) {
            }
        }
        $candidates[] = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'resources' . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'train_hdrnet_ncnn.py';
        foreach ($candidates as $p) {
            if (is_file($p)) {
                return $p;
            }
        }
        return $candidates[0];
    }

    public static function runtimeDir(): string
    {
        if (App::running()) {
            try {
                return App::path(PathName::UserData) . DIRECTORY_SEPARATOR . 'runtime';
            } catch (Throwable) {
            }
        }
        $home = getenv('HOME') ?: (getenv('USERPROFILE') ?: sys_get_temp_dir());
        return rtrim($home, '\\/') . DIRECTORY_SEPARATOR . '.hdrnet-trainer' . DIRECTORY_SEPARATOR . 'runtime';
    }

    public static function managedVenvDir(): string
    {
        return self::runtimeDir() . DIRECTORY_SEPARATOR . 'venv';
    }

    public static function managedPythonPath(): string
    {
        $venv = self::managedVenvDir();
        return self::isWindows()
            ? $venv . '\\Scripts\\python.exe'
            : $venv . '/bin/python';
    }

    public static function findUvBinary(): ?string
    {
        $bin = self::isWindows() ? 'uv.exe' : 'uv';
        $candidates = [];
        if (App::running()) {
            try {
                $candidates[] = App::path(PathName::Resources) . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . $bin;
            } catch (Throwable) {
            }
        }
        $platformDir = self::isWindows() ? 'windows-amd64' : (php_uname('m') === 'arm64' ? 'darwin-arm64' : 'darwin-amd64');
        $candidates[] = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'resources' . DIRECTORY_SEPARATOR . $platformDir . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . $bin;

        $home = getenv('HOME') ?: (getenv('USERPROFILE') ?: '');
        if ($home !== '') {
            $candidates[] = rtrim($home, '\\/') . DIRECTORY_SEPARATOR . '.local' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . $bin;
            $candidates[] = rtrim($home, '\\/') . DIRECTORY_SEPARATOR . '.cargo' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . $bin;
        }
        if (!self::isWindows()) {
            $candidates[] = '/opt/homebrew/bin/uv';
            $candidates[] = '/usr/local/bin/uv';
        }

        foreach ($candidates as $p) {
            if (is_file($p)) {
                return $p;
            }
        }
        return self::which($bin);
    }

    public static function resolvePython(string $customPython = ''): ?string
    {
        $custom = trim($customPython);
        if ($custom !== '' && is_file($custom)) {
            return $custom;
        }
        $managed = self::managedPythonPath();
        if (is_file($managed)) {
            return $managed;
        }
        return self::which(self::isWindows() ? 'python.exe' : 'python3');
    }

    /**
     * Detect NVIDIA GPU on Windows so we install CUDA PyTorch instead of CPU-only.
     */
    public static function hasNvidiaGpu(): bool
    {
        if (!self::isWindows() && PHP_OS_FAMILY !== 'Linux') {
            return false;
        }
        $smi = self::which(self::isWindows() ? 'nvidia-smi.exe' : 'nvidia-smi');
        if ($smi === null) {
            return false;
        }
        $out = [];
        $rc = 1;
        @exec(escapeshellarg($smi) . ' --query-gpu=name --format=csv,noheader', $out, $rc);
        return $rc === 0 && count($out) > 0 && trim($out[0]) !== '';
    }

    /**
     * Build the setup commands to create the managed venv and install PyTorch + numpy + Pillow.
     * @return list<list<string>>
     */
    public static function buildInstallSteps(string $uvBin, bool $preferCuda): array
    {
        $venv = self::managedVenvDir();
        $py = self::managedPythonPath();

        $steps = [
            [$uvBin, 'venv', '--python', '3.12', $venv],
        ];

        $pipCmd = [$uvBin, 'pip', 'install', '--python', $py];
        if (self::isWindows() && $preferCuda) {
            array_push($pipCmd, '--index-url', 'https://download.pytorch.org/whl/cu124', 'torch');
            $steps[] = $pipCmd;
            $steps[] = [$uvBin, 'pip', 'install', '--python', $py, 'numpy', 'pillow'];
        } else {
            array_push($pipCmd, 'torch', 'numpy', 'pillow');
            $steps[] = $pipCmd;
        }

        return $steps;
    }

    public static function which(string $binary): ?string
    {
        $pathEnv = (string)getenv('PATH');
        if ($pathEnv === '') {
            return null;
        }
        $sep = self::isWindows() ? ';' : ':';
        foreach (explode($sep, $pathEnv) as $dir) {
            if ($dir === '') {
                continue;
            }
            $full = rtrim($dir, '\\/') . DIRECTORY_SEPARATOR . $binary;
            if (is_file($full)) {
                return $full;
            }
        }
        return null;
    }
}