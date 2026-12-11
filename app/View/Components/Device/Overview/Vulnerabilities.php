<?php

namespace App\View\Components\Device\Overview;

use App\Models\Device;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\Component;

class Vulnerabilities extends Component
{
    public int $total;

    /**
     * @var array<int, array{label: string, severity: string, count: int, class: string}>
     */
    public array $severities;

    public string $url;

    public function __construct(public Device $device)
    {
        $counts = $device->cves->countBy('severity');

        $this->total = $device->cves->count();
        $this->url = route('device.vulnerabilities', ['device' => $device->device_id]);
        $this->severities = [
            ['label' => __('Critical'), 'severity' => 'critical', 'count' => (int) $counts->get('critical', 0), 'class' => 'lnms-btn-danger'],
            ['label' => __('High'), 'severity' => 'high', 'count' => (int) $counts->get('high', 0), 'class' => 'lnms-btn-warning'],
            ['label' => __('Medium'), 'severity' => 'medium', 'count' => (int) $counts->get('medium', 0), 'class' => 'lnms-btn-primary'],
            ['label' => __('Low'), 'severity' => 'low', 'count' => (int) $counts->get('low', 0), 'class' => 'lnms-btn-success'],
            ['label' => __('Unscored'), 'severity' => 'unscored', 'count' => (int) $counts->get('unscored', 0), 'class' => 'lnms-btn-default'],
        ];
    }

    public function render(): View|Closure|string
    {
        return view('components.device.overview.vulnerabilities');
    }

    public function shouldRender(): bool
    {
        // Hide the box unless the user may view vulnerabilities (admins and global-read qualify).
        return Gate::allows('vulnerability.view');
    }
}
