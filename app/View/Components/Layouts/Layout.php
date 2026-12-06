<?php

namespace App\View\Components\Layouts;

use Illuminate\View\Component;

class Layout extends Component
{
    /**
     * Two independent escapes from the document shape, because they are two
     * axes and a page can want either alone: a wide data table scrolls
     * normally, and a chat fills the window inside the reading column.
     *
     * @param  bool  $fluid  drop the 1180px reading column and use the whole window
     * @param  bool  $fullHeight  fit the window instead of growing, so children can scroll inside
     */
    public function __construct(
        public ?string $title = null,
        public ?array $breadcrumbs = null,
        public bool $fluid = false,
        public bool $fullHeight = false,
        // A page whose own heading already says where you are (the agenda):
        // a row repeating its name above it is the same word twice.
        public bool $navbar = true,
    ) {}

    public function render()
    {
        return view('components.layouts.layout');
    }
}
