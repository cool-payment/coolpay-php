<?php

declare(strict_types=1);

namespace CoolPay\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * init.php (for platforms without Composer) must load every source file.
 */
final class InitFileTest extends TestCase
{
    public function testInitRequiresEverySourceFile(): void
    {
        $root = dirname(__DIR__, 2);
        $init = (string) file_get_contents($root . '/init.php');
        preg_match_all("#require_once __DIR__ \\. '/(src/[^']+\\.php)';#", $init, $matches);
        $required = $matches[1];

        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $files[] = 'src/' . substr($file->getPathname(), strlen($root . '/src/'));
        }

        sort($files);
        $sorted = $required;
        sort($sorted);
        $this->assertSame($files, $sorted);
    }

    public function testInitLoadsTheLibraryInAFreshProcess(): void
    {
        $root = dirname(__DIR__, 2);
        $code = 'require ' . var_export($root . '/init.php', true) . ';'
            . '$c = new CoolPay\Client("cp_test_sk_" . str_repeat("a", 43), ["transport" => new CoolPay\Http\StreamTransport()]);'
            . 'echo $c->mode(), " ", get_class($c->checkoutSessions), " ", CoolPay\Util\Phone::normalize("+62 812 3456 7890"),'
            . ' " ", class_exists("CoolPay\\\\Exception\\\\ServerException") ? "ok" : "missing";';
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg($code) . ' 2>&1', $output, $status);

        $this->assertSame(0, $status, implode("\n", $output));
        $this->assertSame('sandbox CoolPay\Service\CheckoutSessionService 081234567890 ok', implode("\n", $output));
    }
}
