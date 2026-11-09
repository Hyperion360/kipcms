<?php
declare(strict_types=1);

namespace Kip\Cms\Tests;

use Kip\Cms\Export\BuildException;
use Kip\Cms\Export\Workers;
use PHPUnit\Framework\TestCase;

final class WorkersTest extends TestCase
{
    public function testAFailingWorkerFailsTheWholeBuildWithItsOwnMessage(): void
    {
        $workers = new Workers([PHP_BINARY, '-r', 'fwrite(STDERR, "Build failed: KIP_E_BUILD_RENDER: /x answered 500, expected 200.\n"); exit(1);', '--'], 3);
        try {
            $workers->run();
            self::fail('a failed worker must fail the build');
        } catch (BuildException $e) {
            self::assertSame('KIP_E_BUILD_RENDER: /x answered 500, expected 200.', $e->getMessage());
        }
    }

    public function testAWorkerThatWritesNothingUsableIsAnError(): void
    {
        $this->expectException(BuildException::class);
        $this->expectExceptionMessage('returned no usable result');
        (new Workers([PHP_BINARY, '-r', 'exit(0);', '--'], 2))->run();
    }

    public function testResultsComeBackInWorkerOrderWhateverOrderTheyFinish(): void
    {
        $code = '$o = array_pop($argv); $w = explode("/", explode("=", $argv[count($argv) - 1])[1]); '
            . 'if ($w[0] === "0") { usleep(300000); } '
            . 'file_put_contents(substr($o, strlen("--worker-out=")), serialize(["files" => [], "digest" => "", "warnings" => [(int) $w[0] => "from " . $w[0]]]));';
        $parts = (new Workers([PHP_BINARY, '-r', $code, '--'], 3))->run();
        self::assertSame([[0 => 'from 0'], [1 => 'from 1'], [2 => 'from 2']], array_column($parts, 'warnings'));
    }

    public function testAutoNeverStartsMoreThanTheCap(): void
    {
        $n = Workers::cpuCount();
        self::assertGreaterThanOrEqual(1, $n);
        self::assertLessThanOrEqual(Workers::AUTO_MAX, $n);
    }

    public function testNoTemporaryFilesAreLeftBehind(): void
    {
        $before = glob(sys_get_temp_dir() . '/kip-build-*') ?: [];
        try {
            (new Workers([PHP_BINARY, '-r', 'exit(1);', '--'], 2))->run();
        } catch (BuildException) {
        }
        self::assertSame($before, glob(sys_get_temp_dir() . '/kip-build-*') ?: []);
    }
}
