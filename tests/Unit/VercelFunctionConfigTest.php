<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Regression test for the outage of 2026-12-01: every page returned 500 because the PHP
 * function failed to start ("Cannot find module '/var/task/launcher.launcher' imported from
 * /opt/rust/nodejs.js"). Deployments built after about 04:00 UTC that day ran under Fluid
 * compute's new Node bridge, which can't load the vercel-php runtime's launcher, whatever the
 * code. With Fluid compute off the launcher loads again, so it must stay off while Laravel
 * runs on vercel-php.
 */
class VercelFunctionConfigTest extends TestCase
{
    public function test_fluid_compute_is_off_while_laravel_runs_on_vercel_php(): void
    {
        $config = json_decode(file_get_contents(dirname(__DIR__, 2).'/vercel.json'), true);

        $this->assertStringStartsWith('vercel-php@', $config['functions']['api/index.php']['runtime']);
        $this->assertArrayHasKey('fluid', $config, 'vercel.json must turn Fluid compute off explicitly');
        $this->assertFalse($config['fluid'], 'Fluid compute stops the vercel-php launcher from loading');
    }
}
