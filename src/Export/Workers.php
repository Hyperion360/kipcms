<?php
declare(strict_types=1);

namespace Kip\Cms\Export;

/**
 * Renders a build's pages in separate PHP processes, one per CPU core you give it. Each worker is
 * the same bin script run again (`cms:build --worker=I/N`), so it boots its own app and opens its
 * own SQLite connection; nothing is shared across a fork. A worker renders every Nth page, writes
 * the result to a temporary file, and exits. The parent reads the files back and merges them.
 *
 * Needs proc_open, which PHP ships on but some shared hosts disable. Without it, run() throws and
 * the caller falls back to a single process.
 */
final class Workers
{
    /**
     * @param list<string> $command the program and arguments that start a worker, without the --worker flags
     * @param array<string, string>|null $env extra environment for the workers (null inherits the parent's as is)
     */
    public function __construct(
        private readonly array $command,
        private readonly int $count,
        private readonly ?array $env = null,
    ) {
    }

    public static function available(): bool
    {
        return function_exists('proc_open') && !in_array('proc_open', array_map('trim', explode(',', (string) ini_get('disable_functions'))), true);
    }

    /** Most workers `--jobs=auto` starts. Measured: past four, wall time barely moves while CPU use keeps climbing. */
    public const AUTO_MAX = 4;

    /**
     * How many workers `--jobs=auto` starts: the logical CPU count, capped at AUTO_MAX, or 1 when the system will not say.
     */
    public static function cpuCount(): int
    {
        foreach (['nproc 2>/dev/null', 'sysctl -n hw.ncpu 2>/dev/null'] as $cmd) {
            if (!function_exists('shell_exec')) {
                break;
            }
            $n = (int) trim((string) @shell_exec($cmd));
            if ($n > 0) {
                return min($n, self::AUTO_MAX);
            }
        }
        return 1;
    }

    /**
     * Starts every worker, waits for all of them, and returns what each rendered.
     *
     * @return list<array{files: array<int, File>, warnings: array<int, string>, digest: string}>
     * @throws BuildException when a worker fails or cannot start
     */
    public function run(): array
    {
        if (!self::available()) {
            throw new BuildException('KIP_E_BUILD_WORKERS: --jobs needs proc_open, which this PHP has disabled. Build without --jobs.');
        }
        $dir = sys_get_temp_dir() . '/kip-build-' . bin2hex(random_bytes(6));
        if (!@mkdir($dir, 0700)) {
            throw new BuildException("KIP_E_BUILD_WORKERS: cannot create the temporary folder $dir.");
        }
        $procs = [];
        try {
            for ($i = 0; $i < $this->count; $i++) {
                $out = "$dir/$i.out";
                $err = "$dir/$i.err";
                $argv = [...$this->command, "--worker=$i/{$this->count}", "--worker-out=$out"];
                $env = $this->env === null ? null : [...getenv(), ...$this->env];
                $p = @proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$dir/$i.stdout", 'w'], 2 => ['file', $err, 'w']], $pipes, null, $env);
                if (!is_resource($p)) {
                    throw new BuildException("KIP_E_BUILD_WORKERS: cannot start worker $i.");
                }
                $procs[$i] = $p;
            }
            $parts = [];
            $failure = null;
            while ($procs !== []) {
                foreach ($procs as $i => $p) {
                    $st = proc_get_status($p);
                    if ($st['running']) {
                        continue;
                    }
                    $code = $st['exitcode'];
                    proc_close($p);
                    unset($procs[$i]);
                    if ($code !== 0 && $failure === null) {
                        $failure = $this->failureMessage("$dir/$i.err", $i, $code);
                    } elseif ($code === 0) {
                        $parts[$i] = $this->read("$dir/$i.out", $i);
                    }
                }
                if ($failure !== null) {
                    foreach ($procs as $p) {
                        proc_terminate($p);
                        proc_close($p);
                    }
                    $procs = [];
                    throw new BuildException($failure);
                }
                if ($procs !== []) {
                    usleep(5000);
                }
            }
            ksort($parts);
            return array_values($parts);
        } finally {
            foreach ($procs as $p) {
                proc_terminate($p);
                proc_close($p);
            }
            foreach (glob("$dir/*") ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }

    private function failureMessage(string $errFile, int $worker, int $code): string
    {
        $text = trim((string) @file_get_contents($errFile));
        $text = preg_replace('/^Build failed: /', '', $text) ?? $text;
        return $text !== '' ? $text : "KIP_E_BUILD_WORKERS: worker $worker exited with status $code.";
    }

    /** @return array{files: array<int, File>, warnings: array<int, string>, digest: string} */
    private function read(string $file, int $worker): array
    {
        $raw = @file_get_contents($file);
        $part = $raw === false ? false : @unserialize($raw, ['allowed_classes' => [File::class]]);
        if (!is_array($part) || !isset($part['files'], $part['warnings'], $part['digest']) || !is_array($part['files']) || !is_array($part['warnings']) || !is_string($part['digest'])) {
            throw new BuildException("KIP_E_BUILD_WORKERS: worker $worker returned no usable result.");
        }
        return $part;
    }
}
