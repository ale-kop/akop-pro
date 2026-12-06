<?php

namespace App\Enums;

/**
 * The five things that can happen during a support visit.
 *
 * A closed set with its wording and its colour in one place, because the same
 * five names are written by a middleware and a controller and read by a Blade
 * template — and a sixth added later has to be given a label somewhere the
 * compiler will ask for it.
 */
enum SupportAction: string
{
    case Enter = 'enter';
    case AllowWrites = 'allow_writes';
    case Request = 'request';
    case Refused = 'refused';
    case Exit = 'exit';

    public function label(): string
    {
        return match ($this) {
            self::Enter => 'Entrou',
            self::AllowWrites => 'Liberou a edição',
            self::Request => 'Alterou',
            self::Refused => 'Recusado',
            self::Exit => 'Saiu',
        };
    }

    /**
     * The text colour this line carries in the log.
     *
     * Only two of the five are painted. A record where every line is coloured
     * is a record where nothing stands out — and the two that matter when
     * somebody is scanning for a problem are the moment writing was unlocked
     * and anything that was turned away.
     */
    public function toneClasses(): string
    {
        return match ($this) {
            self::AllowWrites => 'text-hot',
            self::Refused => 'text-bad',
            default => 'text-body',
        };
    }
}
