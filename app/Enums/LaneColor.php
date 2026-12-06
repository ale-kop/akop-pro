<?php

namespace App\Enums;

use Carbon\CarbonInterface;

/**
 * The colours an agenda board column can take (owner, 2026-11-11).
 *
 * Each is a lane in `app.css` (`--color-lane-*`): a pastel head, a lighter
 * body and an `-ink` for the head's text. Which one a column wears is a
 * preference of the browser, like the page's background (`agenda-lanes.js`,
 * `localStorage`), so the server draws the default and the column carries
 * every colour as a `data-[lane=…]` variant: switching is one attribute, with
 * no class built at run time — that would be purged (frontend.md). That is
 * also why every class below is a whole literal, never assembled from
 * `$this->value`.
 */
enum LaneColor: string
{
    case Slate = 'slate';
    case Violet = 'violet';
    case Blue = 'blue';
    case Teal = 'teal';
    case Green = 'green';
    case Amber = 'amber';
    case Pink = 'pink';
    case Red = 'red';

    /** The board's columns, by the key the browser stores their colour under. */
    public const COLUMNS = ['late', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    public function label(): string
    {
        return match ($this) {
            self::Slate => 'Neutro',
            self::Violet => 'Lilás',
            self::Blue => 'Azul',
            self::Teal => 'Verde-água',
            self::Green => 'Verde',
            self::Amber => 'Âmbar',
            self::Pink => 'Rosa',
            self::Red => 'Vermelho',
        };
    }

    /** The chip in the column's menu. */
    public function swatch(): string
    {
        return match ($this) {
            self::Slate => 'bg-lane-slate',
            self::Violet => 'bg-lane-violet',
            self::Blue => 'bg-lane-blue',
            self::Teal => 'bg-lane-teal',
            self::Green => 'bg-lane-green',
            self::Amber => 'bg-lane-amber',
            self::Pink => 'bg-lane-pink',
            self::Red => 'bg-lane-red',
        };
    }

    /**
     * The weekdays one quiet colour, the weekend another, and what slipped
     * the red one — until somebody picks otherwise.
     */
    public static function defaultFor(string $column): self
    {
        return match ($column) {
            'late' => self::Red,
            'sat', 'sun' => self::Violet,
            default => self::Slate,
        };
    }

    /** "mon" … "sun": the column a day is, as stored. */
    public static function column(CarbonInterface $date): string
    {
        return self::COLUMNS[$date->isoWeekday()];
    }

    /** On the column (`group/lane`, `data-lane`): its body, in every colour. */
    public static function bodyClasses(): string
    {
        return implode(' ', array_map(fn (self $color) => match ($color) {
            self::Slate => 'data-[lane=slate]:bg-lane-slate-body',
            self::Violet => 'data-[lane=violet]:bg-lane-violet-body',
            self::Blue => 'data-[lane=blue]:bg-lane-blue-body',
            self::Teal => 'data-[lane=teal]:bg-lane-teal-body',
            self::Green => 'data-[lane=green]:bg-lane-green-body',
            self::Amber => 'data-[lane=amber]:bg-lane-amber-body',
            self::Pink => 'data-[lane=pink]:bg-lane-pink-body',
            self::Red => 'data-[lane=red]:bg-lane-red-body',
        }, self::cases()));
    }

    /** On the column's head: its fill and its text, in every colour. */
    public static function headClasses(): string
    {
        return implode(' ', array_map(fn (self $color) => match ($color) {
            self::Slate => 'group-data-[lane=slate]/lane:bg-lane-slate group-data-[lane=slate]/lane:text-lane-slate-ink',
            self::Violet => 'group-data-[lane=violet]/lane:bg-lane-violet group-data-[lane=violet]/lane:text-lane-violet-ink',
            self::Blue => 'group-data-[lane=blue]/lane:bg-lane-blue group-data-[lane=blue]/lane:text-lane-blue-ink',
            self::Teal => 'group-data-[lane=teal]/lane:bg-lane-teal group-data-[lane=teal]/lane:text-lane-teal-ink',
            self::Green => 'group-data-[lane=green]/lane:bg-lane-green group-data-[lane=green]/lane:text-lane-green-ink',
            self::Amber => 'group-data-[lane=amber]/lane:bg-lane-amber group-data-[lane=amber]/lane:text-lane-amber-ink',
            self::Pink => 'group-data-[lane=pink]/lane:bg-lane-pink group-data-[lane=pink]/lane:text-lane-pink-ink',
            self::Red => 'group-data-[lane=red]/lane:bg-lane-red group-data-[lane=red]/lane:text-lane-red-ink',
        }, self::cases()));
    }
}
