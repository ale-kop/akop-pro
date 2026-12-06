<?php

namespace App\Enums;

enum UserRole: string
{
    case Admin = 'admin';
    case Manager = 'manager';
    case Salesperson = 'salesperson';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Administrador',
            self::Manager => 'Gestor',
            self::Salesperson => 'Vendedor',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Admin => 'Gerencia a organização, a equipe e os números conectados.',
            self::Manager => 'Acompanha a equipe inteira, sem mexer no cadastro.',
            self::Salesperson => 'Trabalha a própria carteira e o próprio número.',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $role) => [$role->value => $role->label()])
            ->all();
    }
}
