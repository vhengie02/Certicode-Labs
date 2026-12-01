<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Regression test for the outage of 2026-12-01: every page returned 500 because the PHP
 * function failed to start ("Cannot find module '/var/task/launcher.launcher'"). The face scan
 * function (api/face-analyze.js) had the same maxDuration as api/index.php, and Vercel bundled
 * the two into one function, so the PHP runtime's launcher was loaded as the Node function's
 * ES module. A Node function must therefore never share the PHP function's settings.
 */
class VercelFunctionConfigTest extends TestCase
{
    public function test_no_node_function_shares_the_php_functions_settings(): void
    {
        $functions = json_decode(file_get_contents(dirname(__DIR__, 2).'/vercel.json'), true)['functions'];
        $php = $functions['api/index.php'];
        $phpSettings = array_diff_key($php, ['runtime' => true]);
        $this->assertNotEmpty($phpSettings);

        $nodeFunctions = array_filter($functions, fn (array $config, string $path) => str_ends_with($path, '.js'), ARRAY_FILTER_USE_BOTH);
        $this->assertNotEmpty($nodeFunctions);

        foreach ($nodeFunctions as $path => $config) {
            $shared = array_intersect_key($config, $phpSettings);
            $this->assertNotSame(
                $phpSettings,
                $shared,
                "{$path} has the same settings as api/index.php, so Vercel may bundle them and break the PHP runtime"
            );
        }
    }
}
