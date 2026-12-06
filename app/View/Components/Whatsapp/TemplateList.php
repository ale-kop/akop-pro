<?php

namespace App\View\Components\Whatsapp;

use App\Actions\WhatsApp\ListMessageTemplates;
use App\View\Components\Concerns\Renderable;
use Illuminate\Support\Collection;
use Illuminate\View\Component;

class TemplateList extends Component
{
    use Renderable;

    public const SLOT_ID = 'whatsapp-templates-slot';

    public Collection $templates;

    /**
     * `$error` is Meta's message when the listing failed — the list's place then
     * explains what happened, instead of claiming the account is empty.
     */
    public function __construct(?Collection $templates = null, public ?string $error = null)
    {
        $this->templates = $templates ?? app(ListMessageTemplates::class)->handle();
    }

    public static function slot(?Collection $templates = null, ?string $error = null): array
    {
        return (new static($templates, $error))->toSlot();
    }

    public function render()
    {
        return view('whatsapp.partials.template-list', ['slotId' => static::SLOT_ID]);
    }
}
