<?php

namespace App\Enums;

enum Role: string
{
    case Admin = 'admin';
    case Scorer = 'scorer';
    case Sender = 'sender';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Admin',
            self::Scorer => 'GAD Scorer',
            self::Sender => 'Proponent',
        };
    }

    /**
     * Roles a visitor may pick on the registration form.
     *
     * @return list<self>
     */
    public static function registrable(): array
    {
        return [self::Sender, self::Scorer];
    }
}
