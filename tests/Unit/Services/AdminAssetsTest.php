<?php

namespace Tests\Unit\Services;

use PHPUnit\Framework\TestCase;

class AdminAssetsTest extends TestCase
{
    public function test_admin_blade_uses_manifest_and_has_no_legacy_patcher_refs(): void
    {
        $root = dirname(__DIR__, 3);
        $blade = file_get_contents($root . '/resources/views/admin.blade.php');
        $this->assertStringContainsString("assets/admin/manifest.json", $blade);
        $this->assertStringContainsString("window.settings", $blade);
        $this->assertStringNotContainsString("admin-entry.json", $blade);
        $this->assertStringNotContainsString("assets/xboard-u/admin.js", $blade);
    }
}
