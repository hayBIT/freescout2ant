<?php

namespace AmeiseTests\Unit;

use AmeiseTests\Support\TestCase;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;

/**
 * Jedes Template muss zu gültigem PHP kompilieren — ein Tippfehler in einer
 * Direktive fällt sonst erst in FreeScout auf, dann aber auf jeder Seite.
 */
class BladeTemplatesTest extends TestCase
{
    /**
     * @dataProvider templates
     */
    public function testCompilesToValidPhp(string $template): void
    {
        $compiler = new BladeCompiler(new Filesystem(), \storage_path());
        $compiled = \storage_path(basename($template) . '.php');
        file_put_contents($compiled, $compiler->compileString(file_get_contents($template)));

        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($compiled) . ' 2>&1', $output, $status);

        $this->assertSame(0, $status, implode("\n", $output));
    }

    public function templates(): array
    {
        $templates = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../../Resources/views'));
        foreach ($iterator as $file) {
            if (substr($file->getFilename(), -10) === '.blade.php') {
                $templates[$file->getFilename()] = [$file->getPathname()];
            }
        }
        ksort($templates);

        return $templates;
    }
}
