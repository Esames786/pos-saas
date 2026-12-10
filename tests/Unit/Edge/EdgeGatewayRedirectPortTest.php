<?php

namespace Tests\Unit\Edge;

use App\Services\Edge\EdgeSupervisionPlan;
use Tests\TestCase;

/**
 * F-2 (0.9.0 LAB note): the HTTP -> HTTPS redirect of the Branch Server gateway dropped a non-443 HTTPS port, so a branch
 * served on :8443 sent the browser to :443 (nothing listens there). The rendered nginx config must keep the port.
 */
class EdgeGatewayRedirectPortTest extends TestCase
{
    public function test_a_branch_on_8443_redirects_to_8443(): void
    {
        config(['edge.gateway.https_port' => 8443, 'edge.gateway.http_port' => 8081]);
        $conf = (new EdgeSupervisionPlan())->renderGatewayConfig('C:\\ProgramData\\BingooEdge', 'C:\\Program Files\\Bingoo Edge');

        $this->assertStringContainsString('return 301 https://$host:8443$request_uri;', $conf);
        $this->assertStringContainsString('listen 8443 ssl http2;', $conf);
        $this->assertStringContainsString('listen 8081;', $conf);
    }

    public function test_the_default_443_redirect_carries_no_port(): void
    {
        config(['edge.gateway.https_port' => 443, 'edge.gateway.http_port' => 80]);
        $conf = (new EdgeSupervisionPlan())->renderGatewayConfig('C:\\ProgramData\\BingooEdge', 'C:\\Program Files\\Bingoo Edge');

        $this->assertStringContainsString('return 301 https://$host$request_uri;', $conf);
        $this->assertStringNotContainsString('https://$host:443', $conf);
    }
}
