<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\View\Components;

use App\Facades\LibrenmsConfig;
use App\Models\Port;
use Illuminate\Support\Facades\Blade;
use LibreNMS\Tests\TestCase;

final class PortLinkTest extends TestCase
{
    public function testDefaultPortLinkUsesLazyAjaxPopup(): void
    {
        LibrenmsConfig::set('web_mouseover', true);

        $html = Blade::render('<x-port-link :port="$port" :vars="[\'view\' => \'transceiver\']" />', ['port' => $this->makePort()]);

        $this->assertStringContainsString('x-data="portLink({port_id: 42})"', $html);
        $this->assertStringContainsString('view=transceiver', $html);
        $this->assertStringNotContainsString('graph-image', $html);
    }

    public function testBasicPortLinkOmitsPopup(): void
    {
        LibrenmsConfig::set('web_mouseover', true);

        $html = Blade::render('<x-port-link :port="$port" basic />', ['port' => $this->makePort()]);

        $this->assertStringNotContainsString('portLink', $html);
        $this->assertStringNotContainsString('graph-image', $html);
    }

    public function testPortLinkOmitsPopupWhenMouseoverDisabled(): void
    {
        LibrenmsConfig::set('web_mouseover', false);

        $html = Blade::render('<x-port-link :port="$port" />', ['port' => $this->makePort()]);

        $this->assertStringNotContainsString('portLink', $html);
        $this->assertStringNotContainsString('graph-image', $html);
    }

    public function testCustomGraphsPortLinkStillRendersInlinePopup(): void
    {
        LibrenmsConfig::set('web_mouseover', true);

        $graphs = [['type' => 'port_errors', 'title' => 'Errors']];
        $html = Blade::render('<x-port-link :port="$port" :graphs="$graphs" />', ['port' => $this->makePort(), 'graphs' => $graphs]);

        $this->assertStringNotContainsString('portLink', $html);
        $this->assertStringContainsString('type=port_errors', $html);
    }

    private function makePort(): Port
    {
        $port = new Port;
        $port->port_id = 42;
        $port->device_id = 7;
        $port->ifName = 'Gi0/1';
        $port->setRelation('device', null);

        return $port;
    }
}
