<?php

namespace App\View\Components\Whatsapp;

use App\Support\WhatsApp\ActivityLog;
use App\View\Components\Concerns\Renderable;
use Illuminate\Support\Collection;
use Illuminate\View\Component;

class ApiLog extends Component
{
    use Renderable;

    public const SLOT_ID = 'whatsapp-api-log-slot';

    public Collection $entries;

    public function __construct()
    {
        $this->entries = ActivityLog::all();
    }

    public static function slot(): array
    {
        return (new static)->toSlot();
    }

    public function render()
    {
        return view('whatsapp.partials.api-log', ['slotId' => static::SLOT_ID]);
    }
}
