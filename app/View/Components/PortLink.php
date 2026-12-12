<?php

namespace App\View\Components;

use App\Facades\LibrenmsConfig;
use App\Models\Port;
use Illuminate\Support\Arr;
use Illuminate\View\Component;
use LibreNMS\Enum\IfOperStatus;
use LibreNMS\Util\Rewrite;

class PortLink extends Component
{
    /**
     * @var Port
     */
    public $port;
    /**
     * @var string
     */
    public $link;
    /**
     * @var array|string|string[]
     */
    public $label;
    /**
     * @var string
     */
    public $description;
    /**
     * @var array|array[]
     */
    public $graphs;
    /**
     * @var string
     */
    public string $status;
    public bool $lazyPopup = false;

    /**
     * Create a new component instance.
     */
    public function __construct(Port $port, ?array $graphs = null, public bool $basic = false, array $vars = [])
    {
        $this->port = $port;
        $this->link = route('device.port', ['device' => $port->device_id, 'port' => $port->port_id] + $vars);
        $this->label = Rewrite::normalizeIfName($port->getLabel());
        $this->status = $this->status();

        if ($this->basic || ! LibrenmsConfig::get('web_mouseover', true)) {
            $this->description = '';
            $this->graphs = [];

            return;
        }

        if ($graphs === null) {
            $this->lazyPopup = true;
            $this->description = '';
            $this->graphs = [];

            return;
        }

        $this->description = $port->getDescription();
        $this->graphs = Arr::wrap($graphs);

        if ($this->description == $this->label) {
            $this->description = '';
        }
    }

    /**
     * Get the view / contents that represent the component.
     *
     * @return \Illuminate\Contracts\View\View|\Closure|string
     */
    public function render()
    {
        return $this->basic || $this->lazyPopup || $this->graphs === []
            ? view('components.port-link_basic')
            : view('components.port-link');
    }

    private function status(): string
    {
        if ($this->port->ifAdminStatus == IfOperStatus::Down) {
            return 'disabled';
        }

        return $this->port->ifAdminStatus == IfOperStatus::Up && $this->port->ifOperStatus != IfOperStatus::Up
            ? 'down'
            : 'up';
    }

    public function fillDefaultVars(array $vars): array
    {
        return array_map(fn ($graph_vars): array => array_merge([
            'from' => '-1d',
            'legend' => 'yes',
            'text' => '',
        ], Arr::wrap($graph_vars)), $vars);
    }
}
