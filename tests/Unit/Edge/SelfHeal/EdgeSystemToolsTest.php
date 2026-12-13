<?php

namespace Tests\Unit\Edge\SelfHeal;

use App\Services\Edge\SelfHeal\EdgeSystemTools;
use PHPUnit\Framework\TestCase;

/**
 * EDGE 0.9.3 — "am I an administrator?" decides whether the self-heal restarts MySQL itself or asks the SYSTEM helper.
 * The 2-minute self-heal task runs as LOCAL SERVICE, which Windows gives SYSTEM integrity without Administrators: judged by
 * integrity alone it tried sc.exe / folder renames itself, Windows refused, and the helper was never asked (Sandbox R2, 11 Dec).
 */
class EdgeSystemToolsTest extends TestCase
{
    private const ELEVATED_ADMIN = <<<'CSV'
"Everyone","Well-known group","S-1-1-0","Mandatory group, Enabled by default, Enabled group"
"NT AUTHORITY\Local account and member of Administrators group","Well-known group","S-1-5-114","Mandatory group, Enabled by default, Enabled group"
"BUILTIN\Administrators","Alias","S-1-5-32-544","Mandatory group, Enabled by default, Enabled group, Group owner"
"BUILTIN\Users","Alias","S-1-5-32-545","Mandatory group, Enabled by default, Enabled group"
"NT AUTHORITY\INTERACTIVE","Well-known group","S-1-5-4","Mandatory group, Enabled by default, Enabled group"
"Mandatory Label\High Mandatory Level","Label","S-1-16-12288",""
CSV;

    private const SYSTEM = <<<'CSV'
"BUILTIN\Administrators","Alias","S-1-5-32-544","Enabled by default, Enabled group, Group owner"
"Everyone","Well-known group","S-1-1-0","Mandatory group, Enabled by default, Enabled group"
"NT AUTHORITY\Authenticated Users","Well-known group","S-1-5-11","Mandatory group, Enabled by default, Enabled group"
"Mandatory Label\System Mandatory Level","Label","S-1-16-16384",""
CSV;

    private const LOCAL_SERVICE = <<<'CSV'
"Mandatory Label\System Mandatory Level","Label","S-1-16-16384",""
"Everyone","Well-known group","S-1-1-0","Mandatory group, Enabled by default, Enabled group"
"BUILTIN\Users","Alias","S-1-5-32-545","Mandatory group, Enabled by default, Enabled group"
"NT AUTHORITY\SERVICE","Well-known group","S-1-5-6","Mandatory group, Enabled by default, Enabled group"
"CONSOLE LOGON","Well-known group","S-1-2-1","Mandatory group, Enabled by default, Enabled group"
"NT AUTHORITY\Authenticated Users","Well-known group","S-1-5-11","Mandatory group, Enabled by default, Enabled group"
"NT AUTHORITY\This Organization","Well-known group","S-1-5-15","Mandatory group, Enabled by default, Enabled group"
"LOCAL","Well-known group","S-1-2-0","Mandatory group, Enabled by default, Enabled group"
CSV;

    /** A real UAC-filtered administrator (a developer laptop's own `whoami /groups`, names removed). */
    private const FILTERED_ADMIN = <<<'CSV'
"<name>","Alias","S-1-5-32-544","Group used for deny only"
"<name>","Label","S-1-16-8192",""
CSV;

    public function test_an_elevated_administrator_and_system_are_elevated(): void
    {
        $this->assertTrue(EdgeSystemTools::elevatedFromWhoamiGroups(self::ELEVATED_ADMIN));
        $this->assertTrue(EdgeSystemTools::elevatedFromWhoamiGroups(self::SYSTEM));
    }

    public function test_local_service_is_not_elevated_although_its_integrity_is_system(): void
    {
        // the trap: integrity alone says yes
        $this->assertSame(1, preg_match('/"S-1-16-16384"/', self::LOCAL_SERVICE));

        $this->assertFalse(EdgeSystemTools::elevatedFromWhoamiGroups(self::LOCAL_SERVICE),
            'LOCAL SERVICE must ask the SYSTEM helper, never run sc.exe / renames itself');
    }

    public function test_a_uac_filtered_administrator_and_unreadable_output_are_not_elevated(): void
    {
        $this->assertFalse(EdgeSystemTools::elevatedFromWhoamiGroups(self::FILTERED_ADMIN));
        $this->assertFalse(EdgeSystemTools::elevatedFromWhoamiGroups(''));
    }
}
