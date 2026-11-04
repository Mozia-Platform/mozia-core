<?php

namespace App\Support\Query;

enum Operators: string
{
    case Eq = '$eq';
    case Ne = '$ne';
    case Gt = '$gt';
    case Gte = '$gte';
    case Lt = '$lt';
    case Lte = '$lte';
    case In = '$in';
    case Nin = '$nin';
    case Regex = '$regex';
    case Exists = '$exists';

    /**
     * @return array<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $op) => $op->value, self::cases());
    }
}
